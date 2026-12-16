<?php defined('SYSPATH') or die('No direct script access.');

// Canonical UI routes.
Route::set('prx112_portal_plan_approve', 'prx112_portal_plan/approve')
    ->defaults(['directory' => 'Prx112', 'controller' => 'Plan', 'action' => 'approve']);
Route::set('prx112_portal_plan', 'prx112_portal_plan')
    ->defaults(['directory' => 'Prx112', 'controller' => 'Plan', 'action' => 'index']);

// Legacy aliases; only safe reads redirect. The POST approval keeps its
// controller action and uses a 303 to the canonical plan URL after success.
Route::set('prx112_portal_plan_approve_legacy', 'portal-plan/approve')
    ->defaults(['directory' => 'Prx112', 'controller' => 'Plan', 'action' => 'approve'])
    ->filter(Prx_Route::legacy_ui_alias('/portal-plan/approve', '/prx112_portal_plan/approve'));
Route::set('prx112_portal_plan_legacy', 'portal-plan')
    ->defaults(['directory' => 'Prx112', 'controller' => 'Plan', 'action' => 'index'])
    ->filter(Prx_Route::legacy_ui_alias('/portal-plan', '/prx112_portal_plan', ['exact_only' => TRUE]));
