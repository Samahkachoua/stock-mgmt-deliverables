<?php

namespace App\Livewire\Pallets;

use App\Livewire\Concerns\ConfirmsActions;
use App\Models\PalletMovement;
use App\Models\User;
use App\Services\Pallets\PalletLedgerService;
use App\Services\Stock\Exceptions\StockException;
use App\Support\Format;
use App\Support\Notify;
use App\Support\Pallets\PalletMovements;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * A daily tracker movement's page: summary, a notice when its transfer isn't
 * matched, Edit, Delete (asks for a reason) and the activity.
 */
#[Layout('components.layouts.app')]
class MovementPage extends Component
{
    use ConfirmsActions;

    #[Locked]
    public string $movementId = '';

    public function mount(string $movement): void
    {
        $this->movementId = $movement;
        $this->authorize('view', $this->movement()['model']);
    }

    public function askDelete(): void
    {
        $movement = $this->movement();
        $this->authorize('delete', $movement['model']);

        $this->askToConfirm(
            'delete',
            $this->movementId,
            __('tracker.delete.title', ['movement' => $movement['title']]),
            __('tracker.delete.body', [
                'pallets' => PalletMovements::signed(-$movement['model']->effect()),
                'date' => Format::date($movement['model']->movement_date),
            ]),
            __('tracker.actions.delete'),
            __('tracker.delete.reason'),
        );
    }

    protected function confirmed(string $action, string $id, string $reason): void
    {
        $model = $this->movement()['model'];
        $this->authorize('delete', $model);
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        try {
            app(PalletLedgerService::class)->delete($model, $reason, $user);
        } catch (StockException $e) {
            Notify::error($e->getMessage(), on: $this);

            return;
        }

        Notify::success(__('tracker.feedback.deleted', ['type' => PalletMovements::typeLabel($model->movement_type)]));
        $this->redirect(PalletMovements::route(), navigate: true);
    }

    public function render(): View
    {
        $movement = $this->movement();

        return view('livewire.pallets.show', [
            'movement' => $movement,
            'canEdit' => Gate::allows('update', $movement['model']),
            'canDelete' => Gate::allows('delete', $movement['model']),
            'canCreate' => Gate::allows('create', PalletMovement::class),
            'closed' => app(PalletLedgerService::class)->isClosed((string) $movement['model']->warehouse_id, $movement['model']->movement_date),
        ])->title($movement['title']);
    }

    /**
     * @return array{model: PalletMovement, title: string, reference: string|null, summary: list<array<string, mixed>>, notice: string|null, activity: list<array<string, mixed>>}
     */
    private function movement(): array
    {
        return PalletMovements::find($this->movementId) ?? abort(404);
    }
}
