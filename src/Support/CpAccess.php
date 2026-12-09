<?php
declare(strict_types=1);

namespace Localepro\Statamic\Support;

use Statamic\Facades\User;

/**
 * Who may do what in the control panel.
 *
 * Super users pass every check. Everyone else needs the permission registered for the action.
 */
final class CpAccess
{
    public const VIEW      = 'view localepro translations';
    public const EDIT      = 'edit localepro translations';
    public const SLUGS     = 'manage localepro urls';
    public const SETTINGS  = 'manage localepro settings';
    public const TOOLS     = 'manage localepro tools';

    public static function can(string $permission): bool
    {
        $user = User::current();

        return $user !== null && ($user->isSuper() || $user->hasPermission($permission));
    }

    public static function authorize(string $permission): void
    {
        abort_unless(self::can($permission), 403);
    }

    /**
     * Whether the user may see any LocalePro page at all.
     */
    public static function canSeeAnything(): bool
    {
        foreach ([self::VIEW, self::EDIT, self::SLUGS, self::SETTINGS, self::TOOLS] as $permission) {
            if (self::can($permission)) {
                return true;
            }
        }

        return false;
    }
}
