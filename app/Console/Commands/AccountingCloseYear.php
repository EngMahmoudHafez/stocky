<?php

namespace App\Console\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * NEW FEATURE - SAFE ADDITION
 */
class AccountingCloseYear extends Command
{
    protected $signature = 'accounting:close-year {--year=}';

    protected $description = 'Create year-end closing entry transferring P&L to retained earnings';

    public function handle(): int
    {
        if (! config('accounting_v2.enabled', true)) {
            $this->info('Accounting V2 is disabled. Nothing to do.');

            return 0;
        }
        if (! Schema::hasTable('acc_journal_entry_lines')) {
            $this->warn('Accounting tables not installed. Skipping.');

            return 0;
        }

        $year = (int) ($this->option('year') ?: (int) date('Y') - 1);
        $periodEnd = Carbon::create($year, 12, 31)->toDateString();
        $periodStart = Carbon::create($year, 1, 1)->toDateString();

        if (DB::table('acc_journal_entries')->where('reference_type', 'year_close')->where('reference_id', $year)->exists()) {
            $this->warn("Year {$year} is already closed. Nothing to do.");

            return 0;
        }

        // Net every income/expense account over the year. Accounts with a negative
        // balance (an income account in debit, e.g. sales returns, or an expense
        // account in credit) must be closed too, or the closing entry does not
        // zero the P&L.
        $rows = DB::table('acc_journal_entry_lines as l')
            ->join('acc_journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
            ->join('acc_chart_of_accounts as c', 'c.id', '=', 'l.coa_id')
            ->where('j.status', 'posted')
            ->whereBetween('j.date', [$periodStart, $periodEnd])
            ->whereIn('c.type', ['income', 'expense'])
            ->groupBy('c.id', 'c.type')
            ->select('c.id as coa_id', 'c.type', DB::raw('SUM(l.debit) - SUM(l.credit) as net_debit'))
            ->get()
            ->filter(fn ($r) => abs(round((float) $r->net_debit, 2)) > 0.001);

        if ($rows->isEmpty()) {
            $this->info("No P&L activity for {$year}. Nothing to close.");

            return 0;
        }

        // Closing line per account is the opposite of its net balance; the plug to
        // retained earnings is what makes the entry balance (credit = profit).
        $lines = [];
        $debit = 0.0;
        $credit = 0.0;
        foreach ($rows as $r) {
            $net = round((float) $r->net_debit, 2);
            $line = ['coa_id' => (int) $r->coa_id, 'debit' => max(-$net, 0), 'credit' => max($net, 0),
                'memo' => $r->type === 'income' ? 'Close income' : 'Close expense'];
            $debit += $line['debit'];
            $credit += $line['credit'];
            $lines[] = $line;
        }
        $net = round($debit - $credit, 2); // > 0: profit (income closed by debits)

        $retainedCode = Config::get('accounting_v2.codes.retained_earnings', '3100');

        DB::transaction(function () use ($lines, $net, $retainedCode, $year, $periodEnd) {
            $retainedId = DB::table('acc_chart_of_accounts')->where('code', $retainedCode)->value('id')
                ?? DB::table('acc_chart_of_accounts')->insertGetId([
                    'account_id' => null, 'code' => $retainedCode, 'name' => 'Retained Earnings', 'type' => 'equity',
                    'parent_id' => null, 'level' => 0, 'is_active' => true, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
                ]);
            if ($net != 0.0) {
                $lines[] = ['coa_id' => (int) $retainedId, 'debit' => max(-$net, 0), 'credit' => max($net, 0),
                    'memo' => $net >= 0 ? 'Transfer net profit' : 'Transfer net loss'];
            }

            // postEntry asserts debit = credit and valid accounts, inside this transaction.
            \App\Services\AccountingV2\AccountingHelper::postEntry([
                'journal' => ['date' => $periodEnd, 'description' => "Year-end closing {$year}",
                    'reference_type' => 'year_close', 'reference_id' => $year],
                'lines' => $lines,
            ]);
        });

        $this->info("Year {$year} closed with net ".number_format($net, 2));

        return 0;
    }
}
