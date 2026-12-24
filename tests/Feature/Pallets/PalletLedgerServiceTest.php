<?php

use App\Models\Customer;
use App\Models\PalletMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Pallets\Exceptions\PalletBalanceNegative;
use App\Services\Pallets\Exceptions\PalletBeforeOpening;
use App\Services\Pallets\Exceptions\PalletDocumentInvalid;
use App\Services\Pallets\Exceptions\PalletDocumentTaken;
use App\Services\Pallets\Exceptions\PalletEntryInvalid;
use App\Services\Pallets\Exceptions\PalletMonthClosed;
use App\Services\Pallets\Exceptions\PalletMonthCloseRefused;
use App\Services\Pallets\Exceptions\PalletOpeningExists;
use App\Services\Pallets\Exceptions\PalletOpeningInUse;
use App\Services\Pallets\Exceptions\PalletOpeningMissing;
use App\Services\Pallets\PalletLedgerService;
use App\Services\Pallets\PalletMovementInput;
use App\Services\Stock\Exceptions\NotAllowed;
use App\Support\CompanyTime;
use App\Support\Pallets\PalletDocuments;
use App\Support\Pallets\PalletLedger;
use App\Support\Pallets\PalletMovementTypes;
use App\Support\Pallets\PalletScope;
use App\Support\Pallets\TransferMatch;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Stock;

/*
 * The daily tracker's writes (PalletLedgerService) and balances (pallet_day):
 * only pallets make the balance, same-day in and out net out, nothing goes
 * below 0 on any day, operations are picked once per type + warehouse +
 * storage status, every scope starts with its Opening, closed months don't
 * change, and every change is audited.
 */

beforeEach(function () {
    $this->stock = Stock::create();
    $this->user = $this->stock->user;
    $this->service = app(PalletLedgerService::class);
    $this->warehouse = $this->stock->warehouse;
    $this->customer = $this->stock->customer;
    $this->scope = new PalletScope($this->warehouse->id, $this->customer->id, 'FROZEN');
    // Mid-month dates of last month, so a month can be closed; the 1st opens it.
    $this->first = CompanyTime::today()->subMonthNoOverflow()->startOfMonth();
    $this->day = fn (int $n) => $this->first->addDays($n - 1);
});

/** An operation header (the tracker only reads it): type IN / OUT / TRANSFER, in a status. */
function trackerDocument(object $test, string $type, string $status, ?Warehouse $warehouse = null, ?Warehouse $to = null, ?Customer $customer = null): string
{
    return (string) DB::table('stock_transaction')->insertGetId([
        'doc_no' => 'TST-'.Str::upper(Str::random(10)),
        'transaction_type' => $type,
        'status' => $status,
        'warehouse_id' => ($warehouse ?? $test->warehouse)->id,
        'to_warehouse_id' => $to?->id,
        'customer_id' => ($customer ?? $test->customer)->id,
        'document_date' => CompanyTime::today()->toDateString(),
        'created_by' => $test->user->id,
    ], 'id');
}

/** A movement as the form would give it. */
function trackerInput(object $test, string $type, ?string $document, int|string $pallets, CarbonImmutable $date, array $extra = []): PalletMovementInput
{
    return new PalletMovementInput(
        customerId: $extra['customer'] ?? $test->customer->id,
        warehouseId: $extra['warehouse'] ?? $test->warehouse->id,
        storageStatus: $extra['status'] ?? 'FROZEN',
        date: $date,
        type: $type,
        transactionId: $document,
        pallets: (string) $pallets,
        looseBoxes: (string) ($extra['boxes'] ?? ''),
        pieces: (string) ($extra['pieces'] ?? ''),
        cbm: (string) ($extra['cbm'] ?? ''),
        palletsWrapped: (string) ($extra['wrapped'] ?? ''),
        handledPallets: (string) ($extra['handled'] ?? ''),
        overtime: (string) ($extra['overtime'] ?? ''),
        remarks: $extra['remarks'] ?? null,
        requestId: $extra['request'] ?? null,
    );
}

/** Receives $pallets on day $n (a new Receipt each time). */
function trackerReceive(object $test, int $pallets, int $n, array $extra = []): PalletMovement
{
    $receipt = trackerDocument($test, 'IN', 'POSTED', isset($extra['warehouse']) ? Warehouse::find($extra['warehouse']) : null);

    return $test->service->record(trackerInput($test, 'RECEIPT', $receipt, $pallets, ($test->day)($n), $extra), $test->user);
}

