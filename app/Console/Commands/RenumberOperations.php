<?php

namespace App\Console\Commands;

use App\Services\Stock\DocumentNumbers;
use App\Support\CompanyTime;
use App\Support\DocNumbering;
use App\Support\Drafts\DraftTypes;
use App\Support\Transactions\TransactionTypes;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One-off: gives every existing operation and draft its per-customer number
 * (DN-2026-000123 → DN-ACME-2026-000004), the way App\Services\Stock\DocumentNumbers
 * numbers new ones: per customer and scope, in the order they were created,
 * the year being the company-time year they were created in, restarting
 * every year only if Settings › General says so. Also uses the type's current
 * prefix, so old ISS- / DRI- numbers become DN- / ORD-.
 *
 * Without --apply it only shows what would change. With --apply, in one
 * transaction (tables locked against saves, reads still work):
 *   - the number before is kept in old_doc_no (only the first time), so old
 *     links redirect and searches still find it;
 *   - doc_counter is rebuilt, so new saves continue each series;
 *   - notifications and opening-balance import results show the new number.
 * The full old → new list goes to storage/app/renumber-<time>.csv either way.
 * Running it again changes nothing. Take a database backup before --apply.
 */
class RenumberOperations extends Command
{
    protected $signature = 'operations:renumber {--apply : Write the new numbers (without it, only shows what would change)}';

    protected $description = 'Renumber existing operations and drafts per customer (DN-ACME-2026-000001).';

    private const TABLES = ['stock_transaction', 'stock_draft'];

