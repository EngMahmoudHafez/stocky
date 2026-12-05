<?php

namespace App\Http\Controllers\Reports\Concerns;

/**
 * In-PHP sorting of assembled report rows, shared by the report controllers.
 */
trait SortsReportRows
{
    /**
     * Sort an array of already-built report rows by a (possibly computed) key.
     * Used by report endpoints whose sortable columns are assembled in PHP or
     * come from relations, so they can't be ordered in SQL. Numeric-looking
     * values (after stripping thousands separators) compare numerically;
     * everything else — including 'Y-m-d' date strings — compares as text.
     */
    private function sortRowsByKey(array $rows, $key, $dir)
    {
        $asc = strtolower((string) $dir) !== 'desc';
        usort($rows, function ($a, $b) use ($key, $asc) {
            $av = $a[$key] ?? null;
            $bv = $b[$key] ?? null;
            $an = str_replace(',', '', (string) $av);
            $bn = str_replace(',', '', (string) $bv);
            if ($an !== '' && $bn !== '' && is_numeric($an) && is_numeric($bn)) {
                $cmp = (float) $an <=> (float) $bn;
            } else {
                $cmp = strcasecmp((string) $av, (string) $bv);
            }
            return $asc ? $cmp : -$cmp;
        });
        return $rows;
    }
}