/** Delivers $pallets on day $n (a new dispatched Delivery note each time). */
function trackerDeliver(object $test, int $pallets, int $n, array $extra = []): PalletMovement
{
    $note = trackerDocument($test, 'OUT', 'DISPATCHED');

    return $test->service->record(trackerInput($test, 'DELIVERY', $note, $pallets, ($test->day)($n), $extra), $test->user);
}

function trackerOpen(object $test, int $pallets = 10, ?PalletScope $scope = null, int $n = 1): PalletMovement
{
    return $test->service->setOpening($scope ?? $test->scope, ($test->day)($n), (string) $pallets, $test->user);
}

/** pallet_day of day $n as [opening, in, out, adjusted, closing], or null. */
function trackerDay(object $test, int $n, ?PalletScope $scope = null): ?array
{
    $row = DB::table('pallet_day')->where(($scope ?? $test->scope)->where())->where('day', ($test->day)($n)->toDateString())->first();

    return $row === null ? null : [(int) $row->opening, (int) $row->pallets_in, (int) $row->pallets_out, (int) $row->adjusted, (int) $row->closing];
}

describe('balance', function () {
    it('is opening + in - out, from pallets only', function () {
        trackerOpen($this, 10);
        trackerReceive($this, 5, 3, ['boxes' => 40, 'pieces' => 900, 'cbm' => '12.5', 'wrapped' => 5, 'handled' => 2, 'overtime' => 1]);
        trackerDeliver($this, 3, 5, ['boxes' => 7]);

        expect(trackerDay($this, 1))->toBe([10, 0, 0, 0, 10])
            ->and(trackerDay($this, 3))->toBe([10, 5, 0, 0, 15])
            ->and(trackerDay($this, 5))->toBe([15, 0, 3, 0, 12])
            ->and(PalletLedger::balanceOn($this->scope, ($this->day)(4)))->toBe(15)
            ->and(PalletLedger::balanceOn($this->scope, ($this->day)(20)))->toBe(12);

        $day3 = DB::table('pallet_day')->where($this->scope->where())->where('day', ($this->day)(3)->toDateString())->first();
        expect((int) $day3->boxes_in)->toBe(40)
            ->and((int) $day3->pieces_in)->toBe(900)
            ->and((float) $day3->cbm_in)->toBe(12.5)
            ->and((int) $day3->wrapped)->toBe(5)
            ->and((int) $day3->handled)->toBe(2)
            ->and((int) $day3->overtime)->toBe(1);
    });

    it('keeps each warehouse, customer and storage status apart', function () {
        $ambient = new PalletScope($this->warehouse->id, $this->customer->id, 'AMBIENT');
        trackerOpen($this, 10);
        trackerOpen($this, 4, $ambient);
        trackerReceive($this, 6, 2, ['status' => 'AMBIENT']);

        expect(PalletLedger::balanceOn($this->scope, ($this->day)(2)))->toBe(10)
            ->and(PalletLedger::balanceOn($ambient, ($this->day)(2)))->toBe(10);
    });

    it('nets in and out of the same day: only the closing counts', function () {
        trackerOpen($this, 2);
        trackerReceive($this, 10, 4);
        trackerDeliver($this, 11, 4);

        expect(trackerDay($this, 4))->toBe([2, 10, 11, 0, 1]);
    });

    it('counts the opening in the balance, never as pallets in', function () {
        trackerOpen($this, 25);

        expect(trackerDay($this, 1))->toBe([25, 0, 0, 0, 25])
            ->and((int) DB::table('pallet_day')->where($this->scope->where())->sum('pallets_in'))->toBe(0);
    });

    it('opens the next month on the previous closing', function () {
        trackerOpen($this, 10);
        trackerDeliver($this, 4, 28);

        $next = $this->first->addMonthNoOverflow();
        expect(PalletLedger::closingBefore($this->scope, $next))->toBe(6)
            ->and(PalletLedger::day($this->scope, $next))->toBe(['opening' => 6, 'in' => 0, 'out' => 0, 'adjusted' => 0, 'closing' => 6]);
    });

    it('recalculates every later day after a back-dated change', function () {
        trackerOpen($this, 5);
        trackerReceive($this, 5, 10);
        $out = trackerDeliver($this, 8, 15);

        trackerReceive($this, 3, 4);
        expect(trackerDay($this, 10))->toBe([8, 5, 0, 0, 13])
            ->and(trackerDay($this, 15))->toBe([13, 0, 8, 0, 5]);

        $this->service->update($out, trackerInput($this, 'DELIVERY', $out->transactionIds()[0], 8, ($this->day)(12)), $this->user);
        expect(trackerDay($this, 15))->toBeNull()
            ->and(trackerDay($this, 12))->toBe([13, 0, 8, 0, 5]);

        $this->service->delete($out->fresh(), 'Entered twice', $this->user);
        expect(trackerDay($this, 12))->toBeNull()
            ->and(PalletLedger::balanceOn($this->scope, ($this->day)(20)))->toBe(13);
    });
});

