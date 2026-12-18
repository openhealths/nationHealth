<?php

declare(strict_types=1);

namespace App\Auth;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Preserves logout messages when the browser clears cookies.
 *
 * For example, after an inactivity timeout, Laravel flashes the reason to the
 * session using ->with('error', __('auth.session_expired')). Clear-Site-Data
 * can remove even the new session cookie, leaving the login page unable to
 * retrieve the message after the redirect.
 *
 * LogoutNotice temporarily caches the message on the server and restores it
 * on the login page. Only a random key appears in the redirect URL, keeping
 * the message text and session ID private.
 */
class LogoutNotice
{
    private const string PREFIX = 'logout_notice:';
    private const int LIFETIME_SECONDS = 120;

    public static function parameters(string $type, string $message): array
    {
        $id = Str::random(40);

        // A cache failure must not interrupt logout or prevent the cleanup header.
        $stored = rescue(fn() => Cache::put(self::PREFIX . $id, [$type => $message], self::LIFETIME_SECONDS), false);

        return $stored ? ['notice' => $id] : [];
    }

    public static function restore(Request $request): void
    {
        $id = $request->query('notice');
        if (!\is_string($id) || !preg_match('/^[A-Za-z0-9]{40}$/D', $id)) {
            return;
        }

        $notice = rescue(fn() => Cache::pull(self::PREFIX . $id));

        foreach (['error', 'success'] as $type) {
            if (isset($notice[$type]) && is_string($notice[$type])) {
                $request->session()->flash($type, $notice[$type]);
            }
        }
    }
}
