<?php defined('SYSPATH') or die('No direct script access.');

/**
 * План проекта: документы → проект плана по формам ЭП/ТП/РКД и испытаний.
 * API, scope, каналы и расписание объявляются вместе с кодом, который их обслуживает.
 */
return [
    'id' => 407,
    'kind' => 'module',
    'slug' => 'prx407_project_plan',
    'title' => 'План проекта',
    'short' => 'Проект плана работ и испытаний по документам: JSON и Excel',
    'icon' => 'fas fa-list-check',
    'href' => '/prx407_project_plan',
    'group' => 'Управление проектами',
    'sort' => 407,
    'created_at' => '2026-12-23',
    'status' => 'draft',
    'audience' => 'auth',
    'acl' => 'prx407.ui',
];
