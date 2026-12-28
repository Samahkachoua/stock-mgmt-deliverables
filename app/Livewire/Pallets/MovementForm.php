<?php

namespace App\Livewire\Pallets;

use App\Livewire\Concerns\ConfirmsActions;
use App\Livewire\Concerns\WarnsBeforeLeaving;
use App\Livewire\Pallets\Concerns\PicksScope;
use App\Models\Customer;
use App\Models\PalletMovement;
use App\Models\PalletMovementType;
use App\Models\User;
use App\Services\Pallets\PalletLedgerService;
use App\Services\Pallets\PalletMovementInput;
use App\Services\Stock\Exceptions\StockException;
use App\Support\CompanyTime;
use App\Support\Format;
use App\Support\Notify;
use App\Support\Pallets\PalletDocuments;
use App\Support\Pallets\PalletLedger;
use App\Support\Pallets\PalletMovements;
use App\Support\Pallets\PalletMovementTypes;
use App\Support\Pallets\TransferMatch;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * New / Edit movement of the daily tracker: Customer → Warehouse → Storage
 * status → Date → In or Out → Type, then the operation it belongs to (picked
 * from a list), then the quantities, beside that day's balance as it will be.
 * "Save and add another" keeps the header for the day's next movement.
 * PalletLedgerService checks everything again on save.
 *
 * @phpstan-import-type DocumentRow from PalletDocuments
 */
#[Layout('components.layouts.app')]
class MovementForm extends Component
{
    use ConfirmsActions, PicksScope, WarnsBeforeLeaving;

    /** Whole-number fields. */
    private const NUMBERS = ['pallets', 'looseBoxes', 'pieces', 'palletsWrapped', 'handledPallets', 'overtime'];

    /** PalletLedgerService's field names that differ from the form's. */
    private const FIELDS = [
        'customer' => 'customerId',
        'warehouse' => 'warehouseId',
        'storage_status' => 'storageStatus',
        'document' => 'transactionIds',
        'loose_boxes' => 'looseBoxes',
        'pallets_wrapped' => 'palletsWrapped',
        'handled_pallets' => 'handledPallets',
    ];

    #[Locked]
    public string $movementId = '';

    /** Submission token (new movements): the same form saved twice saves one. */
    #[Locked]
    public string $requestId = '';

    /** PalletMovementType::IN or OUT: which types are offered. */
    public string $direction = PalletMovementType::IN;

    public string $type = '';

    public string $documentSearch = '';

    /** @var list<string> the operations ticked: one, or several counted together */
    public array $transactionIds = [];

    public string $pallets = '';

    public string $looseBoxes = '';

    public string $pieces = '';

    public string $cbm = '';

    public string $palletsWrapped = '';

    public string $handledPallets = '';

    public string $overtime = '';

    public string $remarks = '';

    public function mount(?string $movement = null): void
    {
        if ($movement !== null) {
            $row = PalletMovement::query()->active()->findOrFail($movement);
            $this->authorize('update', $row);
            $count = fn (int $value) => $value === 0 ? '' : (string) $value;

            $this->fill([
                'movementId' => (string) $row->id,
                'customerId' => (string) $row->customer_id,
                'warehouseId' => (string) $row->warehouse_id,
                'storageStatus' => $row->storage_status,
                'date' => $row->movement_date->toDateString(),
                'direction' => $row->type()->direction,
                'type' => $row->movement_type,
                'transactionIds' => $row->transactionIds(),
                'pallets' => $count($row->pallets),
                'looseBoxes' => $count($row->loose_boxes),
                'pieces' => $count($row->pieces),
                'cbm' => $row->cbm === null ? '' : (string) (float) $row->cbm,
                'palletsWrapped' => $count($row->pallets_wrapped),
                'handledPallets' => $count($row->handled_pallets),
                'overtime' => $count($row->overtime),
                'remarks' => (string) $row->remarks,
            ]);
        } else {
            $this->authorize('create', PalletMovement::class);
            $this->requestId = (string) Str::uuid();
            $this->warehouseId = (string) $this->user()->defaultWarehouseId();
            $this->date = CompanyTime::today()->toDateString();
            $this->type = $this->firstType();
        }

        $this->rememberSavedState();
    }

