<?php defined('SYSPATH') or die('No direct script access.');

// Порядок задаёт каскадную ФС и порядок миграций. События — до очереди.
$modules = [
    'encrypt' => MODPATH.'encrypt',
    'auth' => MODPATH.'auth',
    'cache' => MODPATH.'cache',
    'minion' => MODPATH.'minion',
    'database' => MODPATH.'database',
    'orm' => MODPATH.'orm',
    'pagination' => MODPATH.'pagination',
    'PostgreSQL' => APPPATH.'modules/PostgreSQL',
    'llm' => APPPATH.'modules/llm',
    'prx102_core' => APPPATH.'modules/prx102_core',
    'prx111_migrations' => APPPATH.'modules/prx111_migrations',
    'prx103_platform' => APPPATH.'modules/prx103_platform',
    'prx100_search' => APPPATH.'modules/prx100_search',
    // Документация архитектуры: YAML -> страница и JSON (make architecture).
    'prx101_architecture' => APPPATH.'modules/prx101_architecture',
    'prx110_catalog' => APPPATH.'modules/prx110_catalog',
    'prx113_favorites' => APPPATH.'modules/prx113_favorites',
    'prx112_portal_plan' => APPPATH.'modules/prx112_portal_plan',
    'prx208_events' => APPPATH.'modules/prx208_events',
    'prx120_jobs' => APPPATH.'modules/prx120_jobs',
    'prx150_api_hub' => APPPATH.'modules/prx150_api_hub',
    'prx115_semantic' => APPPATH.'modules/prx115_semantic',
    'prx212_file_storage' => APPPATH.'modules/prx212_file_storage',
    'prx218_module_manager' => APPPATH.'modules/prx218_module_manager',
    'prx300_employee' => APPPATH.'modules/prx300_employee',
    // HR learning API: question/test draft generation from text, PDF/OCR, and DOCX.
    'prx304_learning' => APPPATH.'modules/prx304_learning',
    'prx395_document_extract' => APPPATH.'modules/prx395_document_extract',
    // Чтение сложных чертежей (DXF/PDF → drawing-result.v1); воркер — канал drawing.read.
    'prx410_drawing_reader' => APPPATH.'modules/prx410_drawing_reader',
    'prx396_pdf_chunks' => APPPATH.'modules/prx396_pdf_chunks',
    'prx397_invoice' => APPPATH.'modules/prx397_invoice',
    'prx398_doc_router' => APPPATH.'modules/prx398_doc_router',
    'prx399_docmerge' => APPPATH.'modules/prx399_docmerge',
    'prx400_specflow' => APPPATH.'modules/prx400_specflow',
    // Разбор писем на запчасти: версия промпта/JSON-схемы, async LLM и внешний API.
    'prx406_spare_parts' => APPPATH.'modules/prx406_spare_parts',
    // План проекта по документам: факты с цитатами из LLM, расчёт кодом, выгрузка XLSX/JSON.
    'prx407_project_plan' => APPPATH.'modules/prx407_project_plan',
    // prx447 — после prx400: стенд берёт библиотеку шаблонов Service_Prx400_Templates.
    'prx447_specbench' => APPPATH.'modules/prx447_specbench',
    'prx450_document_ocr' => APPPATH.'modules/prx450_document_ocr',
    // Поиск чувствительных данных: Presidio в Docker + кастомные правила (rules/recognizers.json).
    'prx451_data_detection' => APPPATH.'modules/prx451_data_detection',
    // Классификация заявок хелпдеска: LLM в воркере (канал helpdesk.classify), выбор только из списка.
    'prx452_helpdesk_classify' => APPPATH.'modules/prx452_helpdesk_classify',
    // Учебный модуль-эталон: страница «как устроен модуль» + живой пример слоёв.
    'prx412_example' => APPPATH.'modules/prx412_example',
    // Самопроверка после обновления кода: галочки модулей в настройках, одна кнопка запуска.
    'prx413_selfcheck' => APPPATH.'modules/prx413_selfcheck',
    'prx560_knowledge' => APPPATH.'modules/prx560_knowledge',
    'prx595_useradmin' => APPPATH.'modules/prx595_useradmin',
    'prx597_notifications' => APPPATH.'modules/prx597_notifications',
    'prx599_account' => APPPATH.'modules/prx599_account',
    'cookie_consent' => APPPATH.'modules/cookie_consent',
];

// LDAP — необязательный драйвер; одновременно выбирается в config/auth.php.
if (getenv('PRX_LDAP_ENABLED') === '1')
{
    $modules['ldap_auth'] = APPPATH.'modules/ldap_auth';
}

return $modules;
