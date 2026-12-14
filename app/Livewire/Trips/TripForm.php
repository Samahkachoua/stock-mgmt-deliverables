<?php

namespace App\Livewire\Trips;

use App\Livewire\Concerns\ConfirmsActions;
use App\Livewire\Concerns\WarnsBeforeLeaving;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\Trip;
use App\Models\User;
use App\Services\Stock\Exceptions\StockException;
use App\Services\Trips\TripInput;
use App\Services\Trips\TripService;
use App\Support\CompanyTime;
use App\Support\Notify;
use App\Support\Trips\TripNotes;
use App\Support\Trips\Trips;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * New / Edit trip: Customer → Trip for (Delivery notes or Transfers) →
 * Delivery date → Warehouse, then the Delivery notes (or the Transfers leaving
 * the warehouse) of that day to tick, with their frozen / ambient / … item
 * counts, then driver, cost, payment status and note. Another customer, trip
 * type, date or warehouse lists other notes, so ticked ones are cleared
 * (after asking). What a trip carries can't change once it is saved.
 * TripService checks everything again on save.
 */
#[Layout('components.layouts.app')]
class TripForm extends Component
{
    use ConfirmsActions, WarnsBeforeLeaving;

    #[Locked]
    public string $reference = '';

    #[Locked]
    public string $tripId = '';

    /** Submission token (new trips): the same form saved twice makes one trip. */
    #[Locked]
    public string $requestId = '';

    #[Locked]
    public string $customerId = '';

    /** Trip::DELIVERY or Trip::TRANSFER: what the trip carries. */
    #[Locked]
    public string $type = Trip::DELIVERY;

    #[Locked]
    public string $date = '';

    #[Locked]
    public string $warehouseId = '';

    /** A header change waiting for "Clear the ticked notes": [field, value]. */
    public ?array $pending = null;

    /** Bumped to redraw a select the user changed but that didn't change. */
    public int $headerVersion = 0;

    /** @var list<string> ticked Delivery notes or Transfers (stock_transaction.id) */
    public array $noteIds = [];

    public string $driverId = '';

    public string $cost = '';

    public string $paymentStatus = Trip::NOT_PAID;

    public string $note = '';

    public function mount(?string $reference = null): void
    {
        $user = $this->user();

        if ($reference !== null) {
            $trip = Trips::find($reference) ?? abort(404);
            $this->authorize('update', $trip['model']);
            $this->fill([
                'reference' => $trip['reference'],
                'tripId' => $trip['id'],
                'customerId' => $trip['customer_id'],
                'type' => $trip['type'],
                'date' => $trip['date']->toDateString(),
                'warehouseId' => $trip['warehouse_id'],
                'noteIds' => array_column($trip['notes'], 'id'),
                'driverId' => $trip['driver_id'],
                'cost' => (string) (float) $trip['cost'],
                'paymentStatus' => $trip['payment_status'],
                'note' => (string) $trip['note'],
            ]);
        } else {
            $this->authorize('create', Trip::class);
            $this->requestId = (string) Str::uuid();
            $this->date = CompanyTime::today()->toDateString();
            $this->warehouseId = (string) $user->defaultWarehouseId();

            if ($user->isCustomerUser()) {
                $this->customerId = (string) $user->customer_id;
            }
        }

        $this->rememberSavedState();
    }

    // Header: customer, trip type, date, warehouse. Another one lists other notes.

    public function chooseCustomer(string $id): void
    {
        if ($this->reference !== '' || $this->user()->isCustomerUser() || ! array_key_exists($id, $this->customerOptions())) {
            $this->headerVersion++;

            return;
        }

        $this->changeHeader('customerId', $id);
    }

    /** Delivery notes or Transfers; fixed once the trip is saved. */
    public function chooseType(string $type): void
    {
        if ($this->reference !== '' || ! in_array($type, Trip::TYPES, true)) {
            $this->headerVersion++;

            return;
        }

        $this->changeHeader('type', $type);
    }

    public function chooseDate(string $date): void
    {
        $date = self::day($date);

        if ($date === '') {
            $this->headerVersion++;

            return;
        }

        $this->changeHeader('date', $date);
    }

    public function chooseWarehouse(string $id): void
    {
        if (! array_key_exists($id, $this->warehouseOptions())) {
            $this->headerVersion++;

            return;
        }

        $this->changeHeader('warehouseId', $id);
    }

    public function confirmHeaderChange(): void
    {
        if ($this->pending !== null) {
            [$field, $value] = $this->pending;
            $this->applyHeader($field, $value);
        }
    }