describe('negative pallets', function () {
    it('refuses taking more than is there, and says how many are', function () {
        trackerOpen($this, 3);

        expect(fn () => trackerDeliver($this, 4, 2))->toThrow(function (PalletBalanceNegative $e) {
            expect($e->available)->toBe(3)
                ->and($e->field)->toBe('pallets')
                ->and($e->getMessage())->toContain('3');
        });
        expect(PalletMovement::query()->count())->toBe(1);
    });

    it('refuses a back-dated delivery that would leave a later day short', function () {
        trackerOpen($this, 5);
        trackerDeliver($this, 5, 10);

        // On day 4 there are 5, but day 10 already takes them all.
        expect(PalletLedger::availableOn($this->scope, ($this->day)(4)))->toBe(0)
            ->and(fn () => trackerDeliver($this, 1, 4))->toThrow(PalletBalanceNegative::class);
    });

    it('counts a delivery being edited as not there', function () {
        trackerOpen($this, 5);
        $out = trackerDeliver($this, 5, 10);

        expect(PalletLedger::availableOn($this->scope, ($this->day)(10), $out))->toBe(5);
        $this->service->update($out, trackerInput($this, 'DELIVERY', $out->transactionIds()[0], 4, ($this->day)(10)), $this->user);
        expect(PalletLedger::balanceOn($this->scope, ($this->day)(10)))->toBe(1);
    });

    it('refuses lowering or deleting a receipt that later deliveries need', function () {
        trackerOpen($this, 0);
        $in = trackerReceive($this, 6, 2);
        trackerDeliver($this, 5, 8);

        expect(fn () => $this->service->update($in, trackerInput($this, 'RECEIPT', $in->transactionIds()[0], 4, ($this->day)(2)), $this->user))
            ->toThrow(function (PalletBalanceNegative $e) {
                expect($e->getMessage())->toContain('1');
            });
        expect(fn () => $this->service->delete($in, 'Wrong', $this->user))->toThrow(PalletBalanceNegative::class)
            ->and($in->fresh()->pallets)->toBe(6)
            ->and($in->fresh()->deleted_at)->toBeNull();
    });

    it('is refused by the database too', function () {
        trackerOpen($this, 1);
        $note = trackerDocument($this, 'OUT', 'DISPATCHED');
        DB::table('pallet_movement')->insert([
            ...$this->scope->where(), 'movement_date' => ($this->day)(3)->toDateString(), 'movement_type' => 'DELIVERY',
            'pallets' => 2, 'created_by' => $this->user->id,
        ]);

        expect(fn () => DB::select('SELECT fn_pallet_recalc(?, ?, ?, ?)', [$this->warehouse->id, $this->customer->id, 'FROZEN', ($this->day)(3)->toDateString()]))
            ->toThrow(QueryException::class, 'Pallet balance negative');
    });
});

