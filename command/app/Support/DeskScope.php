<?php

namespace App\Support;

use App\Enums\Feature;
use App\Enums\Role;
use App\Models\User;

/**
 * Which LGAs a command-room user works. Desk roles (the call centre) see only the LGAs given to
 * them once the campaign turns on desks by LGA, and nothing when they have none. Every other role
 * keeps the whole state, as before.
 */
final class DeskScope
{
    /** @return list<int>|null the LGA ids, or null for the whole state */
    public static function lgaIds(User $user): ?array
    {
        if (! $user->role->isDesk() || ! $user->campaign?->has(Feature::LgaDesks)) {
            return null;
        }

        return $user->deskLgas()->pluck('lgas.id')->map(fn ($id) => (int) $id)->all();
    }

    public static function coversLga(User $user, ?int $lgaId): bool
    {
        $ids = self::lgaIds($user);

        return $ids === null || ($lgaId !== null && in_array($lgaId, $ids, true));
    }
}