    public function keepHeader(): void
    {
        $this->pending = null;
        $this->headerVersion++;
    }

    private function changeHeader(string $field, string $value): void
    {
        if ($this->{$field} === $value) {
            $this->headerVersion++;

            return;
        }

        if ($this->noteIds !== []) {
            $this->pending = [$field, $value];
            $this->headerVersion++;

            return;
        }

        $this->applyHeader($field, $value);
    }

    private function applyHeader(string $field, string $value): void
    {
        $this->{$field} = $value;
        $this->pending = null;
        $this->noteIds = [];
        $this->headerVersion++;
        $this->resetErrorBag();
    }

    public function updated(string $property): void
    {
        $this->resetErrorBag($property === 'noteIds' || str_starts_with($property, 'noteIds.') ? 'notes' : $property);

        if ($property === 'noteIds' || str_starts_with($property, 'noteIds.')) {
            // Only notes the form lists can be ticked.
            $listed = array_column($this->candidates(), 'id');
            $this->noteIds = array_values(array_intersect(array_map('strval', $this->noteIds), $listed));
        }
    }

    /** "Tick all" / "Untick all" above the notes. */
    public function toggleAll(): void
    {
        $listed = array_column($this->candidates(), 'id');
        $this->noteIds = count($this->noteIds) === count($listed) ? [] : $listed;
        $this->resetErrorBag('notes');
    }

    // Save

    public function save(): void
    {
        $trip = $this->tripId === '' ? null : (Trip::query()->find($this->tripId) ?? abort(404));
        $trip === null ? $this->authorize('create', Trip::class) : $this->authorize('update', $trip);

        $check = $this->check();

        if (! $check['valid']) {
            foreach ($check['errors'] as $field => $message) {
                $this->addError($field, $message);
            }

            Notify::error(trans_choice('trips.feedback.fix_fields', count($check['errors']), ['count' => count($check['errors'])]), on: $this);

            return;
        }

        try {
            $saved = app(TripService::class)->save(new TripInput(
                customerId: $this->customerId,
                type: $this->type,
                warehouseId: $this->warehouseId,
                date: CarbonImmutable::parse($this->date),
                noteIds: $this->noteIds,
                driverId: $this->driverId,
                cost: $this->cost,
                note: $this->note,
                paymentStatus: $this->paymentStatus,
                requestId: $trip === null ? $this->requestId : null,
            ), $this->user(), $trip);
        } catch (StockException $e) {
            $this->addError(in_array($e->field, ['customer', 'type', 'warehouse', 'date', 'notes', 'driver', 'cost', 'note', 'payment_status'], true) ? $e->field : 'notes', $e->getMessage());
            Notify::error($e->getMessage(), on: $this);

            return;
        }

        $this->allowLeaving();
        $url = Trips::route('show', $saved->doc_no);
        Notify::success(__($trip === null ? 'trips.feedback.saved' : 'trips.feedback.updated', ['reference' => $saved->doc_no]), $url);
        $this->redirect($url, navigate: true);
    }

    /**
     * What Save needs, with a message per field still wrong.
     *
     * @return array{valid: bool, errors: array<string, string>}
     */
    private function check(): array
    {
        $errors = [];

        if ($this->customerId === '') {
            $errors['customer'] = __('trips.errors.customer_required');
        }

        if (! array_key_exists($this->warehouseId, $this->warehouseOptions())) {
            $errors['warehouse'] = __('trips.errors.warehouse_not_allowed');
        }

        if (self::day($this->date) === '') {
            $errors['date'] = __('trips.errors.date_required');
        }

        if ($this->noteIds === []) {
            $errors['notes'] = __($this->type === Trip::TRANSFER ? 'trips.errors.transfers_required' : 'trips.errors.notes_required');
        }

        if (! array_key_exists($this->driverId, $this->driverOptions())) {
            $errors['driver'] = __('trips.errors.driver_required');
        }

        if (trim($this->cost) === '') {
            $errors['cost'] = __('trips.errors.cost_required');
        } elseif (TripService::cost($this->cost) === null) {
            $errors['cost'] = __('trips.errors.cost_invalid');
        }

        if (mb_strlen(trim($this->note)) > TripService::NOTE_MAX) {
            $errors['note'] = __('trips.errors.note_too_long', ['max' => TripService::NOTE_MAX]);
        }

        return ['valid' => $errors === [], 'errors' => $errors];
    }