describe('what a movement needs', function () {
    it('needs pallets or loose boxes', function () {
        trackerOpen($this);
        $receipt = trackerDocument($this, 'IN', 'POSTED');

        expect(fn () => $this->service->record(trackerInput($this, 'RECEIPT', $receipt, 0, ($this->day)(2), ['wrapped' => 3, 'overtime' => 1]), $this->user))
            ->toThrow(PalletEntryInvalid::class, __('tracker.errors.pallets_or_boxes'));

        // Loose boxes alone are a movement: the balance doesn't change.
        $this->service->record(trackerInput($this, 'RECEIPT', $receipt, 0, ($this->day)(2), ['boxes' => 12, 'overtime' => 1]), $this->user);
        expect(trackerDay($this, 2))->toBe([10, 0, 0, 0, 10]);
    });

    it('refuses wrapping or overtime alone in the database too', function () {
        trackerOpen($this);
        $receipt = trackerDocument($this, 'IN', 'POSTED');

        expect(fn () => DB::table('pallet_movement')->insert([
            ...$this->scope->where(), 'movement_date' => ($this->day)(2)->toDateString(), 'movement_type' => 'RECEIPT',
            'pallets_wrapped' => 3, 'created_by' => $this->user->id,
        ]))->toThrow(QueryException::class);
    });

    it('lets wrapping be more than the movement\'s pallets', function () {
        trackerOpen($this);
        $movement = trackerReceive($this, 2, 3, ['wrapped' => 9]);

        expect($movement->pallets_wrapped)->toBe(9);
    });

    it('needs an operation, a type and whole numbers', function (string $type, ?string $document, string $pallets, string $field) {
        trackerOpen($this);

        expect(fn () => $this->service->record(trackerInput($this, $type, $document, $pallets, ($this->day)(2)), $this->user))
            ->toThrow(fn (PalletEntryInvalid $e) => expect($e->field)->toBe($field));
    })->with([
        'no operation' => ['RECEIPT', null, '3', 'document'],
        'an opening is not a movement' => ['OPENING', null, '3', 'type'],
        'unknown type' => ['MOVE', null, '3', 'type'],
        'decimal pallets' => ['RECEIPT', '1', '2.5', 'pallets'],
        'too many pallets' => ['RECEIPT', '1', '1000000', 'pallets'],
    ]);

    it('refuses a date in the future', function () {
        $this->first = CompanyTime::today();
        trackerOpen($this);
        $receipt = trackerDocument($this, 'IN', 'POSTED');

        expect(fn () => $this->service->record(trackerInput($this, 'RECEIPT', $receipt, 1, CompanyTime::today()->addDay()), $this->user))
            ->toThrow(fn (PalletEntryInvalid $e) => expect($e->field)->toBe('date'));
    });

    it('links only an operation of the customer, warehouse, kind and status the type allows', function (string $type, string $docType, string $status, string $where) {
        trackerOpen($this, 50);
        $other = Warehouse::factory()->create();
        $document = trackerDocument(
            $this, $docType, $status,
            warehouse: $where === 'other warehouse' ? $other : null,
            customer: $where === 'other customer' ? Customer::factory()->create() : null,
        );

        expect(fn () => $this->service->record(trackerInput($this, $type, $document, 1, ($this->day)(2)), $this->user))
            ->toThrow(PalletDocumentInvalid::class);
    })->with([
        'a delivery note not dispatched yet' => ['DELIVERY', 'OUT', 'CONFIRMED', 'here'],
        'a cancelled delivery note' => ['DELIVERY', 'OUT', 'CANCELLED', 'here'],
        'a receipt as a delivery' => ['DELIVERY', 'IN', 'POSTED', 'here'],
        'a cancelled receipt' => ['RECEIPT', 'IN', 'CANCELLED', 'here'],
        'another customer\'s receipt' => ['RECEIPT', 'IN', 'POSTED', 'other customer'],
        'another warehouse\'s receipt' => ['RECEIPT', 'IN', 'POSTED', 'other warehouse'],
    ]);

    it('links a real posted receipt', function () {
        trackerOpen($this, 0);
        $receipt = $this->stock->post('IN', [$this->stock->line('BEANS', 960)]);

        $movement = $this->service->record(trackerInput($this, 'RECEIPT', $receipt->id, 2, ($this->day)(2)), $this->user);
        expect($movement->transactionIds()[0])->toBe($receipt->id);
    });

    it('links an operation once per type, warehouse and storage status', function () {
        trackerOpen($this, 20);
        trackerOpen($this, 20, new PalletScope($this->warehouse->id, $this->customer->id, 'AMBIENT'));
        $note = trackerDocument($this, 'OUT', 'POSTED');

        $this->service->record(trackerInput($this, 'DELIVERY', $note, 2, ($this->day)(3)), $this->user);
        // The same note with ambient goods: a second movement.
        $this->service->record(trackerInput($this, 'DELIVERY', $note, 1, ($this->day)(3), ['status' => 'AMBIENT']), $this->user);

        expect(fn () => $this->service->record(trackerInput($this, 'DELIVERY', $note, 1, ($this->day)(4)), $this->user))
            ->toThrow(PalletDocumentTaken::class)
            ->and(PalletDocuments::candidates(PalletMovementTypes::get('DELIVERY'), $this->customer->id, $this->warehouse->id, 'FROZEN'))->toBe([])
            ->and(PalletDocuments::candidates(PalletMovementTypes::get('DELIVERY'), $this->customer->id, $this->warehouse->id, 'CHILLED'))->toHaveCount(1);
    });

    it('lists the operations of the chosen day, and finds another day\'s by number', function () {
        $day = CompanyTime::today()->subDays(3);
        $today = trackerDocument($this, 'IN', 'POSTED');
        $then = trackerDocument($this, 'IN', 'POSTED');
        DB::table('stock_transaction')->where('id', $then)->update(['document_date' => $day->toDateString()]);
        // A transfer sent earlier and received on $day, late in the evening company time.
        $transfer = trackerDocument($this, 'TRANSFER', 'RECEIVED', Warehouse::factory()->create(['name' => 'Riyadh']), $this->warehouse);
        DB::table('stock_transaction')->where('id', $transfer)->update([
            'document_date' => $day->subDays(2)->toDateString(),
            'received_at' => $day->setTimezone(CompanyTime::zone())->setTime(23, 30)->utc(),
        ]);
        $ids = fn (string $type, ?CarbonImmutable $on, string $search = '') => array_column(
            PalletDocuments::candidates(PalletMovementTypes::get($type), $this->customer->id, $this->warehouse->id, 'FROZEN', $search, null, $on), 'id');
        $number = DB::table('stock_transaction')->where('id', $today)->value('doc_no');

        expect($ids('RECEIPT', $day))->toBe([$then])
            ->and($ids('RECEIPT', CompanyTime::today()))->toBe([$today])
            ->and($ids('RECEIPT', null))->toHaveCount(2)
            ->and($ids('RECEIPT', $day, $number))->toBe([$today])
            ->and($ids('TRANSFER_IN', $day))->toBe([$transfer])
            ->and($ids('TRANSFER_IN', $day->addDay()))->toBe([]);
    });

    it('says which movement already counts an operation of the day', function () {
        trackerOpen($this, 20);
        $note = trackerDocument($this, 'OUT', 'POSTED');
        DB::table('stock_transaction')->where('id', $note)->update(['document_date' => ($this->day)(3)->toDateString()]);
        $movement = $this->service->record(trackerInput($this, 'DELIVERY', $note, 2, ($this->day)(4)), $this->user);
        $delivery = PalletMovementTypes::get('DELIVERY');
        $args = fn (string $status, string $search = '', ?string $except = null) => [$delivery, $this->customer->id, $this->warehouse->id, $status, $search, $except, ($this->day)(3)];

        expect(PalletDocuments::candidates(...$args('FROZEN')))->toBe([])
            ->and(PalletDocuments::linked(...$args('FROZEN')))->toBe([[
                'id' => $note, 'reference' => DB::table('stock_transaction')->where('id', $note)->value('doc_no'), 'date' => ($this->day)(3)->toDateString(),
                'movement_id' => $movement->id, 'movement_date' => ($this->day)(4)->toDateString(),
            ]])
            // Another storage status may still link it; editing that movement offers it again.
            ->and(PalletDocuments::linked(...$args('CHILLED')))->toBe([])
            ->and(PalletDocuments::candidates(...$args('CHILLED')))->toHaveCount(1)
            ->and(PalletDocuments::linked(...$args('FROZEN', '', $movement->id)))->toBe([]);
    });

    it('saves a form submitted twice once', function () {
        trackerOpen($this);
        $receipt = trackerDocument($this, 'IN', 'POSTED');
        $request = (string) Str::uuid();

        $first = $this->service->record(trackerInput($this, 'RECEIPT', $receipt, 2, ($this->day)(2), ['request' => $request]), $this->user);
        $second = $this->service->record(trackerInput($this, 'RECEIPT', $receipt, 2, ($this->day)(2), ['request' => $request]), $this->user);

        expect($second->id)->toBe($first->id)
            ->and(PalletLedger::balanceOn($this->scope, ($this->day)(2)))->toBe(12);
    });
});

