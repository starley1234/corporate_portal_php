<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Манифест модуля cookie_consent.
 *
 * Создан 28.09.2026: реестр модулей в docs/ARCHITECTURE.md §2 теперь
 * генерируется из манифестов, а не пишется руками. Инфраструктурный модуль —
 * без `href`, поэтому в меню и на /prx110_catalog он не показывается.
 */

return [
    'kind' => 'library',
    'title' => 'Согласие на cookie',
    'short' => 'всплывающее уведомление и запоминание выбора',
];