    public function render(): View
    {
        $candidates = $this->candidates();
        $ticked = array_values(array_intersect(array_column($candidates, 'id'), $this->noteIds));
        $storage = TripNotes::storage($ticked);
        $check = $this->check();
        $title = $this->reference === '' ? __('trips.new') : __('trips.edit_title', ['reference' => $this->reference]);

        return view('livewire.trips.form', [
            'title' => $title,
            'customers' => $this->customerOptions(),
            'warehouses' => $this->warehouseOptions(),
            'showWarehouse' => count($this->warehouseOptions()) > 1 || ! array_key_exists($this->warehouseId, $this->warehouseOptions()),
            'drivers' => $this->driverOptions(),
            'canAddDriver' => Gate::allows('create', Driver::class),
            'customerUser' => $this->user()->isCustomerUser(),
            'candidates' => $candidates,
            'summary' => $ticked === []
                ? __('trips.form.nothing_ticked')
                : implode(' · ', array_filter([trans_choice($this->type === Trip::TRANSFER ? 'trips.form.transfers_count' : 'trips.form.notes_count', count($ticked), ['count' => count($ticked)]), TripNotes::label($storage)])),
            'storage' => $storage,
            'allTicked' => $candidates !== [] && count($ticked) === count($candidates),
            'valid' => $check['valid'],
            'firstProblem' => $check['errors'] === [] ? null : array_values($check['errors'])[0],
            'payments' => Trips::paymentOptions(),
            'types' => Trips::typeOptions(),
            'transfer' => $this->type === Trip::TRANSFER,
        ])->title($title);
    }

    /**
     * The notes the trip may take now (TripNotes::candidates).
     *
     * @return list<array{id: string, reference: string, type: string, location: string|null, status: string, storage: array<string, int>}>
     */
    private function candidates(): array
    {
        if ($this->customerId === '' || ! array_key_exists($this->warehouseId, $this->warehouseOptions()) || self::day($this->date) === '') {
            return [];
        }

        return TripNotes::candidates($this->customerId, $this->warehouseId, $this->date, $this->tripId === '' ? null : $this->tripId, $this->type);
    }

    /**
     * Active customers, id => name (a customer user: only theirs, CustomerScope).
     *
     * @return array<string, string>
     */
    private function customerOptions(): array
    {
        $customers = Customer::where('active', true)->orderBy('name')->pluck('name', 'id')->all();

        // Editing: the trip's customer even if it was turned off since.
        if ($this->customerId !== '' && ! array_key_exists($this->customerId, $customers)) {
            $customers[$this->customerId] = (string) Customer::whereKey($this->customerId)->value('name');
        }

        return $customers;
    }

    /**
     * The user's active warehouses, id => name.
     *
     * @return array<string, string>
     */
    private function warehouseOptions(): array
    {
        return $this->user()->assignedWarehouses()->pluck('name', 'id')->all();
    }

    /**
     * Drivers (Settings › Drivers), id => "Karim Haddad · TR-77".
     *
     * @return array<string, string>
     */
    private function driverOptions(): array
    {
        return Driver::query()->orderBy('name')->orderBy('id')->get()->mapWithKeys(fn (Driver $driver) => [(string) $driver->id => $driver->label()])->all();
    }

    /** A Y-m-d date, or '' when it isn't one. */
    private static function day(string $value): string
    {
        $value = trim($value);

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return '';
        }

        try {
            return CarbonImmutable::createFromFormat('!Y-m-d', $value)?->format('Y-m-d') === $value ? $value : '';
        } catch (\Throwable) {
            return '';
        }
    }

    // Leaving

    protected function confirmed(string $action, string $id, string $reason): void
    {
        if ($action === 'leave') {
            $this->leaveTo($id);
        }
    }

    protected function formState(): array
    {
        $notes = array_map('strval', $this->noteIds);
        sort($notes);

        return [
            'customer' => $this->customerId,
            'type' => $this->type,
            'date' => $this->date,
            'warehouse' => $this->warehouseId,
            'notes' => $notes,
            'driver' => $this->driverId,
            'cost' => trim($this->cost),
            'payment' => $this->paymentStatus,
            'note' => trim($this->note),
        ];
    }

    protected function leaveQuestion(): array
    {
        return [
            'title' => $this->reference === '' ? __('trips.leave.title_new') : __('trips.leave.title', ['reference' => $this->reference]),
            'body' => __('confirm.discard.item.body'),
            'button' => __('confirm.discard.item.button'),
        ];
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