describe('transfers', function () {
    it('takes pallets out where it leaves and in where it arrives, each on its own', function () {
        $jeddah = $this->warehouse;
        $riyadh = Warehouse::factory()->create(['name' => 'Riyadh']);
        DB::table('user_warehouse')->insert(['user_id' => $this->user->id, 'warehouse_id' => $riyadh->id]);
        $there = new PalletScope($riyadh->id, $this->customer->id, 'FROZEN');
        trackerOpen($this, 10);
        trackerOpen($this, 0, $there);
        $transfer = trackerDocument($this, 'TRANSFER', 'DISPATCHED', $jeddah, $riyadh);

        $out = $this->service->record(trackerInput($this, 'TRANSFER_OUT', $transfer, 6, ($this->day)(5)), $this->user);
        expect($out->other_warehouse_id)->toBe($riyadh->id)
            ->and(PalletLedger::balanceOn($this->scope, ($this->day)(5)))->toBe(4)
            ->and(TransferMatch::for($transfer)['problem'])->toBe(TransferMatch::IN_MISSING);

        $in = $this->service->record(trackerInput($this, 'TRANSFER_IN', $transfer, 5, ($this->day)(6), ['warehouse' => $riyadh->id]), $this->user);
        expect($in->other_warehouse_id)->toBe($jeddah->id)
            ->and(PalletLedger::balanceOn($there, ($this->day)(6)))->toBe(5)
            ->and(TransferMatch::for($transfer))->toBe(['statuses' => ['FROZEN' => ['out' => 6, 'in' => 5]], 'problem' => TransferMatch::PALLETS_DIFFER]);

        $this->service->update($in, trackerInput($this, 'TRANSFER_IN', $transfer, 6, ($this->day)(6), ['warehouse' => $riyadh->id]), $this->user);
        expect(TransferMatch::for($transfer)['problem'])->toBeNull();
    });

    it('enters a transfer in only where it arrives', function () {
        $riyadh = Warehouse::factory()->create();
        trackerOpen($this);
        $transfer = trackerDocument($this, 'TRANSFER', 'DISPATCHED', $this->warehouse, $riyadh);

        expect(fn () => $this->service->record(trackerInput($this, 'TRANSFER_IN', $transfer, 1, ($this->day)(3)), $this->user))
            ->toThrow(PalletDocumentInvalid::class);
    });
});

