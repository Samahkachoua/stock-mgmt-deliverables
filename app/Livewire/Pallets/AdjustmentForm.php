<?php

namespace App\Livewire\Pallets;

use App\Livewire\Concerns\ConfirmsActions;
use App\Livewire\Concerns\WarnsBeforeLeaving;
use App\Livewire\Pallets\Concerns\PicksScope;
use App\Models\PalletMovement;
use App\Services\Pallets\PalletLedgerService;
use App\Services\Stock\Exceptions\StockException;
use App\Support\CompanyTime;
use App\Support\Format;
use App\Support\Notify;
use App\Support\Pallets\PalletLedger;
use App\Support\Pallets\PalletMovements;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Daily tracker › Pallet adjustment: the user types the pallets they counted
 * at the end of a day; the form shows what the tracker has and the
 * difference, which is saved as pallets in or out with a reason. It changes
 * the balance at once, so saving asks first.
 */
#[Layout('components.layouts.app')]
class AdjustmentForm extends Component
{
    use ConfirmsActions, PicksScope, WarnsBeforeLeaving;

    /** PalletLedgerService's field names that differ from the form's. */
    private const FIELDS = ['customer' => 'customerId', 'warehouse' => 'warehouseId', 'storage_status' => 'storageStatus', 'pallets' => 'counted'];

    /** Submission token: the same form saved twice saves one adjustment. */
    #[Locked]
    public string $requestId = '';

    public string $counted = '';

    public string $reason = '';

    public string $remarks = '';

    public function mount(): void
    {
        $this->authorize('adjust', PalletMovement::class);
        $this->requestId = (string) Str::uuid();
        $this->warehouseId = (string) $this->user()->defaultWarehouseId();
        $this->date = CompanyTime::today()->toDateString();
        $this->rememberSavedState();
    }

    public function updated(string $property): void
    {
        $this->resetErrorBag();
    }

    public function save(): void
    {
        $this->authorize('adjust', PalletMovement::class);
        $check = $this->check();
        $errors = $check['errors'] + $check['missing'];

        if ($errors !== []) {
            foreach ($errors as $field => $message) {
                $this->addError($field, $message);
            }

            Notify::error(trans_choice('tracker.feedback.fix_fields', count($errors), ['count' => count($errors)]), on: $this);

            return;
        }

        $this->askToConfirm(
            'save',
            '',
            __('tracker.adjustment.confirm_title', ['pallets' => PalletMovements::signed((int) $check['difference'])]),
            __('tracker.adjustment.confirm_body', $this->scopeNames() + [
                'date' => Format::date(CarbonImmutable::parse($this->date)),
                'system' => Format::qty($check['system']),
                'counted' => Format::qty(PalletLedgerService::parseQuantity($this->counted)),
            ]),
            __('tracker.adjustment.save'),
        );
    }

    protected function confirmed(string $action, string $id, string $reason): void
    {
        if ($action === 'leave') {
            $this->leaveTo($id);

            return;
        }

        $this->authorize('adjust', PalletMovement::class);
        $scope = $this->scope();
        $check = $this->check();

        // Something changed since the question was asked: say what, ask again.
        if ($scope === null || $check['errors'] + $check['missing'] !== []) {
            $this->save();

            return;
        }

        try {
            $adjustment = app(PalletLedgerService::class)->adjust($scope, CarbonImmutable::parse($this->date), $this->counted, $this->reason, $this->remarks, $this->user(), $this->requestId);
        } catch (StockException $e) {
            $this->addError(self::FIELDS[$e->field] ?? $e->field ?? 'counted', $e->getMessage());
            Notify::error($e->getMessage(), on: $this);

            return;
        }

        $this->allowLeaving();
        $url = PalletMovements::route('show', (string) $adjustment->id);
        Notify::success(__('tracker.feedback.adjusted', ['pallets' => PalletMovements::signed($adjustment->effect())]), $url);
        $this->redirect($url, navigate: true);
    }

    /**
     * What Save still needs (`missing`: not filled in, `errors`: wrong, shown
     * at once), the balance that day and the count's difference with it.
     *
     * @return array{missing: array<string, string>, errors: array<string, string>, openingMissing: bool, system: int|null, difference: int|null}
     */
    private function check(): array
    {
        $missing = $this->missingScope();
        $errors = array_filter(['date' => $this->dateProblem()]);
        $scope = $this->scope();
        $date = $this->day();
        $openingMissing = $scope !== null && PalletLedger::opening($scope) === null;
        $count = PalletLedgerService::parseQuantity($this->counted);
        $system = null;
        $difference = null;

        if ($openingMissing) {
            $missing['storageStatus'] = __('tracker.errors.opening_missing_plain');
        }

        if ($date === null) {
            $missing['date'] = __('tracker.errors.date_required');
        }

        if ($scope !== null && $date !== null && ! $openingMissing && $errors === []) {
            $system = PalletLedger::balanceOn($scope, $date);
        }

        // 0 is a count, empty isn't.
        if (trim($this->counted) === '') {
            $missing['counted'] = __('tracker.errors.count_required');
        } elseif ($count === null) {
            $errors['counted'] = __('tracker.errors.whole_number', ['max' => Format::qty(PalletLedgerService::MAX_QTY)]);
        } elseif ($scope !== null && $date !== null && $system !== null) {
            $difference = $count - $system;

            if ($difference === 0) {
                $errors['counted'] = __('tracker.errors.no_difference', ['count' => Format::qty($count)]);
            } elseif (-$difference > PalletLedger::availableOn($scope, $date)) {
                $errors['counted'] = __('tracker.errors.count_too_low');
            }
        }

        if (! in_array($this->reason, PalletLedgerService::REASONS, true)) {
            $missing['reason'] = __('tracker.errors.reason_required');
        }

        return compact('missing', 'errors', 'openingMissing', 'system', 'difference');
    }

    public function render(): View
    {
        $check = $this->check();

        return view('livewire.pallets.adjustment', [
            'customers' => $this->customerOptions(),
            'warehouses' => $this->warehouseOptions(),
            'storages' => PalletMovements::storageOptions(),
            'names' => $check['openingMissing'] ? $this->scopeNames() : null,
            'reasons' => collect(PalletLedgerService::REASONS)->mapWithKeys(fn (string $code) => [$code => __('tracker.reasons.'.$code)])->all(),
            'today' => CompanyTime::today()->toDateString(),
            'live' => $check['errors'],
            'system' => $check['system'],
            'difference' => $check['difference'],
            'valid' => $check['errors'] === [] && $check['missing'] === [],
            'firstProblem' => array_values($check['errors'] + $check['missing'])[0] ?? null,
        ])->title(__('tracker.adjustment.title'));
    }

    protected function formState(): array
    {
        return array_map(trim(...), $this->only(['customerId', 'warehouseId', 'storageStatus', 'date', 'counted', 'reason', 'remarks']));
    }

    protected function leaveQuestion(): array
    {
        return [
            'title' => __('tracker.leave.title_adjustment'),
            'body' => __('confirm.discard.item.body'),
            'button' => __('confirm.discard.item.button'),
        ];
    }
}
