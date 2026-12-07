<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Согласование формата ответа внешнего API prx400 (JSON/XML) — только для
 * этого модуля: Base::_json_response общий для всех контроллеров, поэтому
 * переопределяем ответ здесь, а не там.
 *
 * Правила выбора (как в /prx400_specflow/api-docs):
 *  1. ?format=xml|json — сильнее всего;
 *  2. иначе Accept: application/xml | text/xml | *&#47;xml → xml, application/json → json;
 *  3. иначе JSON (обратная совместимость: старые клиенты шлют Accept: *&#47;*).
 * Неподдерживаемый ?format=csv у метода, который отдаёт только документ, —
 * 400 invalid_format, а не молчаливый JSON: клиент должен узнать о расхождении.
 *
 * XML в ответ отдаёт:
 *  - ровно документ ProductSpecification (сервис вызвал $subject('xml'));
 *  - оболочку ответа вместо JSON-конверта — {@see self::envelope()}
 *    (ошибки, статусы, списки, rows, правки): <Response><error code=…/>…</Response>.
 */
final class Prx400_Format {

    public const JSON = 'json';
    public const XML = 'xml';

    /** Набор поддерживаемых форматов для этих методов (расширяется по мере надобности). */
    public const SUPPORTED = [self::JSON, self::XML];

    /**
     * Выбранный формат ответа. $supported — форматы, которые умеет конкретный
     * ответ; значение из ?format вне списка → доменная ошибка invalid_format.
     */
    public static function negotiate(Request $request, array $supported = self::SUPPORTED): string
    {
        $query_format = $request->query('format');
        if ($query_format !== NULL && ! is_scalar($query_format))
        {
            throw new Prx400_Error('invalid_field', 400, ['field' => 'format']);
        }
        $format = strtolower(trim((string) ($query_format ?? '')));
        if ($format !== '')
        {
            if ( ! in_array($format, self::SUPPORTED, TRUE))
            {
                throw new Prx400_Error('invalid_format', 400, ['allowed' => self::SUPPORTED]);
            }
            if ( ! in_array($format, $supported, TRUE))
            {
                throw new Prx400_Error('invalid_format', 400, ['allowed' => $supported, 'accepts' => 'JSON only']);
            }

            return $format;
        }
        $accept = self::accept($request);

        return $accept ?? self::JSON;
    }

    /**
     * Формат по Accept. Возвращает NULL, если клиент не высказался (JSON по
     * умолчанию). При явных предпочтениях — первый, который умеем.
     */
    public static function accept(Request $request): ?string
    {
        $header = strtolower((string) $request->headers('Accept'));
        if (trim($header) === '') return NULL;
        $xml = (bool) preg_match('#(?:application|text)/xml|\+xml|(?:^|,)\s*\*/xml#', $header);
        $json = (bool) preg_match('#application/json|application/[\w.+-]*\+json#', $header);
        $any = (bool) preg_match('#\*/[^,]*#', $header);
        if ($xml AND ! $json) return self::XML;
        if ($xml AND $json)
        {
            // Оба допустимы — какие выше по списку предпочтений (q-вес не разбираем:
            // одинаковый q для двух типов — редкость для наших клиентов).
            return strpos($header, 'xml') <= strpos($header, 'json') ? self::XML : self::JSON;
        }
        if ($json OR $any) return self::JSON;

        return self::JSON;
    }

    /**
     * JSON-ответ, прозрачно превращённый в XML-оболочку, если запрос просит XML.
     *
     * Ключи словаря → элементы, список → повторяющийся элемент с именем ключа в
     * единственном числе; скалярный ключ → атрибут элемента-словаря. Верхний
     * уровень — <Response>: так ошибки ({error:{code}}) и статусы читаются
     * одинаково для всех методов.
     */
    public static function envelope(array $data, string $format): string
    {
        if ($format !== self::XML) throw new LogicException('prx400: envelope ждёт XML');

        return Prx400_Xml::render(Prx400_Xml::node('Response', [], self::children($data)));
    }

    /** Content-Type ответа. */
    public static function content_type(string $format): string
    {
        return $format === self::XML ? 'application/xml; charset=utf-8' : 'application/json; charset=utf-8';
    }

    // ------------------------------------------------------------------

    /**
     * JSON-структура → элементы XML. Правило одно и без эвристик:
     *  - словарь → элемент на каждый ключ (вложенность сохраняется);
     *  - список → повторяющийся элемент с именем ключа в единственном числе
     *    (items → <item>, errors → <error>);
     *  - скаляр → текст элемента (bool — true/false, NULL — пустой элемент).
     * Значения берёт Prx400_Xml: экранирование и чистка управляющих символов там.
     */
    private static function children(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value)
        {
            $name = self::element_name((string) $key, $value);
            if (is_array($value) AND array_is_list($value) AND $value !== [])
            {
                foreach ($value as $element)
                {
                    $out[] = self::element($name, $element);
                }
                continue;
            }
            $out[] = self::element($name, $value);
        }

        return $out;
    }

    private static function element(string $name, $value): array
    {
        if (is_array($value))
        {
            if (array_is_list($value))
            {
                // список внутри списка: элементы без общего имени получают <item>
                $kids = [];
                foreach ($value as $element)
                {
                    $kids[] = self::element('Item', $element);
                }

                return Prx400_Xml::node($name, [], $kids);
            }
            // Словарь: скаляр — атрибут (code="…"), вложенное — дочерний элемент.
            $attributes = [];
            $nested = [];
            foreach ($value as $key => $item)
            {
                if ( ! is_array($item))
                {
                    $attributes[self::attribute_name((string) $key)] = is_bool($item) ? ($item ? 'true' : 'false') : $item;
                }
                else
                {
                    $nested[$key] = $item;
                }
            }

            return Prx400_Xml::node($name, $attributes, $nested === [] ? [] : self::children($nested));
        }
        if (is_bool($value)) $value = $value ? 'true' : 'false';

        return Prx400_Xml::node($name, [], [], $value === NULL ? NULL : (string) $value);
    }

    /** Имя атрибута из ключа JSON (атрибуты XML — те же правила, что у элементов). */
    private static function attribute_name(string $key): string
    {
        $name = str_replace('-', '_', $key);
        if ( ! preg_match('/\A[A-Za-z_][A-Za-z0-9_.-]*\z/', $name))
        {
            throw new InvalidArgumentException('prx400 xml: ключ «'.$key.'» не переводится в имя атрибута');
        }

        return $name;
    }

    /** Имя элемента из ключа JSON: безопасный XML-идентификатор, списки — в единственном числе. */
    private static function element_name(string $key, $value): string
    {
        $name = str_replace('-', '_', $key);
        if (is_array($value) AND array_is_list($value) AND $value !== [])
        {
            $name = preg_match('/ies\z/', $name) ? substr($name, 0, -3).'y'
                : (preg_match('/(?:ch|sh|x|z)\z/', $name) ? substr($name, 0, -2)
                    : (str_ends_with($name, 's') ? substr($name, 0, -1) : $name));
        }
        if ( ! preg_match('/\A[A-Za-z_][A-Za-z0-9_.-]*\z/', $name) OR $name === '')
        {
            throw new InvalidArgumentException('prx400 xml: ключ «'.$key.'» не переводится в имя элемента');
        }

        return $name;
    }
}