    public function updated(string $property): void
    {
        $this->resetErrorBag($property);

        // Pallets or boxes: filling either one answers "Enter pallets or boxes".
        if (in_array($property, ['pallets', 'looseBoxes'], true) && $this->hasGoods()) {
            $this->resetErrorBag(['pallets', 'looseBoxes']);
        }

        if ($property === 'direction') {
            $this->direction = $this->direction === PalletMovementType::OUT ? PalletMovementType::OUT : PalletMovementType::IN;
            $this->type = $this->firstType();
        }

        // Another customer, warehouse, status or type offers other operations.
        if (in_array($property, ['customerId', 'warehouseId', 'storageStatus', 'direction', 'type'], true)) {
            $this->documentSearch = '';
            $this->resetErrorBag(['transactionIds', 'storageStatus', 'date', 'pallets']);
        }

        // Only operations that can still be linked stay ticked.
        if (in_array($property, ['customerId', 'warehouseId', 'storageStatus', 'direction', 'type', 'transactionIds'], true) || str_starts_with($property, 'transactionIds.')) {
            $this->transactionIds = array_map('strval', array_keys($this->picked()));
        }
    }

    public function save(): void
    {
        $saved = $this->store();

        if ($saved === null) {
            return;
        }

        $this->allowLeaving();
        $url = PalletMovements::route('show', (string) $saved->id);
        Notify::success($this->savedMessage($saved), $url);
        $this->redirect($url, navigate: true);
    }

    /** Saves, then empties the operation and quantities for the next movement of the same day. */
    public function saveAndAdd(): void
    {
        if ($this->movementId !== '') {
            return;
        }

        $saved = $this->store();

        if ($saved === null) {
            return;
        }

        Notify::success($this->savedMessage($saved), PalletMovements::route('show', (string) $saved->id), on: $this);
        $this->reset(['documentSearch', 'transactionIds', 'pallets', 'looseBoxes', 'pieces', 'cbm', 'palletsWrapped', 'handledPallets', 'overtime', 'remarks']);
        $this->requestId = (string) Str::uuid();
        $this->resetErrorBag();
        $this->rememberSavedState();
        $this->dispatch('movement-added');
    }

    private function store(): ?PalletMovement
    {
        $movement = $this->movement();
        $movement === null ? $this->authorize('create', PalletMovement::class) : $this->authorize('update', $movement);
        $check = $this->check();
        $errors = $check['errors'] + $check['missing'];

        if ($errors !== []) {
            foreach ($errors as $field => $message) {
                $this->addError($field, $message);
            }

            Notify::error(trans_choice('tracker.feedback.fix_fields', count($errors), ['count' => count($errors)]), on: $this);

            return null;
        }

        $input = new PalletMovementInput(
            customerId: $this->customerId,
            warehouseId: $this->warehouseId,
            storageStatus: $this->storageStatus,
            date: CarbonImmutable::parse($this->date),
            type: $this->type,
            transactionId: null,
            pallets: $this->pallets,
            looseBoxes: $this->looseBoxes,
            pieces: $this->pieces,
            cbm: $this->cbm,
            palletsWrapped: $this->palletsWrapped,
            handledPallets: $this->handledPallets,
            overtime: $this->overtime,
            remarks: $this->remarks,
            requestId: $movement === null ? $this->requestId : null,
            transactionIds: $this->transactionIds,
        );

        try {
            $service = app(PalletLedgerService::class);

            return $movement === null
                ? $service->record($input, $this->user())
                : $service->update($movement, $input, $this->user());
        } catch (StockException $e) {
            $this->addError(self::FIELDS[$e->field] ?? $e->field ?? 'pallets', $e->getMessage());
            Notify::error($e->getMessage(), on: $this);

            return null;
        }
    }

    private function savedMessage(PalletMovement $saved): string
    {
        return __($this->movementId === '' ? 'tracker.feedback.saved' : 'tracker.feedback.updated', [
            'type' => PalletMovements::typeLabel($saved->movement_type),
            'pallets' => PalletMovements::signed($saved->effect()),
        ]);
    }

