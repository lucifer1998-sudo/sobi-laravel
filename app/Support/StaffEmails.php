<?php

namespace App\Support;

use App\Models\User;

/**
 * Who gets staff notifications: every owner and staff account in Sobi.
 * ADMIN_EMAIL is only the fallback while there are none, and stays the
 * reply-to address on guest emails.
 */
class StaffEmails
{
    /**
     * @return array<int, string>
     */
    public static function all(): array
    {
        // Not User::role(), which throws when a role hasn't been created yet.
        $emails = User::whereHas('roles', fn ($roles) => $roles->whereIn('name', ['owner', 'staff']))
            ->whereNotNull('email')
            ->orderBy('id')
            ->pluck('email')
            ->unique()
            ->values()
            ->all();

        if ($emails === [] && config('mail.admin_address')) {
            return [config('mail.admin_address')];
        }

        return $emails;
    }
}
