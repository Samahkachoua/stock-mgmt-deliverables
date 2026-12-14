<?php

namespace App\Livewire\Trips;

use App\Models\Trip;
use App\Models\User;
use App\Services\Stock\Exceptions\StockException;
use App\Services\Trips\TripService;
use App\Support\Notify;
use App\Support\Trips\Trips;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * A trip's details page: summary, its Delivery notes with their frozen /
 * ambient / … item counts, Edit, Mark as paid / not paid (no question: it
 * can be changed back), Print and the activity.
 */
#[Layout('components.layouts.app')]
class TripPage extends Component
{
    #[Locked]
    public string $reference = '';

    public function mount(string $reference): void
    {
        $trip = Trips::find($reference) ?? abort(404);
        $this->authorize('view', $trip['model']);
        $this->reference = $trip['reference'];
    }

    public function markPaid(): void
    {
        $this->setPayment(Trip::PAID);
    }

    public function markNotPaid(): void
    {
        $this->setPayment(Trip::NOT_PAID);
    }

    private function setPayment(string $status): void
    {
        $trip = $this->trip();
        $this->authorize('update', $trip['model']);
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        try {
            app(TripService::class)->setPayment($trip['model'], $status, $user);
        } catch (StockException $e) {
            Notify::error($e->getMessage(), on: $this);

            return;
        }

        Notify::success(__($status === Trip::PAID ? 'trips.feedback.paid' : 'trips.feedback.not_paid', ['reference' => $this->reference]), on: $this);
    }

    public function render(): View
    {
        $trip = $this->trip();

        return view('livewire.trips.show', [
            'trip' => $trip,
            'summary' => Trips::summary($trip),
            'canEdit' => Gate::allows('update', $trip['model']),
            'canCreate' => Gate::allows('create', Trip::class),
        ])->title($trip['reference']);
    }

    /**
     * @return array<string, mixed>
     */
    private function trip(): array
    {
        return Trips::find($this->reference) ?? abort(404);
    }
}
