<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Реестр входящих документов.
 *
 * Карточка — единственное место, где живут реквизиты. prx392 не пишет сюда
 * напрямую: он возвращает предложение, а `apply_analysis()` применяет его
 * только после явного решения человека. Каждое изменение поля попадает в
 * `prx_391_field_events` с источником (manual/llm/import).
 */
class Service_Prx391_Documents
{
    const STATUS_NEW      = 'new';
    const STATUS_REVIEW   = 'in_review';
    const STATUS_WORK     = 'in_work';
    const STATUS_HOLD     = 'on_hold';
    const STATUS_CLOSED   = 'closed';
    const STATUS_ARCHIVED = 'archived';

    protected static $_config;

    public static function config($key = NULL, $default = NULL)
    {
        if (self::$_config === NULL)
        {
            self::$_config = Kohana::$config->load('prx391_documents')->as_array();
        }

        if ($key === NULL)
        {
            return self::$_config;
        }

        return array_key_exists($key, self::$_config) ? self::$_config[$key] : $default;
    }

    public static function statuses()
    {
        return self::config('statuses', []);
    }

    public static function priorities()
    {
        return self::config('priorities', []);
    }

    public static function sensitivities()
    {
        return self::config('sensitivities', []);
    }

    public static function status_label($code)
    {
        $all = self::statuses();

        return $all[$code] ?? $code;
    }

    public static function priority_label($code)
    {
        $all = self::priorities();

        return $all[$code] ?? $code;
    }

    // ------------------------------------------------------------------
    // Регистрация из конверта prx390
    // ------------------------------------------------------------------

