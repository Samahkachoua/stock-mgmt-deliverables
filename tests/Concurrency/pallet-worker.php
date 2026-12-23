<?php

/*
 * Child process for ConcurrentPalletDeliveryTest: boots the app on its own
 * database connection, waits at the start line (a shared advisory lock the
 * test holds exclusively), then records a delivery in the daily tracker.
 * Prints one line of JSON.
 *
 * Each worker takes its own Delivery note of "notes" (the first to get a
 * try-lock takes the first one), so the two compete only for the pallets.
 *
 *   php pallet-worker.php '{"barrier":123,"notes":["...","..."],"customer":"...","warehouse":"...","user":"...","pallets":10}'
 */

use App\Models\User;
use App\Services\Pallets\PalletLedgerService;
use App\Services\Pallets\PalletMovementInput;
use App\Services\Stock\Exceptions\StockException;
use App\Support\CompanyTime;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$job = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$first = (int) DB::selectOne('SELECT CASE WHEN pg_try_advisory_lock(?) THEN 1 ELSE 0 END AS got', [$job['barrier'] + 1])->got === 1;
$note = $job['notes'][$first ? 0 : 1];

// Start line: blocks until the test releases its exclusive lock.
DB::select('SELECT pg_advisory_lock_shared(?)', [$job['barrier']]);
DB::select('SELECT pg_advisory_unlock_shared(?)', [$job['barrier']]);

try {
    app(PalletLedgerService::class)->record(new PalletMovementInput(
        customerId: $job['customer'],
        warehouseId: $job['warehouse'],
        storageStatus: 'FROZEN',
        date: CompanyTime::today(),
        type: 'DELIVERY',
        transactionId: $note,
        pallets: (string) $job['pallets'],
    ), User::findOrFail($job['user']));

    echo json_encode(['ok' => true]);
} catch (StockException $e) {
    echo json_encode(['ok' => false, 'error' => class_basename($e), 'message' => $e->getMessage()]);
}
