<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Ошибка поиска чувствительных данных: стабильный код + HTTP-статус.
 *
 * Наследует нейтральную `Prx_DomainError`: машинный API превращает её в
 * `{"error":{"code","details"}}`, страница проверки — в понятный текст.
 * В details нет текста запроса, найденных значений и внутренних адресов.
 */
class Prx451_Error extends Prx_DomainError {}
