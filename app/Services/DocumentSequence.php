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

    private function lockedRow(string $series): ?object
    {
        return DB::table('document_sequences')->where('name', $series)->lockForUpdate()->first();
    }
}
