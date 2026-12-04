<?php

namespace App\Services;

use App\Models\Client;
use App\Models\GiftCard;
use App\Models\LoyaltyPointTransaction;
use App\Models\LoyaltyReward;
use App\Models\LoyaltyRewardRedemption;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\StoreCoupon;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Redemption of loyalty "items" (rewards) for points. The existing sale-based
 * earning stays untouched; this service only spends points and fulfils rewards,
 * writing a ledger row for every points movement it makes.
 */
class LoyaltyService
{
    public function __construct(private WalletService $wallets)
    {
    }

    public function balanceFor(int $clientId): float
    {
        return (float) (Client::where('id', $clientId)->value('points') ?? 0);
    }

    /**
     * Rewards a customer can currently see/redeem (active + in stock), ordered.
     */
    public function availableRewards()
    {
        return LoyaltyReward::where('active', true)
            ->where(fn ($q) => $q->whereNull('stock')->orWhere('stock', '>', 0))
            ->orderBy('sort_order')
            ->orderBy('points_cost')
            ->get();
    }

    /**
     * Redeem a reward for a customer: spend points, write the ledger, and fulfil
     * by type (gift_card → wallet credit, voucher → coupon, product → pending).
     */
    public function redeem(LoyaltyReward $reward, int $clientId, string $channel = 'storefront', ?int $userId = null): LoyaltyRewardRedemption
    {
        return DB::transaction(function () use ($reward, $clientId, $channel, $userId) {
            $client = Client::whereKey($clientId)->lockForUpdate()->first();
            if (! $client) {
                throw new LoyaltyException(__('messages.LoyaltyClientMissing'), 404);
            }
            if (! $client->is_royalty_eligible) {
                throw new LoyaltyException(__('messages.LoyaltyNotEligible'));
            }

            $r = LoyaltyReward::whereKey($reward->id)->lockForUpdate()->first();
            if (! $r || ! $r->isRedeemable()) {
                throw new LoyaltyException(__('messages.RewardUnavailable'), 422);
            }

            $cost = (float) $r->points_cost;
            if ((float) $client->points < $cost) {
                throw new LoyaltyException(__('messages.NotEnoughPoints'), 422, [
                    'balance' => (float) $client->points,
                    'required' => $cost,
                ]);
            }

            // Per-customer limit
            if ($r->per_customer_limit !== null) {
                $already = LoyaltyRewardRedemption::where('reward_id', $r->id)
                    ->where('client_id', $clientId)
                    ->where('status', '!=', 'cancelled')
                    ->count();
                if ($already >= $r->per_customer_limit) {
                    throw new LoyaltyException(__('messages.RewardLimitReached'), 422);
                }
            }

            // Spend points + ledger.
            $client->decrement('points', $cost);
            $newBalance = (float) $client->fresh()->points;
            LoyaltyPointTransaction::create([
                'client_id' => $clientId,
                'type' => 'redeem',
                'points' => -1 * $cost,
                'balance_after' => $newBalance,
                'source' => 'reward',
                'reference_type' => LoyaltyReward::class,
                'reference_id' => $r->id,
                'note' => __('messages.LoyaltyRedeemNote', ['name' => $r->name]),
                'created_by' => $userId,
            ]);

            if ($r->stock !== null) {
                $r->decrement('stock');
            }

            // Fulfil by type.
            $refType = null;
            $refId = null;
            $code = null;
            $status = 'issued';

            if ($r->type === 'gift_card') {
                $card = GiftCard::create([
                    'type' => 'gift_card',
                    'code' => $this->wallets->generateGiftCardCode('LGC'),
                    'name' => $r->name,
                    'amount' => $r->value,
                    'balance' => $r->value,
                    'status' => 'active',
                    'note' => __('messages.LoyaltyGiftCardNote'),
                    'created_by' => $userId,
                ]);
                // Credit the customer's wallet with the card value (marks card redeemed).
                $this->wallets->redeemGiftCard($card->code, $clientId, $userId);
                $refType = GiftCard::class;
                $refId = $card->id;
                $code = $card->code;
                $status = 'fulfilled';
            } elseif ($r->type === 'voucher') {
                $coupon = StoreCoupon::create([
                    'code' => $this->generateCouponCode(),
                    'description' => $r->name,
                    'type' => 'fixed',
                    'value' => $r->value,
                    'usage_limit' => 1,
                    'per_customer_limit' => 1,
                    'enabled' => true,
                ]);
                $refType = StoreCoupon::class;
                $refId = $coupon->id;
                $code = $coupon->code;
                $status = 'issued';
            } else { // product
                $refType = \App\Models\Product::class;
                $refId = $r->product_id;
                $status = 'issued'; // pending fulfilment by staff
            }

            return LoyaltyRewardRedemption::create([
                'reward_id' => $r->id,
                'client_id' => $clientId,
                'reward_name' => $r->name,
                'reward_type' => $r->type,
                'points_spent' => $cost,
                'status' => $status,
                'channel' => $channel,
                'reference_type' => $refType,
                'reference_id' => $refId,
                'code' => $code,
                'created_by' => $userId,
                'fulfilled_at' => $status === 'fulfilled' ? Carbon::now() : null,
                'fulfilled_by' => $status === 'fulfilled' ? $userId : null,
            ]);
        });
    }

