<?php

namespace App\Reports;

/**
 * Draft receipt details: every line of every Draft receipt, with the Receipt
 * confirming it created.
 */
final class DraftReceiptLinesReport extends DraftLinesReport
{
    public function key(): string
    {
        return 'draft-receipt-lines';
    }

    public function icon(): string
    {
        return 'assignment_returned';
    }

    public function group(): string
    {
        return 'operations';
    }

    protected function type(): string
    {
        return 'IN';
    }

    /** Draft receipts have no customer branch. */
    protected function hasBranch(): bool
    {
        return false;
    }

    protected function createdLabel(): string
    {
        return 'reports.columns.receipt';
    }
}