describe('opening', function () {
    it('must come first: no movement before a scope has its opening', function () {
        $receipt = trackerDocument($this, 'IN', 'POSTED');

        expect(fn () => $this->service->record(trackerInput($this, 'RECEIPT', $receipt, 1, ($this->day)(2)), $this->user))
            ->toThrow(PalletOpeningMissing::class, __('tracker.errors.opening_missing', ['customer' => 'Acme Foods', 'status' => __('items.storage.codes.FROZEN'), 'warehouse' => 'Beirut Main']));

        trackerOpen($this, 0);
        trackerReceive($this, 1, 2);
        expect(PalletLedger::balanceOn($this->scope, ($this->day)(2)))->toBe(1);
    });

    it('is set once; later corrections are adjustments', function () {
        trackerOpen($this, 10);

        expect(fn () => trackerOpen($this, 12))->toThrow(PalletOpeningExists::class);
    });

    it('takes movements on its own day, whatever the company time zone', function (string $zone) {
        CompanyTime::set($zone, $this->user->id);
        $this->first = CompanyTime::today();
        trackerOpen($this, 4);

        trackerDeliver($this, 4, 1);
        expect(PalletLedger::balanceOn($this->scope, CompanyTime::today()))->toBe(0);
    })->with(['Asia/Riyadh', 'America/New_York', 'UTC']);

    it('refuses a movement dated before it', function () {
        trackerOpen($this, 10, n: 5);

        expect(fn () => trackerReceive($this, 1, 3))->toThrow(PalletBeforeOpening::class);
    });

    it('is refused by the database when missing', function () {
        $receipt = trackerDocument($this, 'IN', 'POSTED');

        expect(fn () => DB::table('pallet_movement')->insert([
            ...$this->scope->where(), 'movement_date' => ($this->day)(2)->toDateString(), 'movement_type' => 'RECEIPT',
            'pallets' => 1, 'created_by' => $this->user->id,
        ]))->toThrow(QueryException::class, 'Pallet opening missing');
    });

    it('can be deleted only while nothing stands on it', function () {
        $opening = trackerOpen($this, 3);
        trackerReceive($this, 1, 2);

        expect(fn () => $this->service->delete($opening, 'Wrong customer', $this->user))->toThrow(PalletOpeningInUse::class);
    });

    it('is not changed through update', function () {
        $opening = trackerOpen($this, 3);

        expect(fn () => $this->service->update($opening, trackerInput($this, 'RECEIPT', '1', 4, ($this->day)(1)), $this->user))
            ->toThrow(PalletEntryInvalid::class, __('tracker.errors.not_editable'));
    });
});

