<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Read-only integrity reconciliation for Phase 10 verification.
 * Reports (never fixes) discrepancies across stock, journals, ledgers,
 * payroll, WIP, pharmacy, and production. Exit code 1 when any check fails.
 */
final class IntegrityCheckCommand extends Command
{
    protected $signature = 'bikrify:integrity-check {--tenant= : Check one tenant id only} {--json : Output JSON}';
    protected $description = 'Reconcile stock balances, journals, ledgers, payroll, WIP and pharmacy data (read-only).';

    public function handle(): int
    {
        $tenantFilter = $this->option('tenant') ? (int) $this->option('tenant') : null;
        $checks = [];

        $add = function (string $name, int $failures, string $detail = '') use (&$checks): void {
            $checks[] = ['check' => $name, 'failures' => $failures, 'detail' => $detail, 'status' => $failures === 0 ? 'pass' : 'FAIL'];
        };

        $t = $tenantFilter ? ' AND tenant_id = '.$tenantFilter : '';

        // 1. Stock balances equal movement sums.
        $mismatch = (int) DB::selectOne("
            SELECT COUNT(*) AS c FROM (
                SELECT sb.tenant_id, sb.branch_id, sb.warehouse_id, sb.product_id, sb.variant_id, sb.batch_id,
                       sb.quantity AS bal,
                       COALESCE((SELECT SUM(CASE WHEN sm.movement_type IN ('opening','purchase_in','return_in','production_in','production_return','transfer_in','adjustment_in','count_in') THEN sm.quantity ELSE -sm.quantity END)
                                 FROM stock_movements sm
                                 WHERE sm.tenant_id = sb.tenant_id AND sm.branch_id = sb.branch_id AND sm.warehouse_id = sb.warehouse_id
                                   AND sm.product_id = sb.product_id AND sm.variant_id = sb.variant_id AND sm.batch_id = sb.batch_id), 0) AS moved
                FROM stock_balances sb WHERE 1=1 {$t}
            ) x WHERE ABS(x.bal - x.moved) > 0.0001
        ")->c;
        $add('stock_balances_match_movements', $mismatch);

        // 2. No negative stock balances (negative stock is only ever recorded transparently via movements; balances must still reconcile).
        $neg = (int) DB::selectOne("SELECT COUNT(*) AS c FROM stock_balances WHERE quantity < -0.0001 {$t}")->c;
        $add('no_negative_stock_balances', $neg);

        // 3. Every posted journal balances.
        $unbalanced = (int) DB::selectOne("
            SELECT COUNT(*) AS c FROM (
                SELECT journal_entry_id FROM journal_lines jl JOIN journal_entries je ON je.id = jl.journal_entry_id
                WHERE je.status IN ('posted','reversed') {$t}
                GROUP BY journal_entry_id HAVING ABS(SUM(debit) - SUM(credit)) > 0.005
            ) x
        ")->c;
        $add('posted_journals_balanced', $unbalanced);

        // 4. No duplicate journal references per tenant.
        $dupJ = (int) DB::selectOne("SELECT COUNT(*) AS c FROM (SELECT tenant_id, reference, COUNT(*) n FROM journal_entries WHERE 1=1 {$t} GROUP BY tenant_id, reference HAVING n > 1) x")->c;
        $add('no_duplicate_journal_references', $dupJ);

        // 5. No duplicate sale / purchase / production references per tenant.
        $dupS = (int) DB::selectOne("SELECT COUNT(*) AS c FROM (SELECT tenant_id, invoice_no, COUNT(*) n FROM sales WHERE 1=1 {$t} GROUP BY tenant_id, invoice_no HAVING n > 1) x")->c;
        $add('no_duplicate_sale_references', $dupS);
        $dupP = (int) DB::selectOne("SELECT COUNT(*) AS c FROM (SELECT tenant_id, reference, COUNT(*) n FROM purchases WHERE 1=1 {$t} GROUP BY tenant_id, reference HAVING n > 1) x")->c;
        $add('no_duplicate_purchase_references', $dupP);

        // 6. Orphans: stock movements whose product belongs to another tenant.
        $orphan = (int) DB::selectOne("
            SELECT COUNT(*) AS c FROM stock_movements sm JOIN products p ON p.id = sm.product_id
            WHERE sm.tenant_id <> p.tenant_id {$t}
        ")->c;
        $add('no_cross_tenant_stock_movements', $orphan);

        // 7. Sale items without a sale; journal lines without an entry.
        $orphanItems = (int) DB::selectOne("SELECT COUNT(*) AS c FROM sale_items si LEFT JOIN sales s ON s.id = si.sale_id WHERE s.id IS NULL")->c;
        $add('no_orphan_sale_items', $orphanItems);
        $orphanLines = (int) DB::selectOne("SELECT COUNT(*) AS c FROM journal_lines jl LEFT JOIN journal_entries je ON je.id = jl.journal_entry_id WHERE je.id IS NULL")->c;
        $add('no_orphan_journal_lines', $orphanLines);

        // 8. Branch/warehouse tenant mismatch on tenant-scoped records.
        $branchMismatch = (int) DB::selectOne("
            SELECT COUNT(*) AS c FROM sales s JOIN branches b ON b.id = s.branch_id WHERE s.tenant_id <> b.tenant_id {$t}
        ")->c;
        $add('no_branch_tenant_mismatch_sales', $branchMismatch);

        // 9. Prescription dispensing never exceeds prescribed quantity.
        $over = (int) DB::selectOne("
            SELECT COUNT(*) AS c FROM prescription_items pi
            WHERE pi.quantity_dispensed > pi.quantity_prescribed + 0.0001
        ")->c;
        $add('no_over_dispensing', $over);

        // 10. Production: produced quantity equals good + recovered completions (uncorrected).
        $prodMismatch = (int) DB::selectOne("
            SELECT COUNT(*) AS c FROM production_orders po
            WHERE ABS(po.produced_quantity - COALESCE((SELECT SUM(quantity_good) FROM production_completions pc WHERE pc.production_order_id = po.id AND pc.is_corrected = 0), 0)) > 0.0001
            AND po.status NOT IN ('draft','cancelled') {$t}
        ")->c;
        $add('production_produced_matches_completions', $prodMismatch);

        // 11. Payroll: recovered advances never exceed the advance amount.
        $advOver = (int) DB::selectOne("
            SELECT COUNT(*) AS c FROM salary_advances sa
            WHERE sa.recovered_amount > sa.amount + 0.005
        ")->c;
        $add('no_advance_over_recovery', $advOver);

        // 12. Rework recoveries never exceed rejected quantities (cumulative).
        $reworkOver = (int) DB::selectOne("
            SELECT COUNT(*) AS c FROM (
                SELECT pc.id, pc.quantity_rejected AS rejected,
                       COALESCE((SELECT SUM(ro.quantity) FROM rework_orders ro WHERE ro.production_completion_id = pc.id AND ro.status = 'completed'), 0) AS recovered
                FROM production_completions pc WHERE pc.quantity_rejected > 0
            ) x WHERE x.recovered > x.rejected + 0.0001
        ")->c;
        $add('no_rework_over_recovery', $reworkOver);

        $failed = array_sum(array_column($checks, 'failures'));
        if ($this->option('json')) {
            $this->line(json_encode(['failed' => $failed, 'checks' => $checks], JSON_PRETTY_PRINT));
        } else {
            $this->table(['Check', 'Failures', 'Status'], array_map(fn ($c) => [$c['check'], $c['failures'], $c['status']], $checks));
            $this->line($failed === 0 ? 'All integrity checks passed.' : "INTEGRITY FAILURES: {$failed}");
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
