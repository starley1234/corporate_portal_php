<?php defined('SYSPATH') or die('No direct script access.');

/**
 * /prx451_data_detection — проверка текста и файлов для сотрудников.
 *
 * Та же услуга, что и в API, через сессию и CSRF: текст или файл → таблица
 * находок, подсветка в тексте и JSON-ответ. Ничего не сохраняется; страница
 * отдаётся с no-store, чтобы найденные секреты не оседали в кэше браузера.
 */
class Controller_Prx451_Page extends Controller_Base
{
    public function before()
    {
        $this->response->headers('Cache-Control', 'no-store');
        if ( ! in_array($this->request->method(), [Request::GET, Request::POST], TRUE))
        {
            $this->response->headers('Allow', 'GET, POST');
            throw HTTP_Exception::factory(405, 'Нужен GET или POST');
        }
        try
        {
            Service_Prx451_Detector::assert_request_size((int) ($_SERVER['CONTENT_LENGTH'] ?? 0), (string) ini_get('post_max_size'));
        }
        catch (Prx451_Error $e)
        {
            throw HTTP_Exception::factory(413, 'Запрос превышает лимит загрузки PHP. Выберите файл меньшего размера.');
        }
        parent::before();

        $this->actor()->require('prx451.view', 'Нет доступа к разделу «Поиск чувствительных данных»');

        $this->set_title('Поиск чувствительных данных');
        $this->set_module_nav([
            ['title' => 'Проверка', 'href' => '/prx451_data_detection', 'icon' => 'fas fa-user-secret'],
        ]);
    }

    public function action_index()
    {
        $result = NULL;
        $error = NULL;
        $preview = NULL;
        $post = (array) $this->request->post();

        if ($this->request->method() === Request::POST)
        {
            try
            {
                $config = Service_Prx451_Detector::config();
                $upload = $_FILES['file'] ?? NULL;
                $has_file = (is_array($upload) && (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE);

                if ($has_file)
                {
                    $file = Service_Prx451_Input::read_upload($upload, (int) $config['limits']['max_text_bytes']);
                    $bytes = $file['bytes'];
                    $result = Service_Prx451_Detector::analyze($bytes, $post, $this->actor()->id(), NULL, $file['name'] !== '' ? $file['name'] : 'upload.txt');
                }
                else
                {
                    $bytes = is_string($post['text'] ?? NULL) ? $post['text'] : '';
                    $result = Service_Prx451_Detector::analyze($bytes, $post, $this->actor()->id());
                }

                if ($result['input_length'] <= (int) $config['limits']['preview_chars'])
                {
                    $text = Service_Prx451_Input::decode($bytes, $result['encoding'] === 'iso-8859-1' ? 'iso-8859-1' : 'auto')['text'];
                    $preview = Service_Prx451_Normalizer::segments($text, $result['details']);
                }
            }
            catch (Prx451_Error $e)
            {
                $error = ['code' => $e->getMessage(), 'status' => $e->getCode(), 'details' => $e->details()];
                $this->response->status($e->getCode() >= 400 ? $e->getCode() : 503);
            }
            catch (Throwable $e)
            {
                Kohana::$log->add(Log::ERROR, 'prx451 ui error_type=:type', [':type' => get_class($e)]);
                $error = ['code' => 'service_unavailable', 'status' => 503, 'details' => []];
                $this->response->status(503);
            }
        }

        if (in_array($this->response->status(), [503, 504], TRUE)) $this->response->headers('Retry-After', '5');

        // Текст возвращается в форму только при ошибке, чтобы его не вводить заново.
        $old = array_filter($post, 'is_scalar');
        if ($result !== NULL) unset($old['text']);

        $this->template->content = View::factory('prx451/index', [
            'old' => $old,
            'config' => Service_Prx451_Detector::summary(),
            'health' => Service_Prx451_Detector::health(),
            'result' => $result,
            'preview' => $preview,
            'error' => $error,
            'csrf' => Security::token(),
            // Адрес контейнера, ключ и переменные .env — сведения администратора.
            'show_infra' => $this->actor()->isAdmin(),
        ]);
    }
}