    /**
     * Manual admin adjustment of a customer's points (credit or debit) with a ledger row.
     */
    public function adjust(int $clientId, string $type, float $points, ?string $note, ?int $userId): LoyaltyPointTransaction
    {
        $points = round(abs($points), 2);
        if ($points <= 0) {
            throw new LoyaltyException(__('messages.LoyaltyInvalidAmount'));
        }

        return DB::transaction(function () use ($clientId, $type, $points, $note, $userId) {
            $client = Client::whereKey($clientId)->lockForUpdate()->first();
            if (! $client) {
                throw new LoyaltyException(__('messages.LoyaltyClientMissing'), 404);
            }

            if ($type === 'debit') {
                if ((float) $client->points < $points) {
                    throw new LoyaltyException(__('messages.NotEnoughPoints'), 422);
                }
                $client->decrement('points', $points);
                $signed = -1 * $points;
            } else {
                $client->increment('points', $points);
                $signed = $points;
            }

            return LoyaltyPointTransaction::create([
                'client_id' => $clientId,
                'type' => 'adjustment',
                'points' => $signed,
                'balance_after' => (float) $client->fresh()->points,
                'source' => 'manual',
                'note' => $note,
                'created_by' => $userId,
            ]);
        });
    }

    /**
     * Cancel a still-issued redemption: refund the points and disable a voucher.
     * (Fulfilled gift-card redemptions already funded a wallet and cannot be auto-reversed.)
     */
    public function cancelRedemption(LoyaltyRewardRedemption $redemption, ?int $userId): LoyaltyRewardRedemption
    {
        if ($redemption->status !== 'issued') {
            throw new LoyaltyException(__('messages.RedemptionNotCancellable'), 422);
        }

        return DB::transaction(function () use ($redemption, $userId) {
            $client = Client::whereKey($redemption->client_id)->lockForUpdate()->first();
            if ($client) {
                $client->increment('points', (float) $redemption->points_spent);
                LoyaltyPointTransaction::create([
                    'client_id' => $client->id,
                    'type' => 'reversed',
                    'points' => (float) $redemption->points_spent,
                    'balance_after' => (float) $client->fresh()->points,
                    'source' => 'reward',
                    'reference_type' => LoyaltyRewardRedemption::class,
                    'reference_id' => $redemption->id,
                    'note' => __('messages.LoyaltyReversedNote', ['name' => $redemption->reward_name]),
                    'created_by' => $userId,
                ]);
            }

            // Disable an issued voucher so it can no longer be used.
            if ($redemption->reference_type === StoreCoupon::class && $redemption->reference_id) {
                StoreCoupon::whereKey($redemption->reference_id)->update(['enabled' => false]);
            }

            $redemption->update([
                'status' => 'cancelled',
                'fulfilled_by' => $userId,
                'fulfilled_at' => Carbon::now(),
            ]);

            return $redemption;
        });
    }

    /* ----------------------------------------------------------------
     | Points on sales. The POS / sales controllers used to decrement only
     | "if balance >= used" yet still record used_points and give the
     | discount_from_points, so a customer got the discount without paying
     | the points. These methods lock the customer, refuse what the balance
     | cannot cover, and write a ledger row for every movement.
     * ---------------------------------------------------------------- */

