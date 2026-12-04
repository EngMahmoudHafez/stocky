<?php

namespace App\Http\Controllers;

use App\Models\Product;
use Illuminate\Http\Request;

/**
 * Product helpers for the admin forms (Phase 4 – W1-C).
 */
class ProductToolsController extends Controller
{
    /**
     * PHP's max_input_vars: the product edit form sends variants as bracket
     * fields and refuses to save when they would exceed it (PHP would drop the
     * extra fields silently and the update would delete those variants).
     */
    public function limits(Request $request)
    {
        $this->authorizeForUser($request->user('api'), 'update', Product::class);

        return response()->json(['max_input_vars' => (int) ini_get('max_input_vars')]);
    }
}
