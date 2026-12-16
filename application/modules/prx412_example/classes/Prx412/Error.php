<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Ошибка модуля (контракт Д4): у страницы — HTTP-код и понятный текст,
 * у машинного канала — свой класс с кодом в JSON. Один класс на модуль,
 * без наследования от чужих ошибок.
 */
class Prx412_Error extends RuntimeException
{
    private array $details;

    public function __construct(string $message, int $code = 400, array $details = [])
    {
        parent::__construct($message, $code);
        $this->details = $details;
    }

    public function details(): array
    {
        return $this->details;
    }
}
