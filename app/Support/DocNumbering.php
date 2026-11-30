<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Settings › General "Restart operation numbers every year" (app_setting
 * 'doc_numbers_reset_yearly', off by default). Read by
 * App\Services\Stock\DocumentNumbers when a customer's first operation of a
 * year is numbered: on = start at 1, off = continue from last year. A change
 * therefore applies from the next 1 January.
 */
final class DocNumbering
{
    private const KEY = 'doc_numbers_reset_yearly';

    private const CACHE = 'app_setting.doc_numbers_reset_yearly';

    /** Memo for this request (the class is a singleton). */
    private ?bool $resets = null;

    public static function resetsYearly(): bool
    {
        $self = app(self::class);

        return $self->resets ??= Cache::rememberForever(self::CACHE, fn () => self::read());
    }

    public static function set(bool $resets, ?string $userId): void
    {
        DB::table('app_setting')->upsert(
            [['key' => self::KEY, 'value' => $resets ? 'true' : 'false', 'updated_by' => $userId, 'updated_at' => now()]],
            ['key'],
            ['value', 'updated_by', 'updated_at'],
        );

        self::flush();
    }

    public static function flush(): void
    {
        app(self::class)->resets = null;
        Cache::forget(self::CACHE);
    }

    private static function read(): bool
    {
        // Not caught as an error: that would abort an open Postgres transaction.
        $value = Schema::hasTable('app_setting')
            ? DB::table('app_setting')->where('key', self::KEY)->value('value')
            : null;

        return $value === 'true';
    }
}
