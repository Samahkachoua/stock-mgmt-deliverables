<?php

namespace App\Http\Controllers;

use App\Support\Transactions\Documents;
use App\Support\Transactions\TransactionTypes;
use App\Support\Transactions\TypeUi;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TransactionController extends Controller
{
    /**
     * The read-only details page shared by every transaction type
     * (CLAUDE.md "Screen patterns" 3).
     */
    public function show(Request $request, string $reference): View|RedirectResponse
    {
        $ui = TransactionTypes::get((string) $request->route('type'));
        $document = Documents::find($ui, $reference);

        if ($document === null) {
            return $this->renamed($ui, $reference, 'show');
        }

        return view('transactions.show', [
            'ui' => $ui,
            'document' => $document,
        ]);
    }

    /**
     * The same document on A4, in the print layout (CLAUDE.md "Printing"):
     * no navigation or buttons, always light, prints itself on load.
     */
    public function print(Request $request, string $reference): View|RedirectResponse
    {
        // The type is a route default (routes/web.php), not part of the URL.
        $ui = TransactionTypes::get((string) $request->route('type'));
        $document = Documents::find($ui, $reference);

        if ($document === null) {
            return $this->renamed($ui, $reference, 'print');
        }

        return view('transactions.print', [
            'ui' => $ui,
            'document' => $document,
        ]);
    }

    /**
     * A link with a number from before `operations:renumber` (an email, a
     * bookmark) goes on to the document's current number; anything else is 404.
     */
    private function renamed(TypeUi $ui, string $reference, string $page): RedirectResponse
    {
        $current = Documents::renamed($ui, $reference);

        abort_if($current === null, 404);

        return new RedirectResponse($ui->route($page, $current), 301);
    }
}