describe('adjustment', function () {
    it('saves the counted pallets and the difference', function () {
        trackerOpen($this, 10);
        trackerReceive($this, 2, 3);

        $adjustment = $this->service->adjust($this->scope, ($this->day)(6), '9', 'STOCK_COUNT_VARIANCE', 'Count after audit', $this->user);

        expect($adjustment->movement_type)->toBe('ADJUSTMENT_OUT')
            ->and($adjustment->pallets)->toBe(3)
            ->and($adjustment->counted_pallets)->toBe(9)
            ->and($adjustment->system_pallets)->toBe(12)
            ->and(trackerDay($this, 6))->toBe([12, 0, 0, -3, 9]);

        $more = $this->service->adjust($this->scope, ($this->day)(7), '11', 'DATA_ENTRY_CORRECTION', null, $this->user);
        expect($more->movement_type)->toBe('ADJUSTMENT_IN')
            ->and(trackerDay($this, 7))->toBe([9, 0, 0, 2, 11]);
    });

    it('needs a difference and a reason', function () {
        trackerOpen($this, 10);

        expect(fn () => $this->service->adjust($this->scope, ($this->day)(2), '10', 'OTHER', null, $this->user))
            ->toThrow(fn (PalletEntryInvalid $e) => expect($e->field)->toBe('counted'))
            ->and(fn () => $this->service->adjust($this->scope, ($this->day)(2), '8', 'IMPORT_RECONCILE', null, $this->user))
            ->toThrow(fn (PalletEntryInvalid $e) => expect($e->field)->toBe('reason'));
    });

    it('can\'t leave a later day short', function () {
        trackerOpen($this, 10);
        trackerDeliver($this, 8, 9);

        expect(fn () => $this->service->adjust($this->scope, ($this->day)(4), '5', 'LOSS_THEFT', null, $this->user))
            ->toThrow(PalletBalanceNegative::class);
    });
});

describe('month close', function () {
    it('locks a closed month\'s movements, in the service and in the database', function () {
        trackerOpen($this, 10);
        $in = trackerReceive($this, 2, 3);
        $this->service->closeMonth($this->warehouse->id, $this->first, $this->user);

        expect(fn () => trackerReceive($this, 1, 4))->toThrow(PalletMonthClosed::class)
            ->and(fn () => $this->service->update($in, trackerInput($this, 'RECEIPT', $in->transactionIds()[0], 3, ($this->day)(3)), $this->user))->toThrow(PalletMonthClosed::class)
            ->and(fn () => $this->service->delete($in, 'Late', $this->user))->toThrow(PalletMonthClosed::class)
            ->and(fn () => DB::transaction(fn () => DB::table('pallet_movement')->where('id', $in->id)->update(['pallets' => 9])))->toThrow(QueryException::class, 'Pallet month closed')
            ->and(fn () => DB::transaction(fn () => DB::table('pallet_movement')->where('id', $in->id)->delete()))->toThrow(QueryException::class, 'Pallet month closed');
    });

    it('closes only ended months, in order, and reopens only the latest', function () {
        $this->first = CompanyTime::today()->subMonthsNoOverflow(2)->startOfMonth();
        $previous = $this->first->addMonthNoOverflow();
        trackerOpen($this, 10);

        expect(fn () => $this->service->closeMonth($this->warehouse->id, CompanyTime::today(), $this->user))->toThrow(PalletMonthCloseRefused::class, __('tracker.errors.month_not_ended', ['month' => CompanyTime::today()->translatedFormat('F Y')]))
            ->and(fn () => $this->service->closeMonth($this->warehouse->id, $previous, $this->user))->toThrow(PalletMonthCloseRefused::class, __('tracker.errors.earlier_month_open', ['month' => $this->first->translatedFormat('F Y')]));

        $this->service->closeMonth($this->warehouse->id, $this->first, $this->user);
        $this->service->closeMonth($this->warehouse->id, $previous, $this->user);

        expect(fn () => $this->service->closeMonth($this->warehouse->id, $previous, $this->user))->toThrow(PalletMonthCloseRefused::class)
            ->and(fn () => $this->service->reopenMonth($this->warehouse->id, $this->first, 'Late receipt', $this->user))->toThrow(PalletMonthCloseRefused::class, __('tracker.errors.later_month_closed', ['month' => $previous->translatedFormat('F Y')]))
            ->and(fn () => $this->service->reopenMonth($this->warehouse->id, $previous, ' ', $this->user))->toThrow(PalletMonthCloseRefused::class);

        $this->service->reopenMonth($this->warehouse->id, $previous, 'Late receipt', $this->user);
        $this->service->reopenMonth($this->warehouse->id, $this->first, 'Late receipt', $this->user);
        trackerReceive($this, 1, 20);
        $this->service->closeMonth($this->warehouse->id, $this->first, $this->user);

        expect(DB::table('pallet_month_close')->where('warehouse_id', $this->warehouse->id)->count())->toBe(3)
            ->and(DB::table('audit_log')->where('entity', 'pallet_month_close')->orderBy('id')->pluck('action')->all())->toBe(['CLOSE', 'CLOSE', 'REOPEN', 'REOPEN', 'CLOSE']);
    });

    it('closes a month for one warehouse only', function () {
        $other = Warehouse::factory()->create();
        DB::table('user_warehouse')->insert(['user_id' => $this->user->id, 'warehouse_id' => $other->id]);
        $there = new PalletScope($other->id, $this->customer->id, 'FROZEN');
        trackerOpen($this, 10);
        trackerOpen($this, 10, $there);
        $this->service->closeMonth($this->warehouse->id, $this->first, $this->user);

        trackerReceive($this, 1, 9, ['warehouse' => $other->id]);
        expect(PalletLedger::balanceOn($there, ($this->day)(9)))->toBe(11);
    });
});

