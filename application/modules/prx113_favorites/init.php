<?php defined('SYSPATH') or die('No direct script access.');

// Canonical UI routes.
Route::set('prx113_favorites', 'prx113_favorites(/<action>)')
    ->defaults(['controller' => 'Prx113_Favorites', 'action' => 'index']);

// Legacy aliases. GET/HEAD go to the canonical route; POST still reaches the
// original action and the controller redirects back with 303 after handling it.
Route::set('prx113_favorites_home_legacy', 'favorites')
    ->defaults(['controller' => 'Prx113_Favorites', 'action' => 'index'])
    ->filter(Prx_Route::legacy_ui_alias('/favorites', '/prx113_favorites', ['exact_only' => TRUE]));
Route::set('prx113_favorites_save_legacy', 'favorites/save')
    ->defaults(['controller' => 'Prx113_Favorites', 'action' => 'save'])
    ->filter(Prx_Route::legacy_ui_alias('/favorites/save', '/prx113_favorites/save'));
