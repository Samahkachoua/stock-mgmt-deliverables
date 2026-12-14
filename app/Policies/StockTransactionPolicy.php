<?php

namespace App\Policies;

use App\Models\StockTransaction;
use App\Models\User;
use App\Services\Stock\DraftService;
use App\Support\Transactions\TransactionTypes;
use Illuminate\Auth\Access\Response;

class StockTransactionPolicy
{
    /**
     * Change a Delivery note through its Order (Edit): still Confirmed (not
     * dispatched), confirmed from an Order, and DraftService::mayEditConfirmed()
     * (stock.out.edit in its warehouse, staff only). The service checks again.
     */
    public function editConfirmed(User $user, StockTransaction $transaction): bool
    {
        return $transaction->status === 'CONFIRMED'
            && $transaction->draft_id !== null
            && DraftService::mayEditConfirmed($user, $transaction);
    }

    /**
     * Approve or reject a document waiting for approval: the type's approve
     * permission, in one of the user's warehouses, and never one's own document
     * (the database refuses that too: approval.chk_approver_not_requester).
     */
    public function decide(User $user, StockTransaction $transaction): Response
    {
        $permission = TransactionTypes::get($transaction->transaction_type)->approvePermission();

        if ($permission === null || ! $user->hasPermission($permission)) {
            return Response::deny(__('stock.errors.cannot_approve'));
        }

        if ($transaction->status !== 'PENDING_APPROVAL') {
            return Response::deny(__('stock.errors.not_pending'));
        }

        if ($transaction->created_by === $user->id) {
            return Response::deny(__('stock.errors.own_document'));
        }

        if (! $user->canAccessWarehouse($transaction->warehouse_id)) {
            return Response::deny(__('stock.errors.warehouse_not_allowed'));
        }

        return Response::allow();
    }
}
