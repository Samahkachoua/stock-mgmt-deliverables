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
use App\Support\Pallets\PalletScope;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Daily tracker › Set opening: the pallets a customer has in a warehouse and
 * storage status on the tracker's first day (0 for a new customer). Set once,
 * so saving asks first; later corrections are adjustments.
 */
#[Layout('components.layouts.app')]
class OpeningForm extends Component
{
    use ConfirmsActions, PicksScope, WarnsBeforeLeaving;

    /** PalletLedgerService's field names that differ from the form's. */
    private const FIELDS = ['customer' => 'customerId', 'warehouse' => 'warehouseId', 'storage_status' => 'storageStatus'];

    #[Locked]
    public string $requestId = '';

    public string $pallets = '';

    public function mount(): void
    {
        $this->authorize('open', PalletMovement::class);
        $this->requestId = (string) Str::uuid();
        $this->warehouseId = (string) $this->user()->defaultWarehouseId();
        $this->date = CompanyTime::today()->startOfMonth()->toDateString();
        $this->rememberSavedState();
    }

    public function updated(string $property): void
    {
        $this->resetErrorBag();
    }

    public function save(): void
    {
        $this->authorize('open', PalletMovement::class);
        $errors = $this->problems();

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
            __('tracker.opening.confirm_title', ['pallets' => Format::qty((int) PalletLedgerService::parseQuantity($this->pallets))]),
            __('tracker.opening.confirm_body', $this->scopeNames() + ['date' => Format::date(CarbonImmutable::parse($this->date))]),

            __('tracker.opening.save'),
        );
    }

    protected function confirmed(string $action, string $id, string $reason): void
    {
        if ($action === 'leave') {
            $this->leaveTo($id);

            return;
        }

        $this->authorize('open', PalletMovement::class);

        if ($this->problems() !== []) {
            $this->save();

            return;
        }

        try {
            $opening = app(PalletLedgerService::class)->setOpening(
                new PalletScope($this->warehouseId, $this->customerId, $this->storageStatus),
                CarbonImmutable::parse($this->date),
                $this->pallets,
                $this->user(),
                $this->requestId,
            );
        } catch (StockException $e) {
            $this->addError(self::FIELDS[$e->field] ?? $e->field ?? 'pallets', $e->getMessage());
            Notify::error($e->getMessage(), on: $this);

            return;
        }

        $this->allowLeaving();
        $url = PalletMovements::route('show', (string) $opening->id);
        Notify::success(__('tracker.feedback.opening_saved', ['pallets' => Format::qty($opening->pallets)]), $url);
        $this->redirect($url, navigate: true);
    }

    /**
     * What is still missing or wrong, per field.
     *
     * @return array<string, string>
     */
    private function problems(): array
    {
        $errors = $this->missingScope();

        if ($this->existing() !== null) {
            $errors['storageStatus'] = __('tracker.errors.opening_exists', $this->scopeNames());
        }

        $date = $this->day() === null ? __('tracker.errors.date_required') : $this->dateProblem();

        if ($date !== null) {
            $errors['date'] = $date;
        }

        // 0 is an answer here (a new customer), empty is not.
        if (trim($this->pallets) === '') {
            $errors['pallets'] = __('tracker.errors.opening_pallets_required');
        } elseif (PalletLedgerService::parseQuantity($this->pallets) === null) {
            $errors['pallets'] = __('tracker.errors.whole_number', ['max' => Format::qty(PalletLedgerService::MAX_QTY)]);
        }

        return $errors;
    }

    /** The Opening already set for what is chosen, if any. */
    private function existing(): ?PalletMovement
    {
        $scope = $this->scope();

        return $scope === null ? null : PalletLedger::opening($scope);
    }

    public function render(): View
    {
        $problems = $this->problems();

        return view('livewire.pallets.opening', [
            'customers' => $this->customerOptions(),
            'warehouses' => $this->warehouseOptions(),
            'storages' => PalletMovements::storageOptions(),
            'existing' => $this->existing(),
            // Said at once; what is only missing waits for Save.
            'dateProblem' => $this->dateProblem(),
            'today' => CompanyTime::today()->toDateString(),
            'valid' => $problems === [],
            'firstProblem' => array_values($problems)[0] ?? null,
        ])->title(__('tracker.opening.title'));
    }

    protected function formState(): array
    {
        return array_map(trim(...), $this->only(['customerId', 'warehouseId', 'storageStatus', 'date', 'pallets']));
    }

    protected function leaveQuestion(): array
    {
        return [
            'title' => __('tracker.leave.title_opening'),
            'body' => __('confirm.discard.item.body'),
            'button' => __('confirm.discard.item.button'),
        ];
    }
}
