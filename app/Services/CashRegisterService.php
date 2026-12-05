<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Account;
use App\Models\CashRegister;
use App\Models\CashRegisterHandover;
use App\Models\CashRegisterMovement;
use App\Models\PaymentMethod;
use App\Models\PaymentSale;
use App\Models\PaymentSaleReturns;
use App\Models\TransferMoney;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CashRegisterService
{
    public function __construct(private CashRegisterAccess $access) {}

    public function open(User $user, array $opening): CashRegister
    {
        abort_unless($this->access->warehouseIds($user)->contains((int) $opening['warehouse_id']), 403);

        return DB::transaction(function () use ($user, $opening): CashRegister {
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $account = Account::whereNull('deleted_at')->lockForUpdate()->findOrFail($opening['account_id']);
            $this->require($account->account_type === 'cashier' && $account->cashier_id === $user->id, 'drawer');
            $this->require(! CashRegister::where('status', 'open')->where(fn ($query) => $query->where('user_id', $user->id)->orWhere('account_id', $account->id))->exists(), 'already_open');
            $this->require(round($account->balance, 2) === round((float) $opening['opening_balance'], 2), 'opening_mismatch');

            $register = CashRegister::create(['user_id' => $user->id, 'warehouse_id' => $opening['warehouse_id'],
                'account_id' => $account->id, 'opening_balance' => $account->balance,
                'opened_at' => now(), 'status' => 'open', 'notes' => $opening['notes'] ?? null]);
            // Optional physical count at opening: opening_balance stays the drawer
            // account balance (what the books say was handed over), and the gap
            // to the counted cash is posted as an ordinary drawer movement, so the
            // account balance keeps matching expected cash and the gap is on record.
            if (isset($opening['counted_opening'])) {
                $gap = round((float) $opening['counted_opening'] - $account->balance, 2);
                if ($gap !== 0.0) {
                    $this->postMovement($user, $register, $account, ['type' => $gap > 0 ? 'in' : 'out', 'amount' => abs($gap),
                        'kind' => CashRegisterMovement::KIND_OPENING_COUNT, 'reason' => 'opening_count', 'note' => null, 'request_uuid' => null]);
                }
            }

            return $register;
        }, 3);
    }

    /**
     * Paid-in / paid-out on an open shift. Same lock order and balance rule as
     * a handover: shift row, then the drawer account; the drawer account
     * balance, the shift's cash_in / cash_out and the log row move together.
     */
    public function move(User $actor, array $movement): CashRegisterMovement
    {
        return DB::transaction(function () use ($actor, $movement): CashRegisterMovement {
            $register = CashRegister::lockForUpdate()->findOrFail($movement['register_id']);
            $this->access->authorize($actor, $register);
            $existing = CashRegisterMovement::where('request_uuid', $movement['request_uuid'])->first();
            if ($existing !== null) {
                $this->require($existing->cash_register_id === $register->id && $existing->user_id === $actor->id
                    && $existing->type === $movement['type'] && $existing->amount === round((float) $movement['amount'], 2), 'movement_duplicate');

                return $existing;
            }
            $this->require($register->status === 'open' && $register->account_id !== null, 'closed');
            $account = Account::whereNull('deleted_at')->lockForUpdate()->find($register->account_id);
            $this->require($account !== null && $account->account_type === 'cashier' && $account->cashier_id === $register->user_id, 'drawer');
            $amount = round((float) $movement['amount'], 2);
            if ($movement['type'] === 'out') {
                $this->require($amount <= $this->summary($register)['expected_cash'] && $amount <= $account->balance, 'insufficient');
            }
            $this->require($amount > 0, 'insufficient');

            return $this->postMovement($actor, $register, $account, ['kind' => CashRegisterMovement::KIND_MANUAL] + $movement);
        }, 3);
    }

    /** Caller holds the shift and drawer account locks. */
    private function postMovement(User $actor, CashRegister $register, Account $account, array $movement): CashRegisterMovement
    {
        $amount = round((float) $movement['amount'], 2);
        if ($movement['type'] === 'in') {
            $account->increment('balance', $amount);
            $register->increment('cash_in', $amount);
        } else {
            $account->decrement('balance', $amount);
            $register->increment('cash_out', $amount);
        }

        return CashRegisterMovement::create(['request_uuid' => $movement['request_uuid'] ?? null, 'cash_register_id' => $register->id,
            'user_id' => $actor->id, 'type' => $movement['type'], 'kind' => $movement['kind'], 'amount' => $amount,
            'reason' => $movement['reason'], 'note' => $movement['note'] ?? null, 'account_id' => $account->id]);
    }

    /** @return array{account_id: ?int, cash_register_id: ?int, is_cash: bool} */
    public function paymentContext(User $user, int $warehouseId, PaymentMethod $method, ?int $accountId): array
    {
        $register = null;
        if ($method->is_cash) {
            $register = CashRegister::where('user_id', $user->id)->where('warehouse_id', $warehouseId)
                ->where('status', 'open')->lockForUpdate()->first();
            $this->require($register !== null && $register->account_id !== null, 'open_first');
            $this->require($accountId === null || $accountId === $register->account_id, 'account_mismatch');
            $accountId = $register->account_id;
        }
        $this->require($accountId !== null || strtolower(trim($method->name)) === 'wallet', 'payment_account');
        if ($accountId !== null) {
            $account = Account::whereNull('deleted_at')->lockForUpdate()->findOrFail($accountId);
            $this->require($method->is_cash || $account->account_type !== 'cashier', 'noncash_drawer');
            $this->require(! $method->is_cash || ($account->account_type === 'cashier' && $account->cashier_id === $user->id), 'drawer');
        }

        return ['account_id' => $accountId, 'cash_register_id' => $register?->id, 'is_cash' => (bool) $method->is_cash];
    }

    /** Called inside the sale transaction, after paymentContext has locked the drawer. */
    public function postSalePayment(array $attributes, array $context): PaymentSale
    {
        $payment = PaymentSale::create(array_merge($attributes, $context));
        if ($payment->account_id !== null) {
            Account::whereKey($payment->account_id)->increment('balance', $payment->montant);
        }

        return $payment;
    }

    public function postRefundPayment(array $attributes, array $context): PaymentSaleReturns
    {
        $amount = round((float) $attributes['montant'], 2);
        if ($context['cash_register_id'] !== null) {
            $register = CashRegister::findOrFail($context['cash_register_id']);
            $summary = $this->summary($register);
            $this->require($amount <= $summary['expected_cash'] && $amount <= $summary['account_balance'], 'insufficient');
        }
        $payment = PaymentSaleReturns::create(array_merge($attributes, $context));
        if ($payment->account_id !== null) {
            Account::whereKey($payment->account_id)->decrement('balance', $amount);
        }

        return $payment;
    }

    public function assertUnlinkedPayment(PaymentSale|PaymentSaleReturns $payment): void
    {
        $this->require($payment->cash_register_id === null, 'linked_payment');
    }

    public function assertSaleMutable(int $saleId): void
    {
        $this->require(! PaymentSale::where('sale_id', $saleId)->whereNotNull('cash_register_id')->exists(), 'linked_payment');
    }

    public function assertReturnMutable(int $returnId): void
    {
        $this->require(! PaymentSaleReturns::where('sale_return_id', $returnId)->whereNotNull('cash_register_id')->exists(), 'linked_payment');
    }

    public function summary(CashRegister $register): array
    {
        $closed = $register->status === 'closed' && $register->cash_summary_version === 1;
        $received = $closed ? $register->total_sales : $this->cashPayments($register, 'payment_sales', 'sales', 'sale_id');
        $refunded = $closed ? $register->cash_refunds : $this->cashPayments($register, 'payment_sale_returns', 'sale_returns', 'sale_return_id');

        return ['cash_received' => $received, 'cash_refunded' => $refunded,
            'cash_out' => (float) $register->cash_out, 'cash_in' => (float) $register->cash_in,
            'expected_cash' => round($register->opening_balance + $received - $refunded + $register->cash_in - $register->cash_out, 2),
            'account_balance' => $register->account_id === null ? null : (float) Account::whereKey($register->account_id)->value('balance')];
    }

    /**
     * X report while the shift is open, Z report once it is closed. Cash
     * figures come from summary() (stored totals for a closed shift); the
     * per-method lines, movements and handovers explain them.
     */
    public function report(CashRegister $register): array
    {
        $register->loadMissing(['user:id,firstname,lastname,username', 'warehouse:id,name', 'account:id,account_name']);
        $summary = $this->summary($register);
        $movements = CashRegisterMovement::with('user:id,username')->where('cash_register_id', $register->id)->orderBy('id')->get();
        $handovers = $this->handovers($register->id);
        $manual = $movements->where('kind', CashRegisterMovement::KIND_MANUAL);
        $sum = fn ($rows) => round((float) $rows->sum('amount'), 2);
        $paidIn = $sum($manual->where('type', 'in'));
        $paidOut = $sum($manual->where('type', 'out'));
        $openingRows = $movements->where('kind', CashRegisterMovement::KIND_OPENING_COUNT);
        $openingGap = round($sum($openingRows->where('type', 'in')) - $sum($openingRows->where('type', 'out')), 2);
        $handedOver = $sum($handovers);
        $closed = $register->status === 'closed';
        $user = $register->user;

        return [
            'type' => $closed ? 'Z' : 'X',
            'generated_at' => now()->format('Y-m-d H:i:s'),
            'company' => DB::table('settings')->value('CompanyName'),
            'register' => ['id' => $register->id, 'status' => $register->status,
                'opened_at' => $register->opened_at?->format('Y-m-d H:i:s'), 'closed_at' => $register->closed_at?->format('Y-m-d H:i:s'),
                'cashier' => ['id' => $register->user_id, 'name' => $user ? (trim($user->firstname.' '.$user->lastname) ?: $user->username) : null],
                'warehouse' => ['id' => $register->warehouse_id, 'name' => $register->warehouse?->name],
                'account' => ['id' => $register->account_id, 'name' => $register->account?->account_name]],
            'sales' => $this->documents($register, 'sales') + ['by_method' => $this->paymentsByMethod($register, 'payment_sales', 'sales', 'sale_id')],
            'returns' => $this->documents($register, 'sale_returns') + ['by_method' => $this->paymentsByMethod($register, 'payment_sale_returns', 'sale_returns', 'sale_return_id')],
            'movements' => $movements->map(fn (CashRegisterMovement $row) => ['id' => $row->id, 'type' => $row->type, 'kind' => $row->kind,
                'amount' => $row->amount, 'reason' => $row->reason, 'note' => $row->note, 'user' => $row->user?->username,
                'created_at' => $row->created_at?->format('Y-m-d H:i:s')])->values()->all(),
            'handovers' => $handovers->map(fn ($row) => ['id' => $row->id, 'amount' => (float) $row->amount, 'receiver_name' => $row->receiver_name,
                'to_account' => $row->to_account, 'notes' => $row->notes, 'created_at' => (string) $row->created_at])->values()->all(),
            'cash' => [
                'opening' => (float) $register->opening_balance,
                'opening_count_gap' => $openingGap,
                'cash_sales' => $summary['cash_received'],
                'cash_refunds' => $summary['cash_refunded'],
                'paid_in' => $paidIn,
                'paid_out' => $paidOut,
                'handovers' => $handedOver,
                // cash_in / cash_out recorded before the movement log existed.
                'other_in' => round($summary['cash_in'] - $sum($movements->where('type', 'in')), 2),
                'other_out' => round($summary['cash_out'] - $sum($movements->where('type', 'out')) - $handedOver, 2),
                'expected' => $summary['expected_cash'],
                'counted' => $closed ? (float) $register->closing_balance : null,
                'difference' => $closed ? (float) $register->difference : null,
                'account_balance' => $summary['account_balance'],
            ],
        ];
    }

    public function movements(int $registerId): \Illuminate\Support\Collection
    {
        return CashRegisterMovement::with('user:id,username')->where('cash_register_id', $registerId)->orderByDesc('id')->limit(50)->get();
    }

    /** Handover receipts with their source / destination account names, newest first. */
    public function handovers(int $registerId, ?int $limit = null): \Illuminate\Support\Collection
    {
        return CashRegisterHandover::query()->join('transfer_money', 'transfer_money.id', '=', 'cash_register_handovers.transfer_money_id')
            ->join('accounts as source', 'source.id', '=', 'transfer_money.from_account_id')
            ->join('accounts as destination', 'destination.id', '=', 'transfer_money.to_account_id')
            ->where('cash_register_id', $registerId)->orderByDesc('cash_register_handovers.id')->when($limit, fn ($query) => $query->limit($limit))
            ->get(['cash_register_handovers.*', 'source.account_name as from_account', 'destination.account_name as to_account']);
    }

    private function window(CashRegister $register): array
    {
        return [$register->opened_at, ($register->closed_at ?? now())->endOfSecond()->format('Y-m-d H:i:s.u')];
    }

    /** Documents the shift's cashier created in the shift's branch during the shift. */
    private function documents(CashRegister $register, string $table): array
    {
        $row = DB::table($table)->whereNull('deleted_at')->where('user_id', $register->user_id)
            ->where('warehouse_id', $register->warehouse_id)->whereBetween('created_at', $this->window($register))
            ->selectRaw('COUNT(*) as count, COALESCE(SUM(GrandTotal), 0) as total, COALESCE(SUM(paid_amount), 0) as paid')->first();

        return ['count' => (int) $row->count, 'total' => round((float) $row->total, 2), 'paid' => round((float) $row->paid, 2),
            'due' => round((float) $row->total - (float) $row->paid, 2)];
    }

    /**
     * Payments taken (or refunded) during the shift, per method. Cash rows use
     * the same scope as cashPayments(); non-cash rows never carry the shift id
     * or the drawer account, so they are matched on cashier + branch + time.
     */
    private function paymentsByMethod(CashRegister $register, string $table, string $document, string $foreignKey): array
    {
        $isCash = 'COALESCE(payments.is_cash, methods.is_cash, 0)';
        $rows = DB::table("$table as payments")
            ->join("$document as documents", 'documents.id', '=', "payments.$foreignKey")
            ->leftJoin('payment_methods as methods', 'methods.id', '=', 'payments.payment_method_id')
            ->whereNull('payments.deleted_at')->whereNull('documents.deleted_at')
            ->where(fn ($query) => $query->where('payments.cash_register_id', $register->id)
                ->orWhere(fn ($legacy) => $legacy->whereNull('payments.cash_register_id')
                    ->where('payments.user_id', $register->user_id)->where('documents.warehouse_id', $register->warehouse_id)
                    ->whereBetween('payments.created_at', $this->window($register))
                    ->when($register->account_id !== null, fn ($bound) => $bound->where(fn ($bind) => $bind->whereRaw("$isCash = 0")
                        ->orWhere('payments.account_id', $register->account_id)))))
            ->groupBy('payments.payment_method_id', 'methods.name', 'payments.is_cash', 'methods.is_cash')
            ->selectRaw("payments.payment_method_id, methods.name, $isCash as is_cash, COUNT(*) as count, SUM(payments.montant) as total")
            ->get();

        return $rows->groupBy(fn ($row) => $row->payment_method_id.'|'.(int) $row->is_cash)->map(fn ($group) => [
            'payment_method_id' => $group->first()->payment_method_id === null ? null : (int) $group->first()->payment_method_id,
            'name' => $group->first()->name, 'is_cash' => (bool) $group->first()->is_cash,
            'count' => (int) $group->sum('count'), 'total' => round((float) $group->sum('total'), 2),
        ])->sortByDesc('total')->values()->all();
    }

    private function cashPayments(CashRegister $register, string $table, string $document, string $foreignKey): float
    {
        return round((float) DB::table("$table as payments")
            ->join("$document as documents", 'documents.id', '=', "payments.$foreignKey")
            ->leftJoin('payment_methods as methods', 'methods.id', '=', 'payments.payment_method_id')
            ->whereNull('payments.deleted_at')->whereNull('documents.deleted_at')
            ->where(fn ($query) => $query->where('payments.is_cash', true)
                ->orWhere(fn ($legacy) => $legacy->whereNull('payments.is_cash')->where('methods.is_cash', true)))
            ->where(fn ($query) => $query->where('payments.cash_register_id', $register->id)
                ->orWhere(fn ($legacy) => $legacy->whereNull('payments.cash_register_id')
                    ->where('payments.user_id', $register->user_id)->where('documents.warehouse_id', $register->warehouse_id)
                    ->when($register->account_id !== null, fn ($bound) => $bound->where('payments.account_id', $register->account_id))
                    ->whereBetween('payments.created_at', [$register->opened_at, ($register->closed_at ?? now())->endOfSecond()->format('Y-m-d H:i:s.u')])))
            ->sum('payments.montant'), 2);
    }

    public function handover(User $actor, array $handover): CashRegisterHandover
    {
        return DB::transaction(function () use ($actor, $handover): CashRegisterHandover {
            $register = CashRegister::lockForUpdate()->findOrFail($handover['register_id']);
            $this->access->authorize($actor, $register);
            $existing = CashRegisterHandover::where('request_uuid', $handover['request_uuid'])->first();
            if ($existing !== null) {
                $this->require($this->sameHandover($existing, $actor, $handover), 'duplicate_mismatch');

                return $existing;
            }
            $this->require($register->status === 'open' && $register->account_id !== null, 'closed');
            $receiver = $this->access->receivers($register->warehouse_id)->find($handover['receiver_id']);
            $this->require($receiver !== null && $receiver->id !== $register->user_id, 'receiver');
            $this->require((int) $handover['to_account_id'] !== $register->account_id, 'different_accounts');

            return $this->postHandover($actor, $register, $receiver, $handover);
        }, 3);
    }

    private function postHandover(User $actor, CashRegister $register, User $receiver, array $handover): CashRegisterHandover
    {
        $accounts = Account::whereNull('deleted_at')->whereIn('id', [$register->account_id, $handover['to_account_id']])
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $source = $accounts->get($register->account_id);
        $destination = $accounts->get((int) $handover['to_account_id']);
        $this->require($source !== null && $destination !== null && $destination->account_type === 'treasury', 'treasury');
        $this->require($source->account_type === 'cashier' && $source->cashier_id === $register->user_id, 'drawer');
        $amount = round((float) $handover['amount'], 2);
        $expected = $this->summary($register)['expected_cash'];
        $this->require($amount > 0 && $amount <= $source->balance && $amount <= $expected, 'insufficient');
        $source->decrement('balance', $amount);
        $destination->increment('balance', $amount);
        $register->increment('cash_out', $amount);
        $transfer = TransferMoney::create(['date' => now()->toDateString(), 'from_account_id' => $source->id,
            'to_account_id' => $destination->id, 'amount' => $amount]);

        return CashRegisterHandover::create(['request_uuid' => $handover['request_uuid'], 'cash_register_id' => $register->id,
            'transfer_money_id' => $transfer->id, 'created_by' => $actor->id, 'receiver_id' => $receiver->id,
            'receiver_name' => $receiver->username, 'amount' => $amount,
            'expected_cash_after' => round($expected - $amount, 2), 'notes' => $handover['notes'] ?? null]);
    }

    private function sameHandover(CashRegisterHandover $receipt, User $actor, array $handover): bool
    {
        $transfer = TransferMoney::findOrFail($receipt->transfer_money_id);

        return (int) $receipt->created_by === $actor->id && (int) $receipt->cash_register_id === (int) $handover['register_id']
            && (int) $receipt->receiver_id === (int) $handover['receiver_id'] && $transfer->to_account_id === (int) $handover['to_account_id']
            && $receipt->amount === round((float) $handover['amount'], 2) && ($receipt->notes ?? '') === ($handover['notes'] ?? '');
    }

    public function close(User $actor, int $registerId, array $closing): CashRegister
    {
        return DB::transaction(function () use ($actor, $registerId, $closing): CashRegister {
            $register = CashRegister::lockForUpdate()->findOrFail($registerId);
            $this->access->authorize($actor, $register);
            $this->require($register->status === 'open', 'closed');
            $summary = $this->summary($register);
            $register->fill(['total_sales' => $summary['cash_received'], 'cash_refunds' => $summary['cash_refunded'],
                'closing_balance' => $closing['counted_cash'], 'difference' => round($closing['counted_cash'] - $summary['expected_cash'], 2),
                'status' => 'closed', 'closed_at' => now(), 'cash_summary_version' => 1,
                'notes' => trim(($register->notes ?? '')."\n".($closing['notes'] ?? ''))])->save();

            return $register;
        }, 3);
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['cash_register' => __('cashier.'.$message)]);
        }
    }

    public function assertNoOpenDrawerMovement(array $accountIds): void
    {
        $this->require(! CashRegister::where('status', 'open')->whereIn('account_id', $accountIds)->exists(), 'active_account');
    }

    public function lockGeneralAccounts(array $accountIds): void
    {
        Account::whereIn('id', array_filter($accountIds))->orderBy('id')->lockForUpdate()->get();
        $this->assertNoOpenDrawerMovement($accountIds);
    }
}
