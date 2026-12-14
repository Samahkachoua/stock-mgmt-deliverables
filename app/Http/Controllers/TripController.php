<?php

namespace App\Http\Controllers;

use App\Support\Trips\Trips;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class TripController extends Controller
{
    /**
     * A trip on A4, in the print layout (CLAUDE.md "Printing"): no navigation
     * or buttons, always light, prints itself on load.
     */
    public function print(string $reference): View
    {
        $trip = Trips::find($reference) ?? abort(404);
        Gate::authorize('view', $trip['model']);

        return view('trips.print', ['trip' => $trip]);
    }
}
