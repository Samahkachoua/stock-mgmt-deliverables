<?php

namespace App\Livewire\Transactions;

use App\Models\StockTransaction;
use App\Models\User;
use App\Services\Stock\Exceptions\StockException;
use App\Services\Stock\PostingService;
use App\Support\Notify;
use App\Support\Transactions\TransactionTypes;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * "Dispatch" on a Confirmed Delivery note (stock.out.create, in its
 * warehouse): one button, only a status change (PostingService::
 * dispatchDelivery()). No dialog and no confirmation question: nothing
 * changes in stock.
 */
class DispatchDelivery extends Component
{
    #[Locked]
    public string $transactionId = '';

    public function dispatchNote(): void
    {
        $transaction = $this->transaction();
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        try {
            app(PostingService::class)->dispatchDelivery($transaction, $user);
        } catch (StockException $e) {
            Notify::error($e->getMessage(), on: $this);

            return;
        }

        $url = TransactionTypes::get($transaction->transaction_type)->route('show', $transaction->doc_no);
        Notify::success(__('feedback.delivery_dispatched', ['reference' => $transaction->doc_no]), $url);
        $this->redirect($url, navigate: true);
    }

    public function render(): View
    {
        $this->transaction();

        return view('livewire.transactions.dispatch-delivery');
    }

    /**
     * The delivery note, if this user may dispatch it (the type's permission,
     * its warehouse; the warehouse scope on StockTransaction applies).
     */
    private function transaction(): StockTransaction
    {
        $transaction = StockTransaction::query()->findOrFail($this->transactionId);
        Gate::authorize(TransactionTypes::get($transaction->transaction_type)->createPermission());

        return $transaction;
    }
}