describe('audit and permissions', function () {
    it('records who created, changed and deleted a movement, with the values before and after', function () {
        trackerOpen($this, 10);
        $in = trackerReceive($this, 2, 3);
        $this->service->update($in, trackerInput($this, 'RECEIPT', $in->transactionIds()[0], 4, ($this->day)(3), ['remarks' => 'Recounted']), $this->user);
        $this->service->delete($in->fresh(), 'Entered twice', $this->user);

        $rows = DB::table('audit_log')->where('entity', 'pallet_movement')->where('entity_id', $in->id)->orderBy('id')->get();
        $update = json_decode($rows[1]->after_data, true);
        $before = json_decode($rows[1]->before_data, true);

        expect($rows->pluck('action')->all())->toBe(['CREATE', 'UPDATE', 'DELETE'])
            ->and($rows->pluck('user_id')->unique()->all())->toBe([$this->user->id])
            ->and((int) $before['pallets'])->toBe(2)
            ->and((int) $update['pallets'])->toBe(4)
            ->and($update['remarks'])->toBe('Recounted')
            ->and(json_decode($rows[2]->after_data, true)['reason'])->toBe('Entered twice')
            ->and($in->fresh()->deleted_by)->toBe($this->user->id);
    });

    it('lets each role do only what it may', function () {
        trackerOpen($this, 10);
        $operator = userWithRole('OPERATOR', $this->warehouse);
        $receipt = trackerDocument($this, 'IN', 'POSTED');

        $movement = $this->service->record(trackerInput($this, 'RECEIPT', $receipt, 1, ($this->day)(2)), $operator);

        expect(fn () => $this->service->update($movement, trackerInput($this, 'RECEIPT', $receipt, 2, ($this->day)(2)), $operator))->toThrow(NotAllowed::class)
            ->and(fn () => $this->service->delete($movement, 'x', $operator))->toThrow(NotAllowed::class)
            ->and(fn () => $this->service->adjust($this->scope, ($this->day)(3), '4', 'OTHER', null, $operator))->toThrow(NotAllowed::class)
            ->and(fn () => $this->service->closeMonth($this->warehouse->id, $this->first, $operator))->toThrow(NotAllowed::class)
            ->and(fn () => $this->service->reopenMonth($this->warehouse->id, $this->first, 'x', userWithRole('MANAGER', $this->warehouse)))->toThrow(NotAllowed::class);
    });

    it('keeps users to their warehouses and customer users out', function () {
        trackerOpen($this, 10);
        $elsewhere = userWithRole('MANAGER', Warehouse::factory()->create());
        $receipt = trackerDocument($this, 'IN', 'POSTED');

        expect(fn () => $this->service->record(trackerInput($this, 'RECEIPT', $receipt, 1, ($this->day)(2)), $elsewhere))
            ->toThrow(fn (PalletEntryInvalid $e) => expect($e->field)->toBe('warehouse'));

        $customerUser = userWithRole('ADMIN', $this->warehouse);
        User::whereKey($customerUser->id)->update(['customer_id' => $this->customer->id]);

        expect(fn () => $this->service->record(trackerInput($this, 'RECEIPT', $receipt, 1, ($this->day)(2)), $customerUser->fresh()))
            ->toThrow(NotAllowed::class);
    });
});