    /**
     * What Save still needs: `missing` are fields not filled in yet (said in
     * the footer only), `errors` are wrong values (shown at once under the field).
     *
     * @return array{missing: array<string, string>, errors: array<string, string>, available: int|null, openingMissing: bool}
     */
    private function check(): array
    {
        $missing = $this->missingScope();
        $errors = array_filter(['date' => $this->dateProblem()]);
        $available = null;
        $scope = $this->scope();
        $openingMissing = $scope !== null && PalletLedger::opening($scope) === null;
        $date = $this->day();
        $type = $this->currentType();

        if ($openingMissing) {
            $missing['storageStatus'] = __('tracker.errors.opening_missing_plain');
        }

        if ($date === null) {
            $missing['date'] = __('tracker.errors.date_required');
        }

        if ($type === null) {
            $missing['type'] = __('tracker.errors.type_required');
        }

        foreach (self::NUMBERS as $field) {
            if (PalletLedgerService::parseQuantity($this->{$field}) === null) {
                $errors[$field] = __('tracker.errors.whole_number', ['max' => Format::qty(PalletLedgerService::MAX_QTY)]);
            }
        }

        if (! PalletLedgerService::validCbm($this->cbm)) {
            $errors['cbm'] = __('tracker.errors.cbm_invalid');
        }

        if ($scope !== null && ! $openingMissing && $date !== null && ! isset($errors['date']) && $type !== null && ! $type->isIn()) {
            $available = PalletLedger::availableOn($scope, $date, $this->movement());

            if (! isset($errors['pallets']) && $this->number('pallets') > $available) {
                $errors['pallets'] = __('tracker.errors.not_enough', [
                    'available' => Format::qty($available),
                    'warehouse' => $this->scopeNames()['warehouse'],
                    'date' => Format::date($date),
                ]);
            }
        }

        $picked = $this->picked();

        if ($picked === [] || count($picked) !== count($this->transactionIds)) {
            $missing['transactionIds'] = __('tracker.errors.document_required');
        } elseif (count(array_unique(array_map(fn (array $row) => (string) $row['other_warehouse_id'], $picked))) > 1) {
            $errors['transactionIds'] = __($type?->isIn() ? 'tracker.errors.transfers_one_origin' : 'tracker.errors.transfers_one_destination');
        }

        if (! isset($errors['pallets']) && ! isset($errors['looseBoxes']) && ! $this->hasGoods()) {
            $missing['pallets'] = __('tracker.errors.pallets_or_boxes');
        }

        return compact('missing', 'errors', 'available', 'openingMissing');
    }

    public function render(): View
    {
        $check = $this->check();
        $picked = $this->picked();
        $documents = $this->documents($picked);
        $type = $this->currentType();
        $date = $this->day();
        $scope = $this->scope();
        $title = $this->movementId === '' ? __('tracker.new') : __('tracker.edit_title');

        return view('livewire.pallets.form', [
            'title' => $title,
            'customers' => $this->customerOptions(),
            'warehouses' => $this->warehouseOptions(),
            'storages' => PalletMovements::storageOptions(),
            'types' => array_map(fn (PalletMovementType $option) => PalletMovements::typeLabel($option->code), PalletMovementTypes::linking($this->direction)),
            'today' => CompanyTime::today()->toDateString(),
            'documents' => $documents,
            'linked' => $this->linked(),
            'documentWarnings' => $this->documentWarnings($picked, $date),
            'pickedCount' => count($picked),
            'live' => $check['errors'],
            'openingNames' => $check['openingMissing'] ? $this->scopeNames() : null,
            'available' => $check['available'],
            'valid' => $check['errors'] === [] && $check['missing'] === [],
            'firstProblem' => array_values($check['errors'] + $check['missing'])[0] ?? null,
            'balance' => $scope !== null && $date !== null && ! $check['openingMissing'] ? PalletLedger::day($scope, $date, $this->movement()) : null,
            'effect' => $type === null ? 0 : ($type->isIn() ? 1 : -1) * $this->number('pallets'),
            'hasGoods' => $this->hasGoods(),
            'warehouseNames' => $this->warehouseNames($documents),
        ])->title($title);
    }

    /**
     * Amber notices about the ticked operations: another date than the
     * movement's, or transfers whose other side is missing or differs.
     *
     * @param  array<string, DocumentRow>  $picked
     * @return list<string>
     */
    private function documentWarnings(array $picked, ?CarbonImmutable $date): array
    {
        $type = $this->currentType();

        if ($picked === [] || $type === null) {
            return [];
        }

        $warnings = [];
        $otherDays = $date === null ? [] : array_filter($picked, fn (array $row) => $row['date'] !== $date->toDateString());

        if (count($otherDays) === 1) {
            $row = reset($otherDays);
            $warnings[] = __('tracker.form.other_date', ['reference' => $row['reference'], 'date' => Format::date(CarbonImmutable::parse($row['date']))]);
        } elseif ($otherDays !== []) {
            $warnings[] = __('tracker.form.other_dates', ['references' => implode(', ', array_column($otherDays, 'reference'))]);
        }

        // Pallets are compared once they are typed.
        if ($type->linksTransfer() && $this->hasGoods()) {
            $notice = TransferMatch::notice(array_keys($picked), $this->storageStatus, $type->isIn(), $this->number('pallets'), $this->exceptId());
            $warnings = [...$warnings, ...($notice === null ? [] : [$notice])];
        }

        return $warnings;
    }

