<?php defined('SYSPATH') or die('No direct script access.');

/** Тексты кодов prx447 для UI (сервис и воркер оперируют только кодами). */
final class Prx447_Messages
{
    private const TEXT = [
        'file_required' => 'Выберите PDF-файл.',
        'pdf_required' => 'Файл не является PDF.',
        'file_too_large' => 'Файл больше допустимого размера.',
        'upload_unavailable' => 'Сервер не смог принять файл — попробуйте ещё раз.',
        'storage_unavailable' => 'Хранилище файлов недоступно — попробуйте позже.',
        'worker_not_configured' => 'Воркеры не настроены (WORKER_API_TOKEN) — этап не запустится.',
        'budget_exceeded' => 'Исчерпан бюджет задач — обратитесь к администратору.',
        'queue_unavailable' => 'Очередь задач недоступна — попробуйте позже.',
        'templates_unavailable' => 'Библиотека шаблонов prx400 недоступна — подключите модуль prx400_specflow.',
        'template_library_empty' => 'Библиотека шаблонов prx400 пуста — включите шаблон на странице «Шаблоны» prx400.',
        'template_not_found' => 'Такого шаблона нет в библиотеке prx400.',
        'template_json_invalid' => 'Черновик шаблона — не JSON-объект.',
        'template_invalid' => 'Черновик шаблона не прошёл проверку prx400.',
        'template_too_large' => 'Черновик шаблона слишком большой.',
        'template_invalid_column' => 'Черновик шаблона: неизвестная колонка, пустой match или нет колонки pos.',
        'template_invalid_regex' => 'Черновик шаблона: регулярное выражение не компилируется или использует несовместимый с Python синтаксис.',
        'stage_invalid' => 'Неизвестный этап или параметры этапа.',
        'source_required' => 'Выберите готовый этап OCR как источник текста.',
        'source_not_ready' => 'Этап-источник ещё не готов.',
        'pages_not_ready' => 'Картинки страниц ещё не готовы.',
        'too_many_stages' => 'Слишком много этапов в прогоне — создайте новый прогон.',
        'stage_busy' => 'Этап ещё выполняется.',
        'not_found' => 'Прогон или этап не найден.',
        'forbidden' => 'Недостаточно прав.',
        'unauthorized' => 'Требуется авторизация.',
        'invalid_field' => 'Неверный формат поля запроса.',
        // Коды воркера
        'invalid_pdf' => 'PDF повреждён или не читается.',
        'encrypted_pdf' => 'PDF зашифрован — снимите пароль.',
        'page_limit' => 'В PDF больше страниц, чем допускает стенд (PRX447_MAX_PAGES).',
        'result_too_large' => 'Результат этапа больше допустимого размера.',
        'no_text' => 'Распознанного текста нет.',
        'ocr_config' => 'OCR настроен неверно (OCR_PROVIDER / OCR_SERVICE_URL).',
        'ocr_unavailable' => 'Движок OCR недоступен (tesseract не установлен или шлюз не отвечает).',
        'ocr_auth' => 'Шлюз OCR отклонил ключ.',
        'ocr_rejected' => 'Шлюз OCR отклонил документ.',
        'ocr_invalid_response' => 'Шлюз OCR вернул неожиданный ответ.',
        'ocr_incomplete' => 'Шлюз OCR распознал не все страницы.',
        'ocr_page_failed' => 'OCR не смог обработать страницу.',
        'file_unavailable' => 'Исходный PDF недоступен в хранилище.',
        'render_unavailable' => 'Не удалось получить картинку страницы (poppler-utils / pdftoppm).',
        'source_missing' => 'Нет результата этапа-источника.',
        'template_missing' => 'Шаблон не передан.',
        'llm_config' => 'LLM не настроена (LOCAL_API_URL / DEFAULT_LLM_MODEL).',
        'bad_payload' => 'Воркер не понял параметры этапа.',
        'worker_lost' => 'Воркер не завершил этап (упал или задача отменена).',
        'job_failed' => 'Этап завершился ошибкой.',
    ];

    public static function text(string $code): string
    {
        return self::TEXT[$code] ?? 'Ошибка: '.$code;
    }

    public static function http(Prx_DomainError $e): HTTP_Exception
    {
        $status = $e->getCode();
        if ( ! class_exists('HTTP_Exception_'.$status)) $status = $status >= 500 ? 503 : 400;

        return HTTP_Exception::factory($status, self::text($e->getMessage()));
    }
}
