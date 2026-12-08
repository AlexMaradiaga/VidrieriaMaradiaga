<?php

declare(strict_types=1);

namespace App\Modules\Accounting\UI\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Domain\OperationalExpense;
use App\Modules\Accounting\Infrastructure\Persistence\Services\MonthlyAccountingReport;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

final class MonthlyAccountingController extends Controller
{
    public function index(Request $request, MonthlyAccountingReport $reports): Response
    {
        $canViewAnnual = Gate::allows('accounting.reports.view');
        $canViewExpenses = Gate::allows('accounting.expenses.view');
        abort_unless($canViewAnnual || $canViewExpenses, 403);
        $canManagePeriods = $canViewAnnual && Gate::allows('accounting.periods.manage');
        $filters = $request->validate([
            'year' => ['nullable', 'integer', 'between:2000,2200'],
            'month' => ['nullable', 'integer', 'between:1,12'],
        ]);
        $today = CarbonImmutable::today('America/Tegucigalpa');
        $year = (int) ($filters['year'] ?? $today->year);
        $selectedMonth = (int) ($filters['month'] ?? $today->month);

        $periods = DB::table('accounting_periods as p')->leftJoin('accounting_monthly_closures as c', 'c.period_id', '=', 'p.id')
            ->where('p.year', $year)->get(['p.id', 'p.month', 'p.status', 'p.starts_on', 'p.ends_on', 'p.closed_at', 'c.report'])
            ->keyBy('month');
        $months = [];
        foreach ($canViewAnnual ? range(1, 12) : [$selectedMonth] as $month) {
            $period = $periods->get($month);
            $start = $today->setDate($year, $month, 1);
            $end = $start->endOfMonth();
            $snapshot = $period?->report;
            $report = $snapshot === null
                ? $reports->month($start->toDateString(), $end->toDateString())
                : json_decode($snapshot, true, 512, JSON_THROW_ON_ERROR);

            $months[$month] = [
                ...($canViewAnnual ? $report : ['categories' => $report['categories']]),
                'finalized' => $snapshot !== null,
                'status' => $period?->status,
                'closedAt' => $period?->closed_at,
                'closablePeriodId' => $canManagePeriods
                    && $period?->status === 'open' && $end->toDateString() < $today->toDateString()
                    && $period->starts_on === $start->toDateString() && $period->ends_on === $end->toDateString()
                    ? $period->id : null,
            ];
        }

        return Inertia::render('Accounting/MonthlyClose', [
            'year' => $year,
            'selectedMonth' => $selectedMonth,
            'months' => $months,
            'annual' => $canViewAnnual ? $reports->annual($months) : null,
            'rows' => $canViewAnnual ? MonthlyAccountingReport::ROWS : [],
            'branches' => OperationalExpense::BRANCHES,
            'categories' => OperationalExpense::CATEGORIES,
            'canManagePeriods' => $canManagePeriods,
            'canViewExpenses' => $canViewExpenses,
        ]);
    }
}
