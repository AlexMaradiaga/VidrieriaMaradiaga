<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Infrastructure\Persistence\Services;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class MonthlyAccountingReport
{
    public const ROWS = [
        'purchases' => 'Total compras a proveedores',
        'operating' => 'Total gastos operativos',
        'financial' => 'Total gastos financieros',
        'investment' => 'Inversión',
        'expenses' => 'Total gastos',
        'sales' => 'Total ventas',
        'receipts' => 'Ingresos por ventas',
        'outflows' => 'Total egresos',
        'profit' => 'Utilidad',
        'expense_percent' => 'Porcentaje de gastos',
        'profit_percent' => 'Porcentaje de utilidad/negativo',
    ];

    public function month(string $start, string $end): array
    {
        $expenses = $this->dated('accounting_expenses', 'expense_date', $start, $end)->where('status', 'posted');
        $groups = (clone $expenses)->groupBy('report_group')->selectRaw('report_group, SUM(total) as amount')->pluck('amount', 'report_group');

        $categories = (clone $expenses)->groupBy('category', 'branch', 'report_group')
            ->selectRaw("category, branch, report_group, SUM(CASE WHEN exempt_amount IS NULL AND tax = 0 THEN 0 WHEN exempt_amount IS NULL THEN subtotal ELSE subtotal - exempt_amount END) as taxable,
                SUM(tax) as tax, SUM(CASE WHEN exempt_amount IS NULL AND tax = 0 THEN subtotal ELSE COALESCE(exempt_amount, 0) END) as exempt,
                SUM(total) as total")
            ->orderBy('category')->orderBy('branch')->get()->map(fn ($row) => [
                'category' => $row->category,
                'branch' => $row->branch,
                'group' => $row->report_group,
                'taxable' => (string) $this->money($row->taxable),
                'tax' => (string) $this->money($row->tax),
                'exempt' => (string) $this->money($row->exempt),
                'total' => (string) $this->money($row->total),
            ])->all();

        $purchases = $this->money($this->dated('purchasing_documents', 'document_date', $start, $end)->where('status', 'posted')->sum('total'));
        $sales = $this->money($this->dated('sales_documents', 'document_date', $start, $end)->where('status', 'posted')->sum('total'));
        $receipts = $this->payments('sales_payments', 'sales_documents', 'sale_id', $start, $end);
        $purchasePayments = $this->payments('purchasing_payments', 'purchasing_documents', 'purchase_id', $start, $end);
        $expensePayments = $this->payments('accounting_expense_payments', 'accounting_expenses', 'expense_id', $start, $end);
        // Later payments have dated rows. The difference is the amount paid when recording the expense.
        $laterPayments = DB::table('accounting_expense_payments')->groupBy('expense_id')
            ->selectRaw('expense_id, CAST(SUM(amount) AS decimal(18,2)) as amount');
        $initialPaid = $this->money((clone $expenses)
            ->leftJoinSub($laterPayments, 'payments', 'payments.expense_id', '=', 'accounting_expenses.id')
            ->selectRaw('COALESCE(SUM(paid_amount - COALESCE(payments.amount, 0)), 0) as amount')->value('amount'));
        $loanPayments = $this->money($this->dated('accounting_loan_payments', 'payment_date', $start, $end)->sum('total'));
        $operating = $this->money($groups->get('operating', 0));
        $financial = $loanPayments->plus($this->money($groups->get('financial', 0)));
        $investment = $this->money($groups->get('investment', 0));
        $outflows = $purchasePayments->plus($expensePayments)->plus($initialPaid)->plus($loanPayments);

        $amounts = [
            'purchases' => (string) $purchases,
            'operating' => (string) $operating,
            'financial' => (string) $financial,
            'investment' => (string) $investment,
            'expenses' => (string) $purchases->plus($operating)->plus($financial)->plus($investment),
            'sales' => (string) $sales,
            'receipts' => (string) $receipts,
            'outflows' => (string) $outflows,
            'profit' => (string) $receipts->minus($outflows),
        ];

        return [
            'amounts' => $this->withPercentages($amounts),
            'categories' => $categories,
            'hasActivity' => $categories !== [] || ! $sales->isZero() || ! $purchases->isZero() || ! $receipts->isZero() || ! $outflows->isZero(),
        ];
    }

    public function withPercentages(array $amounts): array
    {
        $receipts = $this->money($amounts['receipts']);

        return [...$amounts,
            'expense_percent' => $this->percent($this->money($amounts['outflows']), $receipts),
            'profit_percent' => $this->percent($this->money($amounts['profit']), $receipts),
        ];
    }

    public function annual(array $months): array
    {
        $totals = array_fill_keys(array_slice(array_keys(self::ROWS), 0, 9), '0.00');
        $count = 0;
        foreach ($months as $month) {
            if (! $month['hasActivity'] && ! $month['finalized']) {
                continue;
            }
            $count++;
            foreach ($totals as $key => $amount) {
                $totals[$key] = (string) $this->money($amount)->plus($month['amounts'][$key]);
            }
        }

        $average = array_map(
            fn (string $amount): ?string => $count ? (string) $this->money($amount)->dividedBy($count, 2, RoundingMode::HALF_UP) : null,
            $totals,
        );

        $totals = $this->withPercentages($totals);

        return [
            'totals' => $totals,
            'average' => [...$average, 'expense_percent' => $totals['expense_percent'], 'profit_percent' => $totals['profit_percent']],
            'monthsCount' => $count,
        ];
    }

    private function dated(string $table, string $field, string $start, string $end): Builder
    {
        return DB::table($table)->whereBetween($field, [$start, $end]);
    }

    private function payments(string $table, string $document, string $key, string $start, string $end): BigDecimal
    {
        $amount = $this->dated($table.' as p', 'p.payment_date', $start, $end)
            ->join($document.' as d', 'd.id', '=', 'p.'.$key)->where('d.status', 'posted')->sum('p.amount');

        return $this->money($amount);
    }

    private function money(mixed $amount): BigDecimal
    {
        return BigDecimal::of((string) $amount)->toScale(2, RoundingMode::HALF_UP);
    }

    private function percent(BigDecimal $amount, BigDecimal $receipts): ?string
    {
        return $receipts->isZero() ? null : (string) $amount->multipliedBy(100)->dividedBy($receipts, 2, RoundingMode::HALF_UP);
    }
}