    public function handle(): int
    {
        if (($clashes = $this->codeClashes()) !== []) {
            $this->error('These customers would get the same code in operation numbers. Give each a different code in Settings › Customers first:');

            foreach ($clashes as $code => $names) {
                $this->line("  $code: ".implode(', ', $names));
            }

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');

        return DB::transaction(function () use ($apply) {
            if ($apply) {
                // Nobody may save an operation meanwhile; reading still works.
                DB::statement('LOCK TABLE stock_transaction, stock_draft, doc_counter IN EXCLUSIVE MODE');
            }

            [$changes, $counters, $skipped, $summary] = $this->plan();

            $this->report($changes, $skipped, $summary);
            $file = $this->writeCsv($changes);
            $this->line("Full list: $file");

            if (! $apply) {
                $this->warn('Dry run: nothing changed. Run again with --apply to write the new numbers (take a backup first).');

                return self::SUCCESS;
            }

            $this->write($changes, $counters);
            $this->info(count($changes).' number(s) changed.');

            return self::SUCCESS;
        });
    }

    /**
     * Customers whose codes become the same in a number ("acme" and "ACME").
     *
     * @return array<string, list<string>>
     */
    private function codeClashes(): array
    {
        return DB::table('customer')->orderBy('name')->get(['code', 'name'])
            ->groupBy(fn ($customer) => DocumentNumbers::code((string) $customer->code))
            ->filter(fn ($group) => $group->count() > 1)
            ->map(fn ($group) => $group->pluck('name')->map(fn ($name) => (string) $name)->all())
            ->all();
    }

    /**
     * Every operation's new number, the counters that result, and what was left out.
     *
     * @return array{0: list<array{table: string, id: string, old: string, new: string}>, 1: array<string, int>, 2: list<string>, 3: array<string, array{customer: string, scope: string, count: int, first: string, last: string}>}
     */
    private function plan(): array
    {
        $resets = DocNumbering::resetsYearly();
        $codes = DB::table('customer')->pluck('code', 'id')->map(fn ($code) => (string) $code)->all();
        $prefixes = [];

        foreach (TransactionTypes::all() as $type) {
            $prefixes['stock_transaction'][$type->code] = $type->prefix();
        }

        foreach (DraftTypes::all() as $draft) {
            $prefixes['stock_draft'][$draft->code] = $draft->prefix();
        }

        $changes = [];
        $skipped = [];
        $summary = [];
        /** @var array<string, int> "scope|customer|year" => last number */
        $counters = [];
        /** @var array<string, int> "scope|customer" => running number (no yearly restart) */
        $running = [];

        foreach (self::TABLES as $table) {
            $rows = DB::table($table)
                ->orderBy('created_at')->orderBy('id')
                ->get(['id', 'doc_no', 'transaction_type', 'customer_id', 'created_at']);

            foreach ($rows as $row) {
                if ($row->customer_id === null || ! isset($codes[$row->customer_id], $prefixes[$table][$row->transaction_type])) {
                    $skipped[] = (string) $row->doc_no;

                    continue;
                }

                $customer = (string) $row->customer_id;
                $scope = $table === 'stock_draft' ? DocumentNumbers::draftScope($row->transaction_type) : (string) $row->transaction_type;
                $year = CompanyTime::local($row->created_at)->year;
                $key = "$scope|$customer|$year";

                $number = $resets
                    ? ($counters[$key] ?? 0) + 1
                    : ($running["$scope|$customer"] ?? 0) + 1;
                $running["$scope|$customer"] = $number;
                $counters[$key] = $number;

                $new = DocumentNumbers::format($prefixes[$table][$row->transaction_type], $codes[$customer], $year, $number);
                $group = "$customer|$scope";
                $summary[$group] ??= ['customer' => DocumentNumbers::code($codes[$customer]), 'scope' => $scope, 'count' => 0, 'first' => $new, 'last' => $new];
                $summary[$group]['count']++;
                $summary[$group]['last'] = $new;

                if ($new !== $row->doc_no) {
                    $changes[] = ['table' => $table, 'id' => (string) $row->id, 'old' => (string) $row->doc_no, 'new' => $new];
                }
            }
        }

        return [$changes, $counters, $skipped, $summary];
    }

    /**
     * @param  list<array{table: string, id: string, old: string, new: string}>  $changes
     * @param  list<string>  $skipped
     * @param  array<string, array{customer: string, scope: string, count: int, first: string, last: string}>  $summary
     */
    private function report(array $changes, array $skipped, array $summary): void
    {
        usort($summary, fn (array $a, array $b) => [$a['customer'], $a['scope']] <=> [$b['customer'], $b['scope']]);

        $this->table(['Customer', 'Operation', 'Count', 'First', 'Last'], array_map(
            fn (array $group) => [$group['customer'], $group['scope'], $group['count'], $group['first'], $group['last']],
            $summary,
        ));

        if ($changes !== []) {
            $this->line('For example:');

            foreach (array_slice($changes, 0, 10) as $change) {
                $this->line("  {$change['old']} → {$change['new']}");
            }
        }

        $this->line(count($changes).' of '.array_sum(array_column($summary, 'count')).' number(s) change.');

        if ($skipped !== []) {
            $this->warn('Kept as they are (no customer or unknown type): '.implode(', ', $skipped));
        }
    }

    /**
     * @param  list<array{table: string, id: string, old: string, new: string}>  $changes
     */
    private function writeCsv(array $changes): string
    {
        $path = storage_path('app/renumber-'.now()->format('Ymd-His').'.csv');
        $handle = fopen($path, 'w');

        if ($handle === false) {
            return '(could not write '.$path.')';
        }

        fputcsv($handle, ['table', 'id', 'old_number', 'new_number']);

        foreach ($changes as $change) {
            fputcsv($handle, [$change['table'], $change['id'], $change['old'], $change['new']]);
        }

        fclose($handle);

        return $path;
    }

    /**
     * @param  list<array{table: string, id: string, old: string, new: string}>  $changes
     * @param  array<string, int>  $counters
     */
    private function write(array $changes, array $counters): void
    {
        foreach (self::TABLES as $table) {
            $rows = array_values(array_filter($changes, fn (array $change) => $change['table'] === $table));

            foreach (array_chunk($rows, 500) as $chunk) {
                $ids = array_column($chunk, 'id');

                // Keep the first number it ever had; then a placeholder, so no
                // new number clashes (UNIQUE) with one not yet moved.
                DB::table($table)->whereIn('id', $ids)->update([
                    'old_doc_no' => DB::raw('COALESCE(old_doc_no, doc_no)'),
                    'doc_no' => DB::raw("'TMP-' || id"),
                ]);
            }

            foreach (array_chunk($rows, 500) as $chunk) {
                $values = implode(', ', array_fill(0, count($chunk), '(?::bigint, ?)'));
                $bindings = array_merge(...array_map(fn (array $change) => [$change['id'], $change['new']], $chunk));

                DB::update("UPDATE $table AS t SET doc_no = v.doc_no FROM (VALUES $values) AS v(id, doc_no) WHERE t.id = v.id", $bindings);
            }

            // The bell's text shows the number it was written with.
            DB::update("UPDATE notification AS n SET params = jsonb_set(n.params, '{reference}', to_jsonb(t.doc_no))
                FROM $table AS t
                WHERE n.entity = ? AND n.entity_id = t.id AND n.params->>'reference' IS NOT NULL
                  AND n.params->>'reference' IS DISTINCT FROM t.doc_no", [$table]);
        }

        $this->renameImportResults($changes);

        DB::table('doc_counter')->delete();

        foreach (array_chunk($counters, 500, true) as $chunk) {
            DB::table('doc_counter')->insert(array_map(function (string $key, int $last) {
                [$scope, $customer, $year] = explode('|', $key);

                return ['scope' => $scope, 'customer_id' => $customer, 'year' => (int) $year, 'last_no' => $last];
            }, array_keys($chunk), $chunk));
        }
    }

    /**
     * An opening-balance import lists the operations it created by number.
     *
     * @param  list<array{table: string, id: string, old: string, new: string}>  $changes
     */
    private function renameImportResults(array $changes): void
    {
        $renamed = array_column(array_filter($changes, fn (array $change) => $change['table'] === 'stock_transaction'), 'new', 'old');

        if ($renamed === []) {
            return;
        }

        $jobs = DB::table('import_job')->whereRaw("jsonb_typeof(result->'documents') = 'array'")->get(['id', 'result']);

        foreach ($jobs as $job) {
            $result = json_decode((string) $job->result, true);

            if (! is_array($result) || ! is_array($result['documents'] ?? null)) {
                continue;
            }

            $documents = array_map(fn ($number) => is_string($number) ? ($renamed[$number] ?? $number) : $number, $result['documents']);

            if ($documents !== $result['documents']) {
                $result['documents'] = $documents;
                DB::table('import_job')->where('id', $job->id)->update(['result' => json_encode($result)]);
            }
        }
    }
}
