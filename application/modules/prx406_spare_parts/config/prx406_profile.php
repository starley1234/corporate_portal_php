<?php defined('SYSPATH') or die('No direct script access.');

/** Версия 1 — редактируемая отправная точка; рабочая копия живёт в PostgreSQL. */
return [
    'prompt' => <<<'PROMPT'
Извлеки из входящего письма только явно указанные сведения о запросе запасных частей.
Для каждой позиции сохрани наименование, артикул/номер, изготовителя, оборудование,
количество, единицу измерения и существенные характеристики. Если поле не указано
или его нельзя определить однозначно — верни null; не исправляй и не угадывай номера,
даты, единицы или количество. В source_quote приведи короткий фрагмент письма,
подтверждающий именно эту позицию. Если позиций нет или письмо неоднозначно, верни
пустой items и перечисли конкретные вопросы в clarifications. Не создавай заказ,
не выбирай поставщика и не делай выводов о наличии/цене.
PROMPT,
    'schema' => [
        '$schema' => 'https://json-schema.org/draft/2020-12/schema',
        'title' => 'SparePartsLetter',
        'type' => 'object',
        'additionalProperties' => FALSE,
        'required' => ['requester', 'subject', 'items', 'requested_delivery_date', 'clarifications'],
        'properties' => [
            'requester' => [
                'type' => 'object', 'additionalProperties' => FALSE,
                'required' => ['organization', 'contact_person', 'email', 'phone'],
                'properties' => [
                    'organization' => ['type' => ['string', 'null'], 'description' => 'Организация отправителя; null, если не указана.'],
                    'contact_person' => ['type' => ['string', 'null'], 'description' => 'Контактное лицо; null, если не указано.'],
                    'email' => ['type' => ['string', 'null']],
                    'phone' => ['type' => ['string', 'null']],
                ],
            ],
            'subject' => ['type' => ['string', 'null']],
            'items' => [
                'type' => 'array', 'maxItems' => 100,
                'items' => [
                    'type' => 'object', 'additionalProperties' => FALSE,
                    'required' => ['part_name', 'part_number', 'manufacturer', 'equipment', 'quantity', 'unit', 'details', 'source_quote'],
                    'properties' => [
                        'part_name' => ['type' => 'string', 'description' => 'Наименование запрошенной детали.'],
                        'part_number' => ['type' => ['string', 'null'], 'description' => 'Артикул или каталожный номер; не исправлять и не додумывать.'],
                        'manufacturer' => ['type' => ['string', 'null']],
                        'equipment' => ['type' => ['string', 'null'], 'description' => 'Модель/узел оборудования, для которого нужна деталь.'],
                        'quantity' => ['type' => ['number', 'null'], 'minimum' => 0],
                        'unit' => ['type' => ['string', 'null']],
                        'details' => ['type' => ['string', 'null']],
                        'source_quote' => ['type' => ['string', 'null'], 'description' => 'Короткая цитата письма, подтверждающая позицию.'],
                    ],
                ],
            ],
            'requested_delivery_date' => ['type' => ['string', 'null'], 'description' => 'Дата/срок поставки ровно как в письме, без догадки.'],
            'clarifications' => [
                'type' => 'array', 'maxItems' => 30,
                'items' => ['type' => 'string'],
                'description' => 'Что нужно уточнить у отправителя, чтобы обработать запрос.',
            ],
        ],
    ],
];
