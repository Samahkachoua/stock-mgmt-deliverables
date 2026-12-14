<?php

namespace App\Services\Stock;

use App\Support\DocNumbering;
use App\Support\Drafts\DraftUi;
use App\Support\Transactions\TypeUi;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Reference numbers like DN-ACME-2026-000045: the type's prefix, the
 * customer's code, the year and that customer's own counter for the type
 * (table doc_counter, one row per scope + customer + year). Taken inside the
 * save transaction: the counter row stays locked until commit, so two saves
 * never get the same number, and a save that fails gives its number back.
 * A customer's first operation of a year starts at 1 or continues from last
 * year (Settings › General, App\Support\DocNumbering).
 */
final class DocumentNumbers
{
    /** Width of the number part (000045). */
    private const DIGITS = 6;

    /** Trips (App\Services\Trips\TripService): TRP-ACME-2026-000001, doc_counter scope TRIP. */
    public const TRIP_PREFIX = 'TRP';

    public const TRIP_SCOPE = 'TRIP';

    public function forTransaction(TypeUi $type, string $customerId, int $year): string
    {
        return self::format($type->prefix(), $this->customerCode($customerId), $year, $this->take($type->code, $customerId, $year));
    }

    /**
     * A draft's reference, e.g. ORD-ACME-2026-000012 (scope DRAFT_<type>).
     */
    public function forDraft(DraftUi $draft, string $customerId, int $year): string
    {
        return self::format($draft->prefix(), $this->customerCode($customerId), $year, $this->take(self::draftScope($draft->code), $customerId, $year));
    }

    /**
     * A trip's reference, e.g. TRP-ACME-2026-000003 (scope TRIP).
     */
    public function forTrip(string $customerId, int $year): string
    {
        return self::format(self::TRIP_PREFIX, $this->customerCode($customerId), $year, $this->take(self::TRIP_SCOPE, $customerId, $year));
    }

    public static function format(string $prefix, string $customerCode, int $year, int $number): string
    {
        return sprintf('%s-%s-%04d-%0'.self::DIGITS.'d', $prefix, self::code($customerCode), $year, $number);
    }

    /**
     * A customer code as it appears in a number: upper case, anything other
     * than A-Z, 0-9 and "-" turned into "-".
     */
    public static function code(string $customerCode): string
    {
        $code = trim((string) preg_replace('/[^A-Z0-9-]+/', '-', strtoupper(trim($customerCode))), '-');

        return $code === '' ? 'X' : $code;
    }

    public static function draftScope(string $typeCode): string
    {
        return 'DRAFT_'.$typeCode;
    }

    /**
     * The next number of a customer's counter. Inserting the year's row and
     * raising it are one statement, so two first saves of a year don't clash.
     */
    private function take(string $scope, string $customerId, int $year): int
    {
        $bindings = ['s' => $scope, 'c' => $customerId, 'y' => $year];
        $start = '1';

        if (! DocNumbering::resetsYearly()) {
            $start = '(SELECT COALESCE(MAX(last_no), 0) + 1 FROM doc_counter WHERE scope = :s2 AND customer_id = :c2 AND year < :y2)';
            $bindings += ['s2' => $scope, 'c2' => $customerId, 'y2' => $year];
        }

        $row = DB::selectOne(
            'INSERT INTO doc_counter (scope, customer_id, year, last_no) VALUES (:s, :c, :y, '.$start.')
             ON CONFLICT (scope, customer_id, year) DO UPDATE SET last_no = doc_counter.last_no + 1
             RETURNING last_no',
            $bindings,
        );

        return (int) $row->last_no;
    }

    private function customerCode(string $customerId): string
    {
        $code = DB::table('customer')->where('id', $customerId)->value('code');

        if (! is_string($code)) {
            throw new InvalidArgumentException("Unknown customer [$customerId].");
        }

        return $code;
    }

    /**
     * Before per-customer numbers: one sequence per type (DN-2026-000123).
     * Kept only for the 2026_10_29 migration, which has already run.
     */
    public function next(TypeUi $type, int $year): string
    {
        $number = DB::selectOne('SELECT nextval(?::regclass) AS n', [self::sequence($type->code)])->n;

        return sprintf('%s-%04d-%06d', $type->prefix(), $year, $number);
    }

    /**
     * Before per-customer numbers, see next().
     */
    public function nextDraft(DraftUi $draft, int $year): string
    {
        $number = DB::selectOne('SELECT nextval(?::regclass) AS n', [self::sequence('DRAFT_'.$draft->code)])->n;

        return sprintf('%s-%04d-%06d', $draft->prefix(), $year, $number);
    }

    public static function sequence(string $typeCode): string
    {
        if (! preg_match('/^[A-Z][A-Z_]*$/', $typeCode)) {
            throw new InvalidArgumentException("Invalid transaction type code [$typeCode].");
        }

        return 'doc_no_'.strtolower($typeCode).'_seq';
    }
}
