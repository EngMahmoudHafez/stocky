<?php

declare(strict_types=1);

namespace App\Services;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Gap-tolerant, duplicate-free document numbers.
 *
 * One row per series in document_sequences, locked (SELECT … FOR UPDATE)
 * while the next value is taken, so concurrent documents queue up instead of
 * reading the same "last Ref". Called inside the document's transaction the
 * lock is held until that document is saved; outside one, it opens its own.
 *
 * The first use of a series seeds the counter from the existing documents
 * ($seed), and $taken skips numbers that another code path (online orders,
 * imports…) already used.
 */
final class DocumentSequence
{
    /**
     * @param  Closure(): int  $seed  last number already used by existing documents
     * @param  Closure(int): bool|null  $taken  true when that number is already used
     */
    public function next(string $series, Closure $seed, ?Closure $taken = null): int
    {
        $take = function () use ($series, $seed, $taken): int {
            $row = $this->lockedRow($series);
            if (! $row) {
                DB::table('document_sequences')->insertOrIgnore([
                    'name' => $series, 'last_value' => max(0, (int) $seed()), 'created_at' => now(), 'updated_at' => now(),
                ]);
                $row = $this->lockedRow($series);
            }

            $value = (int) $row->last_value;
            do {
                $value++;
            } while ($taken && $taken($value));

            DB::table('document_sequences')->where('id', $row->id)->update(['last_value' => $value, 'updated_at' => now()]);

            return $value;
        };

        return DB::transactionLevel() > 0 ? $take() : DB::transaction($take, 3);
    }

    /** The number next() would return now, without taking it (display only). */
    public function peek(string $series, Closure $seed, ?Closure $taken = null): int
    {
        $last = DB::table('document_sequences')->where('name', $series)->value('last_value');
        $value = $last === null ? max(0, (int) $seed()) : (int) $last;
        do {
            $value++;
        } while ($taken && $taken($value));

        return $value;
    }

    /**
     * "PREFIX_0042" refs of $table.$column (sale returns, purchases, purchase
     * returns, online orders…): continues from the newest existing ref with
     * that prefix, skips numbers already used.
     */
    public function prefixedRef(string $series, string $table, string $prefix, int $pad = 4, string $sep = '_', string $column = 'Ref'): string
    {
        $last = (string) (DB::table($table)->where($column, 'like', str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $prefix.$sep).'%')
            ->orderByDesc('id')->value($column) ?? '');
        $format = fn (int $n) => $prefix.$sep.str_pad((string) $n, $pad, '0', STR_PAD_LEFT);
        $seed = function () use ($last, $prefix, $sep) {
            $tail = substr($last, strlen($prefix.$sep));

            return $tail !== '' && ctype_digit($tail) ? (int) $tail : 0;
        };
        $taken = fn (int $n) => DB::table($table)->where($column, $format($n))->exists();

        return $format(self::displayOnly() ? $this->peek($series, $seed, $taken) : $this->next($series, $seed, $taken));
    }

    /**
     * Payment refs like "INV/RT_1112": the head and separator of the newest
     * payment are kept (default "{$defaultHead}_1111" on an empty table).
     */
    public function paymentRef(string $series, string $table, string $defaultHead): string
    {
        $last = (string) (DB::table($table)->orderByDesc('id')->value('Ref') ?? '');
        $head = $defaultHead;
        $sep = '_';
        $lastNumber = 1110;
        foreach (['_', '-'] as $candidate) {
            $pos = strrpos($last, $candidate);
            if ($pos !== false && ctype_digit(substr($last, $pos + 1))) {
                $head = substr($last, 0, $pos);
                $sep = $candidate;
                $lastNumber = (int) substr($last, $pos + 1);
                break;
            }
        }
        $format = fn (int $n) => $head.$sep.$n;
        $taken = fn (int $n) => DB::table($table)->where('Ref', $format($n))->exists();
        $name = $series.':'.$head.$sep;

        return $format(self::displayOnly() ? $this->peek($name, fn () => $lastNumber, $taken) : $this->next($name, fn () => $lastNumber, $taken));
    }

    /** A GET to a controller's getNumberOrder only displays the next number: don't use it up. */
    public static function displayOnly(): bool
    {
        $request = request();

        return $request->isMethod('GET') && optional($request->route())->getActionMethod() === 'getNumberOrder';
    }

    private function lockedRow(string $series): ?object
    {
        return DB::table('document_sequences')->where('name', $series)->lockForUpdate()->first();
    }
}
