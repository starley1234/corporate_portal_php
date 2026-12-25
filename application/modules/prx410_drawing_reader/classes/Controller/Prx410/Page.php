<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Страница модуля: загрузка чертежа, список заданий, статус, выгрузка JSON.
 * Контроллер тонкий: actor()->require → сервис → View. CSRF проверяет
 * Prx_PostGuard в базе контроллера; идентификатор пользователя — из сессии.
 */
class Controller_Prx410_Page extends Controller_Base
{
    private const ERRORS = [
        'file_required' => 'Выберите файл DXF или PDF.',
        'file_too_large' => 'Файл больше допустимого размера.',
        'format_unsupported' => 'Формат не распознан: нужен DXF или PDF.',
        'kind_invalid' => 'Выберите вид чертежа.',
        'profile_invalid' => 'Профиль не является JSON-объектом. Проверьте скобки и запятые.',
        'profile_too_large' => 'Профиль больше 32 КБ.',
        'worker_not_configured' => 'Воркер не настроен: нет WORKER_API_TOKEN.',
        'upload_unavailable' => 'Загрузка временно недоступна. Повторите позже.',
        'idempotency_conflict' => 'Этот запрос уже отправлен с другими параметрами. Обновите страницу.',
        'idempotency_key_expired' => 'Истёк срок повтора этого запроса. Обновите страницу.',
    ];

    public function before()
    {
        parent::before();
        $this->set_title('Чтение чертежей');
        $this->response->headers('Cache-Control', 'no-store');
    }

    /** Список, форма загрузки; POST — постановка в очередь. */
    public function action_index()
    {
        $this->actor()->require(Service_Prx410_Drawing::ABILITY);
        $method = $this->request->method();
        if ($method !== Request::GET && $method !== Request::POST)
        {
            throw (HTTP_Exception::factory(405))->allowed('GET, POST');
        }

        $service = new Service_Prx410_Drawing;
        $error = '';
        $kind = 'assembly';
        $profile = Service_Prx410_Limits::default_profile_text();
        // Ключ идемпотентности выдаётся вместе с формой. Повторная отправка той же
        // формы (двойной клик, F5 на POST) отдаёт прежний read_id, а не второе задание.
        // Новое открытие страницы даёт новый ключ.
        $form_key = bin2hex(random_bytes(16));

        if ($method === Request::POST)
        {
            $kind = (string) $this->request->post('kind');
            $profile = (string) $this->request->post('profile');
            $posted = (string) $this->request->post('idem_key');
            if (preg_match('/'.Prx_Idempotency::KEY_PATTERN.'/', $posted)) $form_key = $posted;
            try
            {
                $read_id = $service->submit($this->actor(), $form_key, $_FILES['file'] ?? NULL, $kind, $profile);
                HTTP::redirect('/prx410_drawing_reader/view/'.$read_id, 303);
            }
            catch (Prx410_Error $e)
            {
                $this->response->status($e->getCode());
                $error = self::ERRORS[$e->getMessage()] ?? 'Файл не принят. Проверьте параметры.';
            }
            catch (HTTP_Exception $e)
            {
                throw $e;
            }
            catch (Throwable $e)
            {
                Log_Plain::event(Log::ERROR, 'prx410 stage=submit error_type=:type', [':type' => get_class($e)]);
                $this->response->status(503);
                $error = 'Сервис недоступен. Примените миграции модуля: bin/console db:migrate.';
            }
        }

        $rows = [];
        $storage_error = '';
        try
        {
            $rows = $service->list_for($this->actor());
        }
        catch (Throwable $e)
        {
            Log_Plain::event(Log::ERROR, 'prx410 stage=list error_type=:type', [':type' => get_class($e)]);
            $storage_error = 'Таблица модуля недоступна: примените миграции (bin/console db:migrate).';
        }

        $this->template->content = View::factory('prx410/index', [
            'rows' => $rows,
            'error' => $error,
            'storage_error' => $storage_error,
            'kind' => $kind,
            'profile' => $profile,
            'kinds' => Service_Prx410_Drawing::KINDS,
            'max_mb' => (int) floor(Service_Prx410_Limits::get('max_file_bytes') / (1024 ** 2)),
            'csrf' => Security::token(),
            'idem_key' => $form_key,
        ]);
    }

    /** Статус задания и ссылка на результат. */
    public function action_view()
    {
        $this->actor()->require(Service_Prx410_Drawing::ABILITY);
        if ($this->request->method() !== Request::GET) throw (HTTP_Exception::factory(405))->allowed('GET');

        $status = (new Service_Prx410_Drawing)->status($this->actor(), (int) $this->request->param('id'));
        $this->template->content = View::factory('prx410/view', $status + [
            'codes' => [
                'lease_lost' => 'Попытка обработки прервана. Очередь повторит задачу.',
                'worker_endpoint_unavailable' => 'Воркер не отвечает. Задача повторится автоматически.',
                'vision_config' => 'Для PDF не настроен VLM (LOCAL_API_URL).',
                'vision_unavailable' => 'VLM временно недоступен.',
                'vision_tiles_failed' => 'Часть фрагментов листа не распознана VLM.',
                'invalid_dxf' => 'Файл DXF не читается.',
                'invalid_pdf' => 'PDF не читается.',
                'pdftoppm_unavailable' => 'Рендер PDF недоступен на воркере.',
                'profile_invalid' => 'Воркер отклонил профиль.',
                'empty_geometry' => 'В файле нет геометрии для разбора.',
                'result_unavailable' => 'Результат не сохранён.',
            ],
            'refresh' => in_array($status['state'], ['queued', 'running'], TRUE),
        ]);
    }

    /** JSON drawing-result.v1 как вложение. */
    public function action_result()
    {
        $this->actor()->require(Service_Prx410_Drawing::ABILITY);
        if ($this->request->method() !== Request::GET) throw (HTTP_Exception::factory(405))->allowed('GET');

        $id = (int) $this->request->param('id');
        $json = (new Service_Prx410_Drawing)->result_json($this->actor(), $id);
        $this->response->headers('Content-Type', 'application/json; charset=utf-8');
        $this->response->headers('Content-Disposition', 'attachment; filename="drawing-result-'.$id.'.json"');
        $this->response->body($json);
    }
}