    /**
     * The operations to pick from, the ticked ones always among them, first.
     *
     * @param  array<string, DocumentRow>  $picked
     * @return list<DocumentRow>
     */
    private function documents(array $picked): array
    {
        $type = $this->currentType();

        if ($type === null || $this->scope() === null) {
            return [];
        }

        $rows = PalletDocuments::candidates($type, $this->customerId, $this->warehouseId, $this->storageStatus, $this->documentSearch, $this->exceptId(), $this->day());
        $listed = array_column($rows, 'id');

        return [...array_values(array_filter($picked, fn (array $row) => ! in_array($row['id'], $listed, true))), ...$rows];
    }

    /**
     * The operations of the day (or search) another movement already counts.
     *
     * @return list<array{id: string, reference: string, date: string, movement_id: string, movement_date: string}>
     */
    private function linked(): array
    {
        $type = $this->currentType();

        if ($type === null || $this->scope() === null) {
            return [];
        }

        return PalletDocuments::linked($type, $this->customerId, $this->warehouseId, $this->storageStatus, $this->documentSearch, $this->exceptId(), $this->day());
    }

    /**
     * The ticked operations that can still be linked with the header as it is
     * now (right type, customer, warehouse side and status; not taken), by id.
     *
     * @return array<string, DocumentRow>
     */
    private function picked(): array
    {
        $type = $this->currentType();

        if ($type === null || $this->scope() === null) {
            return [];
        }

        $picked = [];

        foreach (array_unique(array_map('strval', $this->transactionIds)) as $id) {
            $row = PalletDocuments::find($type, $this->customerId, $this->warehouseId, $id);

            if ($row !== null && PalletDocuments::takenBy($row['id'], $type, $this->warehouseId, $this->storageStatus, $this->exceptId()) === null) {
                $picked[$row['id']] = $row;
            }
        }

        return $picked;
    }

    private function currentType(): ?PalletMovementType
    {
        return PalletMovementTypes::linking($this->direction)[$this->type] ?? null;
    }

    private function firstType(): string
    {
        return (string) array_key_first(PalletMovementTypes::linking($this->direction));
    }

    private function number(string $field): int
    {
        return PalletLedgerService::parseQuantity($this->{$field}) ?? 0;
    }

    private function hasGoods(): bool
    {
        return $this->number('pallets') > 0 || $this->number('looseBoxes') > 0;
    }

    private function exceptId(): ?string
    {
        return $this->movementId === '' ? null : $this->movementId;
    }

    /** The movement being edited. */
    private function movement(): ?PalletMovement
    {
        return $this->movementId === '' ? null : PalletMovement::query()->active()->findOrFail($this->movementId);
    }

    /**
     * Active customers, id => name; when editing also the chosen one, even if
     * it was turned off since.
     *
     * @return array<string, string>
     */
    protected function customerOptions(): array
    {
        return once(fn () => Customer::query()
            ->where('active', true)
            ->when($this->movementId !== '', fn ($query) => $query->orWhereIn('id', PalletMovement::query()->whereKey($this->movementId)->select('customer_id')))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all());
    }

    /**
     * The listed transfers' other warehouses (also ones the user doesn't work in).
     *
     * @param  list<DocumentRow>  $documents
     * @return array<string, string>
     */
    private function warehouseNames(array $documents): array
    {
        $ids = array_filter(array_column($documents, 'other_warehouse_id'));

        return $ids === [] ? [] : DB::table('warehouse')->whereIn('id', $ids)->pluck('name', 'id')->all();
    }

    protected function confirmed(string $action, string $id, string $reason): void
    {
        if ($action === 'leave') {
            $this->leaveTo($id);
        }
    }

    protected function formState(): array
    {
        $operations = array_map('strval', $this->transactionIds);
        sort($operations);

        return ['operations' => $operations] + array_map(trim(...), $this->only([
            'customerId', 'warehouseId', 'storageStatus', 'date', 'type', 'pallets', 'looseBoxes',
            'pieces', 'cbm', 'palletsWrapped', 'handledPallets', 'overtime', 'remarks',
        ]));
    }

    protected function leaveQuestion(): array
    {
        return [
            'title' => __($this->movementId === '' ? 'tracker.leave.title_new' : 'tracker.leave.title'),
            'body' => __('confirm.discard.item.body'),
            'button' => __('confirm.discard.item.button'),
        ];
    }
}
