<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Cookie;

class Theme
{
    /** Remembers this browser's last theme, so the sign-in page matches it. */
    public const COOKIE = 'theme';

    private const COOKIE_MINUTES = 60 * 24 * 365 * 5;

    /**
     * The theme to render: the user's saved choice (also remembered in this
     * browser), or for a guest their session choice, then this browser's last
     * theme, then `system`.
     */
    public static function current(): string
    {
        $user = auth()->user();

        if ($user instanceof User) {
            $theme = self::isValid($user->preferred_theme) ? $user->preferred_theme : 'system';

            if (request()->cookie(self::COOKIE) !== $theme) {
                self::remember($theme);
            }

            return $theme;
        }

        $theme = session('theme') ?? request()->cookie(self::COOKIE);

        return self::isValid($theme) ? $theme : 'system';
    }

    public static function remember(string $theme): void
    {
        Cookie::queue(self::COOKIE, $theme, self::COOKIE_MINUTES);
    }

    public static function isValid(mixed $theme): bool
    {
        return is_string($theme) && in_array($theme, config('ui.themes'), true);
    }
}
