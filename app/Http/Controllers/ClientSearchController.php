<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\Quotation;
use App\Models\Sale;
use App\Services\ClientLookup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * GET search_clients?search=&limit= — customer picker of the sale and
 * quotation forms. Whoever may write a sale or a quotation already received
 * the whole customer list from sales/create, so the same people (plus anyone
 * allowed to view customers) may search it.
 */
class ClientSearchController extends Controller
{
    public function search(Request $request)
    {
        $gate = Gate::forUser($request->user('api'));
        $allowed = $gate->any(['create', 'update'], Sale::class)
            || $gate->any(['create', 'update'], Quotation::class)
            || $gate->allows('view', Client::class);
        abort_unless($allowed, 403);

        $request->validate([
            'search' => 'nullable|string|max:100',
            'limit' => 'nullable|integer|min:1',
        ]);

        return response()->json([
            'clients' => ClientLookup::search((string) $request->query('search', ''), (int) $request->query('limit', ClientLookup::SEARCH_LIMIT)),
        ]);
    }
}
