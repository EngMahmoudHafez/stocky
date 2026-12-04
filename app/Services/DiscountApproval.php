<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Role;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Phase 4 – W2-A: discount limits per role + manager approval.
 *
 * Each role may carry a max line discount % and a max invoice discount %
 * (NULL = no limit). A user with several roles gets the most generous one;
 * NULL on any of them means no limit. A user holding `discount_approve`
 * approves their own discounts (no PIN; still recorded as the approver).
 *
 * Above the limit the sale is refused (422, error key `discount_approval`)
 * unless it carries a token a manager issued with their PIN for at least the
 * percentages on the sale. The token is single-use, expires after
 * TOKEN_TTL_MINUTES and is bound to the cashier who asked for it.
 *
 * Flow in a sale endpoint:
 *   $approval = $approvals->check($user, $percents, $token, $warehouseId, 'pos');   // before the transaction
 *   ... inside the transaction, once the sale exists:
 *   $approvals->consume($approval, $sale, $percents, 'pos');
 */
final class DiscountApproval
{
    public const TOKEN_TTL_MINUTES = 10;

    public const MAX_PIN_FAILURES = 5;

    public const LOCK_MINUTES = 15;

    private const TOLERANCE = 0.01;

    private static ?bool $ready = null;

    public function __construct(private SaleGuard $guard, private CashRegisterAccess $access) {}

    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasColumn('roles', 'max_line_discount_pct') && Schema::hasTable('discount_approvals');
    }

    /** @return array{line: ?float, invoice: ?float} the user's own limits, before any approval right */
    public function roleLimits(User $user): array
    {
        if (! self::ready()) {
            return ['line' => null, 'invoice' => null];
        }
        $roles = $user->roles()->get(['roles.id', 'max_line_discount_pct', 'max_invoice_discount_pct']);
        if ($roles->isEmpty() && $user->role_id) {
            $roles = Role::whereKey($user->role_id)->get(['id', 'max_line_discount_pct', 'max_invoice_discount_pct']);
        }
        if ($roles->isEmpty()) {
            return ['line' => null, 'invoice' => null];
        }
        $pick = function (string $column) use ($roles): ?float {
            if ($roles->contains(fn ($r) => $r->{$column} === null)) {
                return null;
            }

            return (float) $roles->max(fn ($r) => (float) $r->{$column});
        };

        return ['line' => $pick('max_line_discount_pct'), 'invoice' => $pick('max_invoice_discount_pct')];
    }

    public function canApprove(User $user): bool
    {
        return $this->guard->can($user, 'discount_approve');
    }

    /** What the POS / sale form needs: own limits (null when unlimited) and whether the user approves. */
    public function context(User $user, ?int $warehouseId): array
    {
        $canApprove = $this->canApprove($user);
        $limits = $canApprove ? ['line' => null, 'invoice' => null] : $this->roleLimits($user);

        return [
            'limits' => $limits,
            'can_approve' => $canApprove,
            'approvers' => ($limits['line'] === null && $limits['invoice'] === null) ? [] : $this->approvers($warehouseId),
        ];
    }

    /** Active users holding discount_approve, with a PIN set, working in the branch. */
    public function approvers(?int $warehouseId): array
    {
        if (! self::ready()) {
            return [];
        }
        $permission = DB::table('permissions')->where('name', 'discount_approve')->value('id');
        if (! $permission) {
            return [];
        }
        $roleIds = DB::table('permission_role')->where('permission_id', $permission)->pluck('role_id');

        return User::query()
            ->where('statut', 1)->whereNull('deleted_at')->whereNotNull('approval_pin')
            ->where(fn ($q) => $q->whereIn('role_id', $roleIds)
                ->orWhereIn('id', DB::table('role_user')->whereIn('role_id', $roleIds)->select('user_id')))
            ->orderBy('username')->get()
            ->filter(fn (User $u) => $warehouseId === null || $this->access->warehouseIds($u)->contains($warehouseId))
            ->map(fn (User $u) => ['id' => (int) $u->id, 'name' => trim($u->firstname.' '.$u->lastname) ?: $u->username])
            ->values()->all();
    }

    /**
     * Before the transaction. Null when within the limits; otherwise the
     * approval to consume (a token row, or a self-approval for managers).
     * Refusals are recorded in «سجل العمليات» here, outside any transaction.
     *
     * @param  array{line: float, invoice: float}  $percents
     */
    public function check(User $user, array $percents, ?string $token, ?int $warehouseId, string $context): ?array
    {
        if (! self::ready()) {
            return null;
        }
        $limits = $this->roleLimits($user);
        $over = ($limits['line'] !== null && $percents['line'] > $limits['line'] + self::TOLERANCE)
            || ($limits['invoice'] !== null && $percents['invoice'] > $limits['invoice'] + self::TOLERANCE);
        if (! $over) {
            return null;
        }
        if ($this->canApprove($user)) {
            return ['id' => null, 'approver_id' => (int) $user->id];
        }

        $reason = 'no_token';
        if ($token !== null && $token !== '') {
            $row = DB::table('discount_approvals')->where('token_hash', hash('sha256', $token))->first();
            $reason = match (true) {
                $row === null => 'unknown_token',
                (int) $row->requested_by !== (int) $user->id => 'other_cashier',
                $row->used_at !== null => 'used',
                now()->gte($row->expires_at) => 'expired',
                $percents['line'] > (float) $row->max_line_pct + self::TOLERANCE,
                $percents['invoice'] > (float) $row->max_invoice_pct + self::TOLERANCE => 'above_approved',
                default => null,
            };
            if ($reason === null) {
                return ['id' => (int) $row->id, 'approver_id' => (int) $row->approver_id];
            }
        }

        AuditLog::record('discount.over_limit_refused', null, [
            'user_id' => $user->id, 'warehouse_id' => $warehouseId,
            'meta' => ['context' => $context, 'percents' => $percents, 'limits' => $limits, 'reason' => $reason],
        ]);
        $message = in_array($reason, ['no_token', 'above_approved'], true)
            ? __('sales_features.discount_needs_approval', ['line' => $this->fmt($percents['line']), 'invoice' => $this->fmt($percents['invoice'])])
            : __('sales_features.discount_approval_invalid');

        throw new ValidationException(
            validator(['discount_approval' => null], ['discount_approval' => 'required'], ['required' => $message]),
            response()->json([
                'message' => $message,
                'errors' => ['discount_approval' => [$message]],
                'approval_required' => ['line_pct' => $percents['line'], 'invoice_pct' => $percents['invoice'], 'limits' => $limits, 'reason' => $reason],
            ], 422),
        );
    }

    /** Inside the transaction, once the sale exists: burns the token and records the approver. */
    public function consume(?array $approval, Sale $sale, array $percents, string $context): void
    {
        if ($approval === null) {
            return;
        }
        if ($approval['id'] !== null) {
            $updated = DB::table('discount_approvals')->where('id', $approval['id'])
                ->whereNull('used_at')->where('expires_at', '>', now())
                ->update(['used_at' => now(), 'sale_id' => $sale->id, 'updated_at' => now()]);
            if ($updated !== 1) {
                throw ValidationException::withMessages(['discount_approval' => __('sales_features.discount_approval_invalid')]);
            }
        }
        DB::table('sales')->where('id', $sale->id)->update(['discount_approved_by' => $approval['approver_id']]);
        $approver = User::find($approval['approver_id']);
        AuditLog::record('discount.approved', $sale, ['meta' => [
            'context' => $context, 'percents' => $percents, 'approver_id' => $approval['approver_id'],
            'approver' => $approver?->username, 'self' => $approval['id'] === null,
        ]]);
    }

    /**
     * A manager types their PIN on the cashier's screen: returns a token for
     * at most these percentages. Wrong PINs are counted on the manager's row;
     * MAX_PIN_FAILURES in a row lock the PIN for LOCK_MINUTES.
     */
    public function issue(User $requester, int $approverId, string $pin, array $percents, ?int $warehouseId): array
    {
        $approver = User::whereKey($approverId)->where('statut', 1)->first();
        if (! $approver || empty($approver->approval_pin) || ! $this->canApprove($approver)
            || ($warehouseId !== null && ! $this->access->warehouseIds($approver)->contains($warehouseId))) {
            throw ValidationException::withMessages(['approver_id' => __('sales_features.discount_approver_invalid')]);
        }
        if ($approver->approval_pin_locked_until && now()->lt($approver->approval_pin_locked_until)) {
            throw ValidationException::withMessages(['pin' => __('sales_features.discount_pin_locked', [
                'minutes' => max(1, (int) ceil(now()->diffInSeconds($approver->approval_pin_locked_until, true) / 60)),
            ])]);
        }

        if (! Hash::check($pin, (string) $approver->approval_pin)) {
            DB::table('users')->where('id', $approver->id)->increment('approval_pin_failures');
            $failures = (int) DB::table('users')->where('id', $approver->id)->value('approval_pin_failures');
            $locked = $failures >= self::MAX_PIN_FAILURES;
            if ($locked) {
                DB::table('users')->where('id', $approver->id)->update([
                    'approval_pin_failures' => 0, 'approval_pin_locked_until' => now()->addMinutes(self::LOCK_MINUTES),
                ]);
            }
            AuditLog::record('discount.pin_failed', ['user', (int) $approver->id], [
                'user_id' => $requester->id, 'warehouse_id' => $warehouseId,
                'meta' => ['approver' => $approver->username, 'failures' => $failures, 'locked' => $locked],
            ]);
            throw ValidationException::withMessages(['pin' => $locked
                ? __('sales_features.discount_pin_locked', ['minutes' => self::LOCK_MINUTES])
                : __('sales_features.discount_pin_wrong', ['left' => self::MAX_PIN_FAILURES - $failures])]);
        }

        DB::table('users')->where('id', $approver->id)->update(['approval_pin_failures' => 0, 'approval_pin_locked_until' => null]);
        $token = Str::random(48);
        $expires = now()->addMinutes(self::TOKEN_TTL_MINUTES);
        DB::table('discount_approvals')->insert([
            'token_hash' => hash('sha256', $token),
            'approver_id' => $approver->id,
            'requested_by' => $requester->id,
            'warehouse_id' => $warehouseId,
            'max_line_pct' => round(max(0.0, (float) ($percents['line'] ?? 0)), 2),
            'max_invoice_pct' => round(max(0.0, (float) ($percents['invoice'] ?? 0)), 2),
            'expires_at' => $expires,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [
            'token' => $token,
            'approver_name' => trim($approver->firstname.' '.$approver->lastname) ?: $approver->username,
            'expires_at' => $expires->toIso8601String(),
        ];
    }

    /** Sets (4–6 digits) or clears a user's approval PIN, stored hashed. */
    public function setPin(User $actor, User $target, ?string $pin): void
    {
        DB::table('users')->where('id', $target->id)->update([
            'approval_pin' => $pin === null || $pin === '' ? null : Hash::make($pin),
            'approval_pin_failures' => 0,
            'approval_pin_locked_until' => null,
        ]);
        AuditLog::record($pin ? 'user.approval_pin_set' : 'user.approval_pin_cleared', ['user', (int) $target->id], [
            'user_id' => $actor->id, 'after' => ['username' => $target->username],
        ]);
    }

    /** For tests: forget the cached schema check. */
    public static function reset(): void
    {
        self::$ready = null;
    }

    private function fmt(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }
}