    /**
     * Spend $used and credit $earned points for a sale, inside the caller's
     * transaction. Throws LoyaltyException (422) when the customer cannot
     * spend that many points; nothing moves then. Ineligible customers earn
     * nothing and cannot spend. Updates sales.used_points / earned_points.
     *
     * @return array{used: float, earned: float}
     */
    public function applyToSale(Sale $sale, float $used, float $earned, ?int $userId = null): array
    {
        $used = round(max(0.0, $used), 2);
        $earned = round(max(0.0, $earned), 2);

        return DB::transaction(function () use ($sale, $used, $earned, $userId) {
            $client = Client::whereKey($sale->client_id)->lockForUpdate()->first();
            if (! $client || ! $client->is_royalty_eligible) {
                if ($used > 0) {
                    throw new LoyaltyException(__('messages.LoyaltyNotEligible'));
                }
                $used = $earned = 0.0;
            } elseif ($used > round((float) $client->points, 2)) {
                throw new LoyaltyException(__('messages.NotEnoughPoints'), 422, [
                    'balance' => (float) $client->points, 'required' => $used,
                ]);
            }

            if ($client && $used > 0) {
                $client->decrement('points', $used);
                $this->ledger($client, 'redeem', -$used, 'sale', Sale::class, $sale->id, 'Sale '.$sale->Ref, $userId);
            }
            if ($client && $earned > 0) {
                $client->increment('points', $earned);
                $this->ledger($client, 'earn', $earned, 'sale', Sale::class, $sale->id, 'Sale '.$sale->Ref, $userId);
            }
            DB::table('sales')->where('id', $sale->id)->update(['used_points' => $used, 'earned_points' => $earned]);

            return ['used' => $used, 'earned' => $earned];
        });
    }

    /**
     * Sale deleted / cancelled (or about to be re-applied after an edit): give
     * back the points it spent and take back the points it earned, net of any
     * return already revoked. Safe to call twice. The balance may go negative
     * when the earned points were already spent: the customer owes them.
     */
    public function reverseForSale(Sale $sale, ?int $userId = null): float
    {
        return DB::transaction(function () use ($sale, $userId) {
            $client = Client::whereKey($sale->client_id)->lockForUpdate()->first();
            if (! $client) {
                return 0.0;
            }
            $this->backfillLegacySale($sale, $client);
            $returnIds = DB::table('sale_returns')->where('sale_id', $sale->id)->pluck('id');
            $net = (float) LoyaltyPointTransaction::where('client_id', $client->id)
                ->where(fn ($q) => $q->where(fn ($s) => $s->where('reference_type', Sale::class)->where('reference_id', $sale->id))
                    ->orWhere(fn ($r) => $r->where('reference_type', SaleReturn::class)->whereIn('reference_id', $returnIds)))
                ->sum('points');
            $net = round($net, 2);
            if ($net != 0.0) {
                $client->increment('points', -$net);
                $this->ledger($client, 'reversed', -$net, 'sale', Sale::class, $sale->id, 'Sale '.$sale->Ref.' reversed', $userId);
            }
            DB::table('sales')->where('id', $sale->id)->update(['used_points' => 0, 'earned_points' => 0]);

            return -$net;
        });
    }

    /**
     * A received return takes back the points earned on the returned items
     * (quantity × product points), never more than the sale earned. Call again
     * after the return is edited: it re-computes. Returns the points revoked.
     */
    public function revokeForReturn(SaleReturn $return, ?int $userId = null): float
    {
        return $this->syncReturn($return, true, $userId);
    }

    /** The return was deleted: give the revoked points back. */
    public function restoreForReturn(SaleReturn $return, ?int $userId = null): float
    {
        return $this->syncReturn($return, false, $userId);
    }

