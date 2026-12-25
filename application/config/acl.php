<?php defined('SYSPATH') or die('No direct script access.');
// Deny by default. Роль admin имеет полный доступ через Prx_Actor::can().
// login — роль любого вошедшего сотрудника.
//
// Правило (03.12.2026): прикладные сервисы, в том числе «в работе», открыты
// роли login — и просмотр, и работа в них (исключение — документооборот
// prx390–prx393, см. ниже). Только admin остаётся то, что
// управляет порталом: пользователи и роли, ключи API, меню и каталог,
// миграции, очередь и воркеры, модули, файлы, события, логи и диагностика,
// индексы и база знаний платформы. Чужие записи по-прежнему закрывает
// объектная политика сервиса (владелец, гриф, организация), а не ACL.
return [
    'portal.access' => ['login'],
    'admin.access' => ['admin'],
    'prx100.admin' => ['admin'],
    'prx100.cleanup.admin' => ['admin'],
    'prx101.view' => ['login'],
    'prx100.search' => ['login'],
    'prx111.view' => ['admin'],
    'prx111.apply' => ['admin'],
    'prx112.approve' => ['admin'],
    'prx110.menu' => ['admin'],
    'prx113.view' => ['login'],
    'prx115.admin' => ['admin'],
    'prx120.monitor' => ['admin'],
    'prx120.usage.admin' => ['admin'],
    'prx300.view' => ['login'],
    'prx304.ui' => ['login'],
    'prx300.directory' => ['login'],
    'prx300.admin.view' => ['hr_viewer', 'hr_admin'],
    'prx300.manage' => ['hr_admin'],
    'prx300.import' => ['hr_admin'],
    'prx300.identity' => ['hr_admin'],
    // Документооборот prx390–prx393 пока только админу: списки ИИ-разбора
    // (prx392) и входящие (prx390) не фильтруются по грифу документа —
    // открыть login можно только после этой доработки (см. prx392/AGENTS.md).
    'prx390.view' => ['admin'],
    'prx391.view' => ['admin'],
    'prx392.view' => ['admin'],
    'prx393.view' => ['admin'],
    'prx597.view' => ['login'],
    'prx599.view' => ['login'],
    // Прикладные сервисы документов и спецификаций.
    'prx395.ui' => ['login'],
    // Чтение чертежей: загрузка и собственные задания (администратор видит все).
    'prx410.ui' => ['login'],
    'prx396.ui' => ['login'],
    'prx397.ui' => ['login'],
    'prx398.ui' => ['login'],
    'prx399.view' => ['login'],
    'prx399.run' => ['login'],
    'prx400.view' => ['login'],
    'prx400.run' => ['login'],
    // Все спецификации (не только свои) и правка справочника НСИ, памяти сопоставлений, шаблонов.
    'prx400.admin' => ['admin'],
    'prx447.view' => ['login'],
    'prx447.run' => ['login'],
    'prx150.admin' => ['admin'],
    'prx450.view' => ['login'],
    'prx451.view' => ['login'],
    'prx452.ui' => ['login'],
    'prx406.ui' => ['login'],
    'prx406.admin' => ['admin'],
    'prx407.ui' => ['login'],
    // Учебный модуль: читать правила может любой вошедший, писать в журнал примеров — тоже.
    // Он не содержит чужих данных: политика отдаёт только свои записи, админу — все.
    'prx412.view' => ['login'],
    'prx412.manage' => ['login'],
    // Самопроверка модулей: управление порталом и диагностика — только администратор.
    'prx413.view' => ['admin'],
    'prx413.run' => ['admin'],
    'prx595.users.admin' => ['admin'],
    'prx597.admin' => ['admin'],
    'prx560.admin' => ['admin'],
    // Модули, чьи ключи исторически не совпадают с префиксом папки.
    // Маска объявляет весь реестр модуля; deny by default сохраняется.
    'prx212_storage.*' => ['admin'],
    'prx218.*' => ['admin'],
    'module_manager.*' => ['admin'],   // prx218_module_manager, старые ключи
    'prx208_events.*' => ['admin'],
    // Документооборот prx390–prx394 — проба пера: доступ только админу.
    'prx390.*' => ['admin'],
    'prx391.*' => ['admin'],
    'prx392.*' => ['admin'],
    'prx393.*' => ['admin'],
    'prx394.manage' => ['admin'],
    'prx394.*' => ['admin'],
    'prx406.*' => ['admin'],
];
