<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Settings › General "CC email": one company address (app_setting 'cc_email',
 * empty by default) copied on the emails the system sends outside the app's
 * users. Today:
 *   - the Delivery note PDF to the storage emails when an Order is confirmed
 *     or its Confirmed note changed (Deliveries\StorageEmailNotifier);
 *   - the "Delivered" email to the branch manager (Deliveries\DeliveryNotifier).
 * It only rides along: an email that isn't sent isn't copied either. A new
 * email that should be copied passes its recipient through recipientsFor().
 */
final class CcEmail
{
    private const KEY = 'cc_email';

    private const CACHE = 'app_setting.cc_email';

    /** Memo for this request (the class is a singleton); '' = none. */
    private ?string $email = null;

    /**
     * The CC address, or null when none is set.
     */
    public static function email(): ?string
    {
        $self = app(self::class);
        $self->email ??= Cache::rememberForever(self::CACHE, fn () => self::read());

        return $self->email === '' ? null : $self->email;
    }

    /**
     * What to put in CC of an email to $to: the address, or nothing when none
     * is set or it is $to itself (never sent twice). For Mail::to($to)->cc(...).
     *
     * @return list<string>
     */
    public static function recipientsFor(string $to): array
    {
        $cc = self::email();

        return $cc === null || $cc === mb_strtolower(trim($to)) ? [] : [$cc];
    }

    /**
     * Saves the address (trimmed, lower case); null or '' removes it.
     */
    public static function set(?string $email, ?string $userId): void
    {
        $email = mb_strtolower(trim((string) $email));

        DB::table('app_setting')->upsert(
            [['key' => self::KEY, 'value' => $email, 'updated_by' => $userId, 'updated_at' => now()]],
            ['key'],
            ['value', 'updated_by', 'updated_at'],
        );

        self::flush();
    }

    public static function flush(): void
    {
        app(self::class)->email = null;
        Cache::forget(self::CACHE);
    }

    private static function read(): string
    {
        // Not caught as an error: that would abort an open Postgres transaction.
        $value = Schema::hasTable('app_setting')
            ? DB::table('app_setting')->where('key', self::KEY)->value('value')
            : null;

        return mb_strtolower(trim((string) $value));
    }
}
