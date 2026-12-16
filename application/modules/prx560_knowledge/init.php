<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Инициализация модуля prx560_knowledge (база знаний, комбинированный RAG).
 */

// Canonical module UI path, including actions.
Route::set('prx560_knowledge_home', 'prx560_knowledge(/<action>(/<id>))')
    ->defaults(['controller' => 'Prx560_Knowledge', 'action' => 'index']);

// Legacy UI alias. Safe requests redirect; mutation methods retain the same
// controller/action and its post-success response.
Route::set('prx560_knowledge_legacy', 'prx560(/<action>(/<id>))')
    ->defaults(['controller' => 'Prx560_Knowledge', 'action' => 'index'])
    ->filter(Prx_Route::legacy_ui_alias('/prx560', '/prx560_knowledge'));

// Таблица: prx_560_docs (миграция 001). Векторы — коллекция prx560_knowledge в prx115.
