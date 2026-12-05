<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\DiscountApproval;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Phase 4 – W2-A: manager approval for discounts above the role limit.
 *
 *   GET  discount-approvals/context  → my limits, whether I approve, the approvers of the branch
 *   POST discount-approvals          → manager id + PIN → single-use token for those percentages
 *   POST approval-pin                → set / clear an approval PIN (own: with password; others: users edit)
 */
class DiscountApprovalController extends Controller
{
    public function context(Request $request, DiscountApproval $approvals)
    {
        $user = $request->user('api');
        $warehouseId = $request->filled('warehouse_id') ? (int) $request->warehouse_id : null;

        return response()->json($approvals->context($user, $warehouseId) + [
            'has_pin' => DiscountApproval::ready() && ! empty($user->approval_pin),
        ]);
    }

    public function store(Request $request, DiscountApproval $approvals)
    {
        $data = $request->validate([
            'approver_id' => 'required|integer',
            'pin' => 'required|string|max:12',
            'line_pct' => 'nullable|numeric|min:0|max:100',
            'invoice_pct' => 'nullable|numeric|min:0|max:100',
            'warehouse_id' => 'nullable|integer',
        ]);

        return response()->json(['success' => true] + $approvals->issue(
            $request->user('api'),
            (int) $data['approver_id'],
            (string) $data['pin'],
            ['line' => (float) ($data['line_pct'] ?? 0), 'invoice' => (float) ($data['invoice_pct'] ?? 0)],
            isset($data['warehouse_id']) ? (int) $data['warehouse_id'] : null,
        ));
    }

    public function setPin(Request $request, DiscountApproval $approvals)
    {
        $actor = $request->user('api');
        $data = $request->validate([
            'user_id' => 'nullable|integer',
            'pin' => ['nullable', 'regex:/^\d{4,6}$/'],
            'password' => 'nullable|string',
        ], ['pin.regex' => __('sales_features.discount_pin_format')]);

        $target = isset($data['user_id']) ? User::findOrFail((int) $data['user_id']) : $actor;
        if ((int) $target->id === (int) $actor->id) {
            if (! Hash::check((string) ($data['password'] ?? ''), (string) $actor->password)) {
                throw ValidationException::withMessages(['password' => __('sales_features.discount_pin_password')]);
            }
        } else {
            $this->authorizeForUser($actor, 'update', User::class);
        }

        $approvals->setPin($actor, $target, $data['pin'] ?? null);

        return response()->json(['success' => true, 'has_pin' => ! empty($data['pin'])]);
    }
}