    private function syncReturn(SaleReturn $return, bool $active, ?int $userId): float
    {
        return DB::transaction(function () use ($return, $active, $userId) {
            $return = SaleReturn::find($return->id) ?? $return; // current statut / details
            $client = Client::whereKey($return->client_id)->lockForUpdate()->first();
            $sale = $return->sale_id ? Sale::find($return->sale_id) : null;
            // A deleted sale already netted its returns' points (reverseForSale).
            if (! $client || ! $sale || $sale->deleted_at !== null) {
                return 0.0;
            }
            $this->backfillLegacySale($sale, $client);
            $this->backfillLegacyReturn($return, $client);

            $target = 0.0;
            if ($active && $return->statut === 'received' && $return->deleted_at === null) {
                // What the sale earns as it stands now (an edit re-applies it;
                // the ledger still holds the pre-edit "earn" row).
                $earned = (float) DB::table('sales')->where('id', $sale->id)->value('earned_points');
                $onItems = (float) DB::table('sale_return_details as d')->join('products as p', 'p.id', '=', 'd.product_id')
                    ->where('d.sale_return_id', $return->id)->sum(DB::raw('d.quantity * p.points'));
                $otherReturns = -(float) LoyaltyPointTransaction::where('reference_type', SaleReturn::class)
                    ->whereIn('reference_id', DB::table('sale_returns')->where('sale_id', $sale->id)->where('id', '!=', $return->id)->pluck('id'))
                    ->sum('points');
                $target = round(max(0.0, min($onItems, $earned - $otherReturns)), 2);
            }
            $current = -round((float) LoyaltyPointTransaction::where('reference_type', SaleReturn::class)
                ->where('reference_id', $return->id)->sum('points'), 2);
            $delta = round($target - $current, 2); // > 0: revoke more
            if ($delta != 0.0) {
                $client->increment('points', -$delta);
                $this->ledger($client, $delta > 0 ? 'return' : 'reversed', -$delta, 'sale_return', SaleReturn::class, $return->id,
                    'Return '.$return->Ref, $userId);
            }
            // Kept on the return for display / reports; the ledger is the source of truth.
            DB::table('sale_returns')->where('id', $return->id)->update(['points_reversed' => $target]);

            return $target;
        });
    }

    /** Returns from before the ledger that already took points (sale_returns.points_reversed): record it, no balance change. */
    private function backfillLegacyReturn(SaleReturn $return, Client $client): void
    {
        $reversed = (float) (DB::table('sale_returns')->where('id', $return->id)->value('points_reversed') ?? 0);
        if ($reversed <= 0 || LoyaltyPointTransaction::where('reference_type', SaleReturn::class)->where('reference_id', $return->id)->exists()) {
            return;
        }
        $this->ledger($client, 'return', -$reversed, 'sale_return', SaleReturn::class, $return->id, 'Return '.$return->Ref.' (before ledger)', null);
    }

    /** Sales from before the ledger: record their used/earned points (no balance change) so reversal nets correctly. */
    private function backfillLegacySale(Sale $sale, Client $client): void
    {
        $hasRows = LoyaltyPointTransaction::where('reference_type', Sale::class)->where('reference_id', $sale->id)->exists();
        if ($hasRows) {
            return;
        }
        $row = DB::table('sales')->where('id', $sale->id)->first(['used_points', 'earned_points', 'Ref']);
        if ((float) ($row->used_points ?? 0) > 0) {
            $this->ledger($client, 'redeem', -(float) $row->used_points, 'sale', Sale::class, $sale->id, 'Sale '.$row->Ref.' (before ledger)', null);
        }
        if ((float) ($row->earned_points ?? 0) > 0) {
            $this->ledger($client, 'earn', (float) $row->earned_points, 'sale', Sale::class, $sale->id, 'Sale '.$row->Ref.' (before ledger)', null);
        }
    }

    private function ledger(Client $client, string $type, float $points, string $source, string $refType, int $refId, string $note, ?int $userId): void
    {
        LoyaltyPointTransaction::create([
            'client_id' => $client->id,
            'type' => $type,
            'points' => round($points, 2),
            'balance_after' => (float) Client::whereKey($client->id)->value('points'),
            'source' => $source,
            'reference_type' => $refType,
            'reference_id' => $refId,
            'note' => mb_substr($note, 0, 255),
            'created_by' => $userId ?? auth()->id(),
        ]);
    }

    private function generateCouponCode(): string
    {
        do {
            $code = 'LOY-'.strtoupper(Str::random(4).'-'.Str::random(4));
        } while (StoreCoupon::withTrashed()->where('code', $code)->exists());

        return $code;
    }
}
