<?php

namespace App\Livewire\Pallets;

use App\Models\PalletMovement;
use App\Support\Pallets\PalletMovementTypes;
use Illuminate\Contracts\View\View;

/**
 * Daily tracker › Opening pallets: the movements list limited to openings,
 * one per customer, warehouse and storage status, with "Set opening".
 */
class OpeningList extends MovementList
{
    public function mount(): void
    {
        $this->authorize('open', PalletMovement::class);
        parent::mount();
    }

    protected function exportTitle(): string
    {
        return __('tracker.opening.list_title');
    }

    protected function authorizeExport(): void
    {
        $this->authorize('open', PalletMovement::class);
    }

    protected function listStateKey(): string
    {
        return 'daily-tracker.opening';
    }

    protected function filters(): array
    {
        return ['type' => PalletMovementTypes::opening()->code] + parent::filters();
    }

    public function render(): View
    {
        return view('livewire.pallets.openings', $this->listData())->title($this->exportTitle());
    }
}
