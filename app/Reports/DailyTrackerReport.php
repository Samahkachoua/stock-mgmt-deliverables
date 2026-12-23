<?php

namespace App\Reports;

use App\Models\User;
use App\Support\Format;
use App\Support\Pallets\PalletFigures;
use App\Support\Pallets\PalletLedger;
use App\Support\Pallets\PalletMovements;
use App\Support\Pallets\PalletScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;

/**
 * Daily sheet: one month of the daily tracker laid out like the Excel sheet it
 * replaces, a row per day (days without movements too) with the balance, what
 * came in and went out, and the movements behind it. For whoever keeps the
 * tracker and checks a customer's month before billing. One customer,
 * warehouse and storage status at a time: a balance belongs to all three.
 */
final class DailyTrackerReport extends Report
{
    /** Totals of a month and their columns. */
    private const FLOWS = ['pallets_in', 'pallets_out', 'adjusted', 'boxes_in', 'boxes_out', 'pieces_in', 'pieces_out', 'cbm_in', 'cbm_out', 'wrapped', 'handled', 'overtime'];

    public function key(): string
    {
        return 'daily-tracker';
    }

    public function icon(): string
    {
        return 'calendar_today';
    }

    public function group(): string
    {
        return 'tracker';
    }

    /** A whole month on one page. */
    public function perPage(): int
    {
        return 31;
    }

    public function filters(): array
    {
        return [
            Filter::customer(),
            Filter::warehouse(allowAll: false),
            Filter::select('storage', 'tracker.fields.storage_status', ['' => 'tracker.form.choose_storage'] + self::storageOptions()),
            Filter::month(),
        ];
    }

    /**
     * @return array<string, string> storage status => translation key
     */
    public static function storageOptions(): array
    {
        return collect(array_keys(PalletMovements::storageOptions()))->mapWithKeys(fn (string $code) => [$code => 'items.storage.codes.'.$code])->all();
    }

    public function columns(): array
    {
        // Priority 2: not on a tablet, nor on a phone card (a card per day: only the main figures).
        $number = fn (string $label, int $priority = 1) => ['label' => $label, 'align' => 'end', 'priority' => $priority] + ($priority > 1 ? ['card' => 'hide'] : []);

        return [
            'day' => ['label' => 'tracker.fields.date', 'card' => 'title'],
            'opening' => $number('tracker.balance.opening', 2),
            'pallets_in' => $number('tracker.balance.in'),
            'pallets_out' => $number('tracker.balance.out'),
            'adjusted' => $number('tracker.balance.adjusted', 2),
            'closing' => $number('reports.daily_tracker.balance'),
            'boxes_in' => $number('reports.daily_tracker.boxes_in'),
            'boxes_out' => $number('reports.daily_tracker.boxes_out'),
            'pieces_in' => $number('reports.daily_tracker.pieces_in', 2),
            'pieces_out' => $number('reports.daily_tracker.pieces_out', 2),
            'cbm_in' => $number('reports.daily_tracker.cbm_in', 2),
            'cbm_out' => $number('reports.daily_tracker.cbm_out', 2),
            'wrapped' => $number('reports.daily_tracker.wrapped'),
            'handled' => $number('reports.daily_tracker.handled', 2),
            'overtime' => $number('tracker.fields.overtime', 2),
            'movements' => ['label' => 'tracker.movements'],
        ];
    }

    public function missing(array $filters): ?string
    {
        $scope = $this->scope($filters);

        return match (true) {
            $scope === null => __('reports.daily_tracker.choose'),
            PalletLedger::opening($scope) === null => __('reports.daily_tracker.no_opening'),
            default => null,
        };
    }

    protected function query(array $filters, User $user): Builder
    {
        return PalletFigures::days($this->scope($filters) ?? new PalletScope('0', '0', ''), CarbonImmutable::parse($filters['month'].'-01'));
    }

    public function row(object $row, array $filters): array
    {
        $movements = collect(json_decode((string) $row->movements, true) ?: [])->map(fn (array $movement) => [
            'text' => (string) ($movement['reference'] ?? PalletMovements::typeLabel($movement['type'])),
            'url' => PalletMovements::route('show', (string) $movement['id']),
        ])->all();

        return [
            'day' => ['text' => Format::date(CarbonImmutable::parse($row->day)), 'strong' => true, 'nowrap' => true],
            'opening' => $this->numberCell($row->opening),
            'closing' => $this->numberCell($row->closing) + ['strong' => true],
            ...$this->flowCells($row),
            'movements' => ['text' => implode("\n", array_column($movements, 'text')), 'links' => $movements],
        ];
    }

    /**
     * What the Excel sheet has at its foot: every column added up, and the
     * closing balance.
     */
    public function footer(array $filters, User $user): array
    {
        $month = $this->figures($filters);

        return $month === null ? [] : [[
            'label' => __('reports.daily_tracker.total'),
            'cells' => ['opening' => $this->numberCell($month->opening), 'closing' => $this->numberCell($month->closing)] + $this->flowCells($month, zeros: true),
        ]];
    }

    public function summary(array $filters, User $user): array
    {
        $month = $this->figures($filters);

        return $month === null ? [] : array_map(
            fn (string $figure, string $label) => ['label' => __($label), 'value' => Format::qty($month->{$figure})],
            ['opening', 'closing', 'peak', 'average'],
            ['tracker.balance.opening', 'tracker.balance.closing', 'reports.tracker_monthly.peak', 'reports.tracker_monthly.average'],
        );
    }

    /**
     * The month's figures; null while the filters aren't complete or for a
     * month before the scope's Opening.
     *
     * @param  array<string, string>  $filters
     */
    private function figures(array $filters): ?object
    {
        $scope = $this->scope($filters);
        $opening = $scope === null ? null : PalletLedger::opening($scope);

        return $opening === null ? null : PalletFigures::months($opening->newQuery()->whereKey($opening->id), $filters['month'])->first();
    }

    /**
     * @param  array<string, string>  $filters
     */
    private function scope(array $filters): ?PalletScope
    {
        return $filters['customer'] === '' || $filters['storage'] === '' || $filters['warehouse'] === ''
            ? null
            : new PalletScope($filters['warehouse'], $filters['customer'], $filters['storage']);
    }

    /**
     * A day's zeros are left as "—" on screen, so the days with movements
     * stand out; Excel gets 0.
     *
     * @return array<string, array{text: string, value: float}>
     */
    private function flowCells(object $row, bool $zeros = false): array
    {
        return collect(self::FLOWS)->mapWithKeys(function (string $flow) use ($row, $zeros) {
            $value = (float) $row->{$flow};
            $text = $flow === 'adjusted' && $value !== 0.0 ? PalletMovements::signed((int) $value) : Format::qty($value);

            return [$flow => ['text' => $value === 0.0 && ! $zeros ? '' : $text, 'value' => $value]];
        })->all();
    }
}
