<?php

declare(strict_types=1);

namespace App\Modules\Accounting\UI\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Application\Ports\AccountingPostingInterface;
use App\Modules\Accounting\Infrastructure\Persistence\Services\MonthlyAccountingReport;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class AccountingController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('accounting.entries.view');
        $from = $request->string('from')->toString() ?: now()->startOfMonth()->toDateString();
        $to = $request->string('to')->toString() ?: now()->endOfMonth()->toDateString();
        $trialBalance = DB::table('accounting_accounts as a')->leftJoin('accounting_journal_lines as l', 'l.account_id', '=', 'a.id')
            ->leftJoin('accounting_journal_entries as e', function ($join) use ($from, $to): void {
                $join->on('e.id', '=', 'l.entry_id')->where('e.status', 'posted')->whereBetween('e.entry_date', [$from, $to]);
            })->groupBy('a.id', 'a.code', 'a.name', 'a.type')->orderBy('a.code')
            ->get(['a.id', 'a.code', 'a.name', 'a.type', DB::raw('COALESCE(SUM(CASE WHEN e.id IS NOT NULL THEN l.debit ELSE 0 END),0) as debit'), DB::raw('COALESCE(SUM(CASE WHEN e.id IS NOT NULL THEN l.credit ELSE 0 END),0) as credit')]);
        $totalDebit = $trialBalance->sum(fn ($row): float => (float) $row->debit);
        $totalCredit = $trialBalance->sum(fn ($row): float => (float) $row->credit);
        $revenue = $trialBalance->where('type', 'revenue')->sum(fn ($row): float => (float) $row->credit - (float) $row->debit);
        $expenses = $trialBalance->where('type', 'expense')->sum(fn ($row): float => (float) $row->debit - (float) $row->credit);
        $assets = $trialBalance->where('type', 'asset')->sum(fn ($row): float => (float) $row->debit - (float) $row->credit);
        $liabilities = $trialBalance->where('type', 'liability')->sum(fn ($row): float => (float) $row->credit - (float) $row->debit);
        $equity = $trialBalance->where('type', 'equity')->sum(fn ($row): float => (float) $row->credit - (float) $row->debit);
        return Inertia::render('Accounting/Index', [
            'filters' => compact('from', 'to'),
            'accounts' => DB::table('accounting_accounts')->orderBy('code')->get(),
            'periods' => DB::table('accounting_periods')->orderByDesc('year')->orderByDesc('month')->get(),
            'entries' => DB::table('accounting_journal_entries as e')
                ->select('e.*')
                ->selectSub(DB::table('accounting_journal_entries as r')
                    ->selectRaw('MIN(r.number)')->where('r.source_type', 'manual_reversal')
                    ->where('r.status', 'posted')->whereColumn('r.source_id', 'e.id'), 'reversal_number')
                ->whereBetween('e.entry_date', [$from, $to])->orderByDesc('e.entry_date')->orderByDesc('e.id')->get(),
            'canManageAccounts' => Gate::allows('accounting.accounts.manage'),
            'canManagePeriods' => Gate::allows('accounting.periods.manage'),
            'canPostEntries' => Gate::allows('accounting.entries.create'),
            'trialBalance' => $trialBalance,
            'statements' => [
                'debits' => number_format($totalDebit, 2, '.', ''), 'credits' => number_format($totalCredit, 2, '.', ''),
                'difference' => number_format($totalDebit - $totalCredit, 2, '.', ''),
                'revenue' => number_format($revenue, 2, '.', ''), 'expenses' => number_format($expenses, 2, '.', ''),
                'profit' => number_format($revenue - $expenses, 2, '.', ''), 'assets' => number_format($assets, 2, '.', ''),
                'liabilities' => number_format($liabilities, 2, '.', ''), 'equity' => number_format($equity, 2, '.', ''),
                'equation_difference' => number_format($assets - ($liabilities + $equity + $revenue - $expenses), 2, '.', ''),
            ],
        ]);
    }

    public function account(Request $request): RedirectResponse
    {
        Gate::authorize('accounting.accounts.manage');
        $data = $this->accountData($request);
        DB::transaction(function () use ($data): void {
            $this->validateParent($data['parent_id']);
            DB::table('accounting_accounts')->insert([...$data, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }, 5);
        return back()->with('success', 'Cuenta contable creada.');
    }

    public function updateAccount(Request $request, int $accountId): RedirectResponse
    {
        Gate::authorize('accounting.accounts.manage');
        $data = $this->accountData($request, $accountId);

        DB::transaction(function () use ($data, $accountId): void {
            $account = DB::table('accounting_accounts')->where('id', $accountId)->lockForUpdate()->first();
            abort_if($account === null, 404);

            if ((int) $account->parent_id !== (int) $data['parent_id']) {
                $this->validateParent($data['parent_id'], $accountId);
            }

            if ($account->type !== $data['type'] &&
                ($this->hasOperationalAccountLinks($accountId) ||
                    DB::table('accounting_journal_lines')->where('account_id', $accountId)->exists() ||
                    DB::table('accounting_accounts')->where('parent_id', $accountId)->exists())) {
                throw ValidationException::withMessages(['type' => 'El tipo de una cuenta usada o con subcuentas debe conservarse.']);
            }

            if (! $data['accepts_entries'] && $this->hasOperationalAccountLinks($accountId)) {
                throw ValidationException::withMessages(['accepts_entries' => 'La cuenta está configurada para operaciones del ERP.']);
            }

            DB::table('accounting_accounts')->where('id', $accountId)->update([...$data, 'updated_at' => now()]);
        }, 5);

        return back()->with('success', 'Cuenta contable actualizada.');
    }

    public function toggleAccount(Request $request, int $accountId): RedirectResponse
    {
        Gate::authorize('accounting.accounts.manage');
        $request->validate(['active' => ['required', 'boolean']]);
        $active = $request->boolean('active');

        DB::transaction(function () use ($accountId, $active): void {
            $account = DB::table('accounting_accounts')->where('id', $accountId)->lockForUpdate()->first();
            abort_if($account === null, 404);
            if ($active) {
                $this->validateParent($account->parent_id === null ? null : (int) $account->parent_id, $accountId);
            } elseif ($this->hasOperationalAccountLinks($accountId) ||
                DB::table('accounting_accounts')->where('parent_id', $accountId)->where('active', true)->exists()) {
                throw ValidationException::withMessages(['active' => 'La cuenta tiene subcuentas activas o está vinculada a operaciones del ERP.']);
            }

            DB::table('accounting_accounts')->where('id', $accountId)->update(['active' => $active, 'updated_at' => now()]);
        }, 5);

        return back()->with('success', $active ? 'Cuenta contable activada.' : 'Cuenta contable desactivada.');
    }

    private function accountData(Request $request, ?int $accountId = null): array
    {
        $code = Rule::unique('accounting_accounts', 'code');
        if ($accountId !== null) {
            $code->ignore($accountId);
        }
        $data = $request->validate([
            'code' => ['required', 'string', 'max:30', $code],
            'name' => ['required', 'string', 'max:150'],
            'type' => ['required', Rule::in(['asset', 'liability', 'equity', 'revenue', 'expense'])],
            'parent_id' => ['nullable', 'integer'],
            'accepts_entries' => ['required', 'boolean'],
        ]);
        $data['parent_id'] = isset($data['parent_id']) ? (int) $data['parent_id'] : null;

        return $data;
    }

    private function validateParent(?int $parentId, ?int $accountId = null): void
    {
        $visited = $accountId === null ? [] : [$accountId => true];
        while ($parentId !== null) {
            if (isset($visited[$parentId])) {
                throw ValidationException::withMessages(['parent_id' => 'Selecciona una cuenta superior que no forme un ciclo.']);
            }
            $visited[$parentId] = true;
            $parent = DB::table('accounting_accounts')->where('id', $parentId)->lockForUpdate()->first();
            if ($parent === null || ! $parent->active) {
                throw ValidationException::withMessages(['parent_id' => 'Selecciona una cuenta superior activa.']);
            }
            $parentId = $parent->parent_id === null ? null : (int) $parent->parent_id;
        }
    }

    private function hasOperationalAccountLinks(int $accountId): bool
    {
        return DB::table('accounting_settings')->where('account_id', $accountId)->exists()
            || DB::table('accounting_treasury_accounts')->where('accounting_account_id', $accountId)->where('active', true)->exists()
            || DB::table('accounting_expenses')->where('expense_account_id', $accountId)->exists()
            || DB::table('accounting_loans')->where('liability_account_id', $accountId)
                ->orWhere('interest_expense_account_id', $accountId)->exists();
    }

    public function period(Request $request): RedirectResponse
    {
        Gate::authorize('accounting.periods.manage');
        $data = $request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:2200'], 'month' => ['required', 'integer', 'between:1,12'],
            'starts_on' => ['required', 'date_format:Y-m-d'], 'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
        ]);
        $start = CarbonImmutable::create((int) $data['year'], (int) $data['month'], 1);
        if ($data['starts_on'] !== $start->toDateString() || $data['ends_on'] !== $start->endOfMonth()->toDateString()) {
            throw ValidationException::withMessages(['month' => 'Indica el primer y último día del mes seleccionado.']);
        }
        $exists = DB::table('accounting_periods')->where('year', $data['year'])->where('month', $data['month'])->exists();
        if ($exists) {
            throw ValidationException::withMessages(['month' => 'El período ya existe.']);
        }
        DB::table('accounting_periods')->insert([...$data, 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        return back()->with('success', 'Período contable abierto.');
    }

    public function closePeriod(Request $request, int $periodId, MonthlyAccountingReport $reports): RedirectResponse
    {
        Gate::authorize('accounting.periods.manage');

        DB::transaction(function () use ($request, $periodId, $reports): void {
            $period = DB::table('accounting_periods')->where('id', $periodId)->lockForUpdate()->first();
            abort_if($period === null, 404);
            if ($period->status === 'closed') {
                return;
            }

            $start = CarbonImmutable::create((int) $period->year, (int) $period->month, 1, 0, 0, 0, 'America/Tegucigalpa');
            $end = $start->endOfMonth()->toDateString();
            if ($period->starts_on !== $start->toDateString() || $period->ends_on !== $end) {
                throw ValidationException::withMessages(['period' => 'El período debe abarcar exactamente el mes que se va a cerrar.']);
            }
            if ($end >= CarbonImmutable::today('America/Tegucigalpa')->toDateString()) {
                throw ValidationException::withMessages(['period' => 'El mes debe haber terminado antes de guardar su cierre.']);
            }

            $overlap = DB::table('accounting_periods')->where('id', '<>', $periodId)
                ->where('starts_on', '<=', $end)->where('ends_on', '>=', $start->toDateString())->exists();
            if ($overlap) {
                throw ValidationException::withMessages(['period' => 'Revisa los períodos con fechas superpuestas antes de cerrar el mes.']);
            }

            $now = now();
            DB::table('accounting_monthly_closures')->insert([
                'period_id' => $periodId,
                'report' => json_encode($reports->month($start->toDateString(), $end), JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('accounting_periods')->where('id', $periodId)->update([
                'status' => 'closed', 'closed_by' => $request->user()->getAuthIdentifier(), 'closed_at' => $now, 'updated_at' => $now,
            ]);
        }, 5);

        return back()->with('success', 'Período cerrado y resumen mensual guardado.');
    }

    public function journal(Request $request, AccountingPostingInterface $posting): RedirectResponse
    {
        Gate::authorize('accounting.entries.create');
        $data = $request->validate([
            'entry_date' => ['required', 'date_format:Y-m-d'], 'description' => ['required', 'string', 'max:250'],
            'reference' => ['nullable', 'string', 'max:100'], 'lines' => ['required', 'array', 'min:2', 'max:100'],
            'lines.*.account_id' => ['required', 'integer', 'exists:accounting_accounts,id'],
            'lines.*.description' => ['nullable', 'string', 'max:250'],
            'lines.*.debit' => ['required', 'numeric', 'min:0'], 'lines.*.credit' => ['required', 'numeric', 'min:0'],
        ]);
        try {
            $posting->post([...$data, 'source_type' => 'manual'], $data['lines'], (int) $request->user()->getAuthIdentifier());
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['entry' => $exception->getMessage()]);
        }
        return back()->with('success', 'Asiento contable publicado.');
    }

    public function reverseJournal(Request $request, int $entryId, AccountingPostingInterface $posting): RedirectResponse
    {
        Gate::authorize('accounting.entries.create');
        $data = $request->validate([
            'entry_date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'max:180'],
        ]);

        try {
            DB::transaction(function () use ($request, $entryId, $posting, $data): void {
                $entry = DB::table('accounting_journal_entries')->where('id', $entryId)->lockForUpdate()->first();
                abort_if($entry === null, 404);
                if ($entry->status !== 'posted' || $entry->source_type !== 'manual') {
                    throw new DomainException('Solo se puede revertir un asiento manual publicado.');
                }
                if ($data['entry_date'] < substr((string) $entry->entry_date, 0, 10)) {
                    throw new DomainException('La fecha de reversión debe ser igual o posterior al asiento original.');
                }
                if (DB::table('accounting_journal_entries')->where('source_type', 'manual_reversal')->where('source_id', $entryId)->exists()) {
                    throw new DomainException('El asiento ya tiene una reversión.');
                }

                $lines = DB::table('accounting_journal_lines')->where('entry_id', $entryId)->orderBy('line_number')->get()
                    ->map(fn ($line): array => [
                        'account_id' => $line->account_id,
                        'description' => $line->description,
                        'debit' => $line->credit,
                        'credit' => $line->debit,
                    ])->all();
                $posting->post([
                    'entry_date' => $data['entry_date'],
                    'description' => "Reversión de {$entry->number}. ".$data['reason'],
                    'reference' => $entry->number,
                    'source_type' => 'manual_reversal',
                    'source_id' => $entryId,
                ], $lines, (int) $request->user()->getAuthIdentifier());
            }, 5);
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['reversal' => $exception->getMessage()]);
        }

        return back()->with('success', 'Asiento de reversión publicado.');
    }
}
