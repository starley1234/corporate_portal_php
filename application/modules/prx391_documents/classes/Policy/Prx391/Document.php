<?php defined('SYSPATH') or die('No direct script access.');

/** Единые правила грифа для карточки, списков, истории и внешнего API. */
final class Policy_Prx391_Document extends Prx_Policy
{
    public const API_READ = 'prx391.read';
    public const API_READ_ALL = 'prx391.read_all';
    public const API_READ_SENSITIVE = 'prx391.read_sensitive';

    private const BASE_SENSITIVITIES = ['public', 'internal'];
    private const KNOWN_SENSITIVITIES = ['public', 'internal', 'personal', 'commercial'];

    protected const VIEW_ACL = 'prx391.view';
    protected const EDIT_ACL = 'prx391.edit';

    public static function canViewAll(?Prx_Actor $actor): bool
    {
        return $actor !== NULL && $actor->can('prx391.view')
            && (bool) array_intersect($actor->roles(), ['docflow_lawyer', 'docflow_manager', 'admin']);
    }

    public static function canEdit(?Prx_Actor $actor): bool
    {
        return $actor !== NULL && $actor->can('prx391.edit');
    }

    public static function canAdmin(?Prx_Actor $actor): bool
    {
        return $actor !== NULL && $actor->can('prx391.admin');
    }

    /**
     * Нормализованный SQL-контекст для machine API. Внешний ключ без
     * organization_id обязан отдельно иметь scope read_all; привязанный ключ
     * никогда не расширяет свою организацию даже при наличии этого scope.
     */
    public static function machineAccess(Prx_Principal $principal): array
    {
        if ( ! $principal instanceof Prx150_Principal || $principal->id() < 1
            || ! $principal->hasScope(self::API_READ))
        {
            throw new Prx391_Error('forbidden', 403);
        }

        $organization_id = $principal->organizationId();
        $global = $organization_id === NULL && $principal->hasScope(self::API_READ_ALL);
        if ($organization_id === NULL && ! $global)
        {
            throw new Prx391_Error('organization_required', 403);
        }

        return [
            'organization_id' => $organization_id,
            'global' => $global,
            'sensitive' => $principal->hasScope(self::API_READ_SENSITIVE),
        ];
    }

    protected function scope(Prx_Principal $actor, array $row): bool
    {
        $sensitivity = (string) ($row['sensitivity'] ?? 'internal');
        if ($actor instanceof Prx_Actor)
        {
            return ! $actor->isGuest()
                && (in_array($sensitivity, self::BASE_SENSITIVITIES, TRUE) || self::canViewAll($actor));
        }

        if ( ! $actor instanceof Prx150_Principal) return FALSE;
        try
        {
            $access = self::machineAccess($actor);
        }
        catch (Prx391_Error $e)
        {
            return FALSE;
        }

        if ( ! $access['global'] && (int) ($row['organization_id'] ?? 0) !== (int) $access['organization_id'])
            return FALSE;
        if ( ! in_array($sensitivity, self::KNOWN_SENSITIVITIES, TRUE)) return FALSE;
        return in_array($sensitivity, self::BASE_SENSITIVITIES, TRUE) || $access['sensitive'];
    }
}