    public static function register_from_message($message_id)
    {
        $message_id = (int) $message_id;
        $existing = self::_row("SELECT * FROM prx_391_documents WHERE source_message_id = ".$message_id);
        if ($existing)
        {
            return (int) $existing['id'];
        }

        $message = Service_Prx390_Intake::message($message_id);
        if ( ! $message)
        {
            throw new InvalidArgumentException('Конверт prx390 не найден');
        }

        $subject = trim((string) ($message['subject'] ?? ''));
        if ($subject === '')
        {
            $subject = $message['source_ref'] ?: ('Входящий #'.$message_id);
        }

        // organization_id comes only from the trusted intake envelope mapping;
        // never infer a tenant from the external sender's name, email or INN.
        $organization_id = self::organization_id_from_message($message);

        $seq = self::_row("SELECT nextval('prx_391_reg_no_seq') AS n");
        $reg_no = 'ВХ-'.date('Y').'-'.str_pad((string) (int) $seq['n'], 5, '0', STR_PAD_LEFT);

        try
        {
            $params = [':reg_no' => $reg_no, ':subject' => $subject,
                ':received_at' => $message['received_at'] ?: date('Y-m-d H:i:s'),
                ':organization_id' => $organization_id];
            foreach (['sender_name', 'sender_email', 'sender_inn'] as $k)
            {
                $v = $message[$k] ?? NULL;
                $params[':'.$k] = ($v === NULL OR $v === '') ? NULL : (string) $v;
            }
            $row = self::_row("
                INSERT INTO prx_391_documents
                    (reg_no, source_message_id, subject, sender_name, sender_email, sender_inn,
                     received_at, status, priority, sensitivity, organization_id, created_by)
                VALUES (
                    :reg_no, ".$message_id.", :subject,
                    :sender_name, :sender_email, :sender_inn,
                    :received_at,
                    'new', 'normal', 'internal', :organization_id, ".self::_int_or_null($message['created_by'] ?? NULL)."
                )
                RETURNING id
            ", $params);
        }
        catch (Exception $e)
        {
            // Гонка двух воркеров: второй получает existing по source_message_id.
            $existing = self::_row("SELECT * FROM prx_391_documents WHERE source_message_id = ".$message_id);
            if ($existing)
            {
                return (int) $existing['id'];
            }

            throw $e;
        }

        $document_id = (int) $row['id'];

        self::_history($document_id, 'registered', 'Документ зарегистрирован из конверта #'.$message_id, $message['created_by'] ?? NULL, [
            'message_id' => $message_id,
            'reg_no' => $reg_no,
            'files' => count($message['files']),
        ]);
        Service_Prx390_Intake::link_document($message_id, $document_id);

        Event::publish('prx391.document.registered', [
            'document_id' => $document_id,
            'message_id' => $message_id,
            'reg_no' => $reg_no,
            'subject' => $subject,
            'href' => '/prx391_documents/'.$document_id,
        ], $message['created_by'] ? (int) $message['created_by'] : NULL);

        return $document_id;
    }

    /** Только доверенная связь из intake-envelope; sender fields не источник tenant. */
    public static function organization_id_from_message(array $message): ?int
    {
        $organization_id = (int) ($message['organization_id'] ?? 0);
        if ($organization_id <= 0) return NULL;
        if ( ! class_exists('Service_Prx300_Directory')
            || ! Service_Prx300_Directory::organization_exists($organization_id))
        {
            throw new RuntimeException('Организация конверта не найдена или неактивна');
        }
        return $organization_id;
    }

    // ------------------------------------------------------------------
    // Чтение (делегирует в Registry — см. Service/Prx391/Registry.php)
    // ------------------------------------------------------------------

    public static function list_documents(array $filters = [], ?Prx_Actor $actor = NULL)
    {
        return Service_Prx391_Registry::list_documents($filters, $actor);
    }

    public static function document($id, ?Prx_Actor $actor = NULL)
    {
        return Service_Prx391_Registry::document($id, $actor);
    }

    public static function types()
    {
        return Service_Prx391_Registry::types();
    }

    public static function correspondents($limit = 200)
    {
        return Service_Prx391_Registry::correspondents($limit);
    }

    public static function stats(?Prx_Actor $actor = NULL)
    {
        return Service_Prx391_Registry::stats($actor);
    }

    /** ID из предложенного списка, чьи карточки доступны актору. */
    public static function visible_ids(array $ids, ?Prx_Actor $actor = NULL)
    {
        return Service_Prx391_Registry::visible_ids($ids, $actor);
    }

    public static function recent_history($limit = 20, ?Prx_Actor $actor = NULL)
    {
        return Service_Prx391_Registry::recent_history($limit, $actor);
    }

    // ------------------------------------------------------------------
    // Ручное редактирование (делегирует в Card — см. Service/Prx391/Card.php)
    // ------------------------------------------------------------------

    public static function save_card($id, array $input, ?Prx_Actor $actor = NULL)
    {
        return Service_Prx391_Card::save_card($id, $input, $actor);
    }

    public static function close($id, ?Prx_Actor $actor = NULL)
    {
        return Service_Prx391_Card::close($id, $actor);
    }

    public static function reopen($id, ?Prx_Actor $actor = NULL)
    {
        return Service_Prx391_Card::reopen($id, $actor);
    }

    public static function apply_analysis($id, array $payload, $suggestion_id, ?Prx_Actor $actor = NULL, $overwrite = FALSE)
    {
        return Service_Prx391_Card::apply_analysis($id, $payload, $suggestion_id, $actor, $overwrite);
    }

    public static function upsert_correspondent($name, $inn = NULL, $email = NULL)
    {
        return Service_Prx391_Card::upsert_correspondent($name, $inn, $email);
    }

    public static function set_sla_snapshot($id, array $data = [])
    {
        return Service_Prx391_Card::set_sla_snapshot($id, $data);
    }

    // ------------------------------------------------------------------
    // Права
    // ------------------------------------------------------------------

    public static function can_view(array $doc, ?Prx_Actor $actor = NULL)
    {
        return (new Policy_Prx391_Document)->view($actor ?? Prx_Actor::guest(), $doc);
    }

    public static function can_view_all(?Prx_Actor $actor = NULL)
    {
        return Policy_Prx391_Document::canViewAll($actor);
    }

    public static function can_edit(?Prx_Actor $actor = NULL)
    {
        return Policy_Prx391_Document::canEdit($actor);
    }

    /** Доверенная выборка для гибридного режима. Полная политика проверяется по снимку. */
    public static function exchange_candidates(int $org, int $after): array
    {
        return Prx_Db::select("SELECT d.id FROM prx_391_documents d JOIN prx_391_types t ON t.id=d.type_id
            WHERE d.organization_id=:org AND d.id>:after AND d.status='in_work' AND t.code IN ('invoice','act','upd')
              AND d.risk_level='low' AND d.summary IS NOT NULL AND d.source_message_id IS NOT NULL
            ORDER BY d.id LIMIT 200", [':org'=>$org, ':after'=>$after]);
    }

    /** Минимальные заголовки по ID для серверного конвейера, без пользовательского ACL. */
    public static function headers_for_processing(array $ids): array
    {
        return Service_Prx391_Registry::headers_for_processing($ids);
    }

    /** Доверенный пакетный конвейер, не список для пользовательского UI. */
    public static function open_ids_for_processing(int $limit = 200): array
    {
        return Service_Prx391_Registry::open_ids_for_processing($limit);
    }

    /** Только серверный конвейер: worker, маршрутизация, эскалации. Не HTTP-read API. */
    public static function document_for_processing($id)
    {
        return Service_Prx391_Registry::document_for_processing($id);
    }

    // ------------------------------------------------------------------
    // Внутреннее
    // ------------------------------------------------------------------

    protected static function _history($document_id, $event, $note, $actor_id, array $payload = [])
    {
        $params = [':event' => $event, ':payload' => json_encode($payload, JSON_UNESCAPED_UNICODE)];
        $params[':note'] = ($note === NULL OR $note === '') ? NULL : (string) $note;
        self::_exec(
            "INSERT INTO prx_391_history (document_id, event, note, actor_id, payload) "
            ."VALUES (".(int) $document_id.", :event, :note, "
            .self::_int_or_null($actor_id).", :payload::jsonb)",
            $params
        );
    }

    // ------------------------------------------------------------------
    // Мини-слой БД
    // ------------------------------------------------------------------

    protected static function _int_or_null($value)
    {
        return ($value === NULL OR $value === '') ? 'NULL' : (string) (int) $value;
    }

    protected static function _row($sql, array $params = [])
    {
        return Prx_Db::one($sql, $params);
    }

    protected static function _exec($sql, array $params = [])
    {
        return Prx_Db::execute($sql, $params);
    }
}
