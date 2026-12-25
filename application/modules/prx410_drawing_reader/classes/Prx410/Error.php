<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Ошибка модуля (контракт Д4): код + HTTP-статус. Текст для человека мапит UI.
 * Коды воркера (file_unavailable, lease_lost, result_too_large) — те же строки,
 * по которым обработчик решает, повторять задачу или нет.
 */
class Prx410_Error extends Prx_DomainError {}
