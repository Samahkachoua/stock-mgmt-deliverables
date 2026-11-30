<?php

/*
 * Child process for ConcurrentNumbersTest: boots the app on its own database
 * connection, waits at the start line (a shared advisory lock the test holds
 * exclusively), then saves a Receipt for the customer. Prints one line of JSON
 * with the number it got.
 *
 *   php number-worker.php '{"barrier":123,"warehouse":"...","customer":"...","product":"...","user":"..."}'
 */

use App\Models\User;
use App\Services\Stock\Document;
use App\Services\Stock\DocumentLine;
use App\Services\Stock\PostingService;
use App\Support\CompanyTime;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$job = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);

// Start line: blocks until the test releases its exclusive lock.
DB::select('SELECT pg_advisory_lock_shared(?)', [$job['barrier']]);
DB::select('SELECT pg_advisory_unlock_shared(?)', [$job['barrier']]);

$transaction = app(PostingService::class)->post(
    new Document('IN', $job['warehouse'], $job['customer'], CompanyTime::today(), null, ['r1' => new DocumentLine($job['product'], 'PC', 1)]),
    User::findOrFail($job['user']),
);

echo json_encode(['ok' => true, 'doc_no' => $transaction->doc_no]);
