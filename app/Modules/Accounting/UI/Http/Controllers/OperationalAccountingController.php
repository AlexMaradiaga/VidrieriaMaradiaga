<?php

declare(strict_types=1);

namespace App\Modules\Accounting\UI\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Application\Ports\AccountingPostingInterface;
use App\Modules\Accounting\Domain\OperationalExpense;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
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

final class OperationalAccountingController extends Controller
{
    public function treasury(): Response
    {
        Gate::authorize('accounting.treasury.view');
        return Inertia::render('Accounting/Treasury', [
            'canManage' => Gate::allows('accounting.treasury.manage'),
            'accounts' => DB::table('accounting_treasury_accounts as t')->join('accounting_accounts as a', 'a.id', '=', 't.accounting_account_id')
                ->leftJoin('accounting_journal_lines as l', 'l.account_id', '=', 'a.id')
                ->leftJoin('accounting_journal_entries as e', function ($join): void { $join->on('e.id', '=', 'l.entry_id')->where('e.status', 'posted'); })
                ->groupBy('t.id', 't.code', 't.name', 't.type', 't.bank_name', 't.account_number', 't.accounting_account_id', 't.active', 'a.code', 'a.name')
                ->orderBy('t.name')->get(['t.id', 't.code', 't.name', 't.type', 't.bank_name', 't.account_number', 't.accounting_account_id', 't.active',
                    'a.code as ledger_code', 'a.name as ledger_name', DB::raw('COALESCE(SUM(CASE WHEN e.id IS NOT NULL THEN l.debit-l.credit ELSE 0 END),0) as balance')]),
            'ledgerAccounts' => DB::table('accounting_accounts')->where('type', 'asset')->where('active', true)->where('accepts_entries', true)->orderBy('code')->get(['id', 'code', 'name']),
        ]);
    }

    public function storeTreasury(Request $request): RedirectResponse
    {
        Gate::authorize('accounting.treasury.manage');
        $data = $this->treasuryData($request);
        DB::transaction(function () use ($data): void {
            $this->validateTreasuryLedger($data['accounting_account_id']);
            DB::table('accounting_treasury_accounts')->insert([...$data, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }, 5);

        return back()->with('success', 'Caja o cuenta bancaria creada.');
    }

    public function updateTreasury(Request $request, int $treasuryId): RedirectResponse
    {
        Gate::authorize('accounting.treasury.manage');
        $data = $this->treasuryData($request, $treasuryId);

        DB::transaction(function () use ($data, $treasuryId): void {
            $treasury = DB::table('accounting_treasury_accounts')->where('id', $treasuryId)->lockForUpdate()->first();
            abort_if($treasury === null, 404);
            $oldLedger = (int) $treasury->accounting_account_id;
            $ledgerChanged = $oldLedger !== $data['accounting_account_id'];

            if ($ledgerChanged || $treasury->type !== $data['type']) {
                DB::table('accounting_accounts')->where('id', $oldLedger)->lockForUpdate()->first();
                if (DB::table('accounting_journal_lines')->where('account_id', $oldLedger)->exists()
                    || $this->treasuryHasOperations($treasuryId)) {
                    throw ValidationException::withMessages(['accounting_account_id' => 'El tipo y la cuenta contable deben conservarse cuando existe historial. Registra una nueva cuenta para la configuración correcta.']);
                }
            }

            if ($ledgerChanged) {
                $this->validateTreasuryLedger($data['accounting_account_id']);
            }

            DB::table('accounting_treasury_accounts')->where('id', $treasuryId)->update([...$data, 'updated_at' => now()]);
        }, 5);

        return back()->with('success', 'Cuenta de tesorería actualizada.');
    }

    public function toggleTreasury(Request $request, int $treasuryId): RedirectResponse
    {
        Gate::authorize('accounting.treasury.manage');
        $request->validate(['active' => ['required', 'boolean']]);
        $active = $request->boolean('active');

        DB::transaction(function () use ($active, $treasuryId): void {
            $treasury = DB::table('accounting_treasury_accounts')->where('id', $treasuryId)->lockForUpdate()->first();
            abort_if($treasury === null, 404);
            if ((bool) $treasury->active === $active) {
                return;
            }

            $ledgerId = (int) $treasury->accounting_account_id;
            if ($active) {
                $this->validateTreasuryLedger($ledgerId);
            } else {
                DB::table('accounting_accounts')->where('id', $ledgerId)->lockForUpdate()->first();
                $balance = DB::table('accounting_journal_lines as l')
                    ->join('accounting_journal_entries as e', 'e.id', '=', 'l.entry_id')
                    ->where('l.account_id', $ledgerId)->where('e.status', 'posted')
                    ->selectRaw('COALESCE(SUM(l.debit - l.credit), 0) as balance')->first()->balance;
                if (! BigDecimal::of((string) $balance)->isZero()) {
                    throw ValidationException::withMessages(['active' => 'La cuenta de tesorería tiene saldo contable. Revisa sus movimientos antes de desactivarla.']);
                }
            }

            DB::table('accounting_treasury_accounts')->where('id', $treasuryId)->update(['active' => $active, 'updated_at' => now()]);
        }, 5);

        return back()->with('success', $active ? 'Cuenta de tesorería activada.' : 'Cuenta de tesorería desactivada.');
    }

    private function treasuryData(Request $request, ?int $treasuryId = null): array
    {
        $code = Rule::unique('accounting_treasury_accounts', 'code');
        $ledger = Rule::unique('accounting_treasury_accounts', 'accounting_account_id');
        if ($treasuryId !== null) {
            $code->ignore($treasuryId);
            $ledger->ignore($treasuryId);
        }
        $data = $request->validate([
            'code' => ['required', 'string', 'max:30', $code],
            'name' => ['required', 'string', 'max:150'],
            'type' => ['required', Rule::in(['cash', 'bank', 'wallet'])],
            'accounting_account_id' => ['required', 'integer', $ledger],
            'bank_name' => ['nullable', 'string', 'max:120'],
            'account_number' => ['nullable', 'string', 'max:80'],
        ]);
        $data['accounting_account_id'] = (int) $data['accounting_account_id'];

        return $data;
    }

    private function validateTreasuryLedger(int $ledgerId): void
    {
        $account = DB::table('accounting_accounts')->where('id', $ledgerId)->lockForUpdate()->first();
        if ($account === null || $account->type !== 'asset' || ! $account->active || ! $account->accepts_entries) {
            throw ValidationException::withMessages(['accounting_account_id' => 'Selecciona una cuenta contable de activo disponible.']);
        }
    }

    private function treasuryHasOperations(int $treasuryId): bool
    {
        foreach (['sales_documents', 'sales_payments', 'purchasing_documents', 'purchasing_payments',
            'accounting_expenses', 'accounting_expense_payments', 'accounting_loans', 'accounting_loan_payments'] as $table) {
            if (DB::table($table)->where('treasury_account_id', $treasuryId)->exists()) {
                return true;
            }
        }

        return false;
    }

    public function expenses(Request $request): Response
    {
        Gate::authorize('accounting.expenses.view');
        $filters = $request->validate([
            'month' => ['nullable', 'date_format:Y-m'],
            'category' => ['nullable', Rule::in(array_keys(OperationalExpense::CATEGORIES))],
            'branch' => ['nullable', Rule::in([...array_keys(OperationalExpense::BRANCHES), 'unassigned'])],
        ]);
        $month = $filters['month'] ?? now('America/Tegucigalpa')->format('Y-m');
        $date = CarbonImmutable::createFromFormat('!Y-m', $month);
        $expenses = DB::table('accounting_expenses as e')->join('accounting_accounts as a', 'a.id', '=', 'e.expense_account_id')
            ->whereBetween('e.expense_date', [$date->toDateString(), $date->endOfMonth()->toDateString()])
            ->when($filters['category'] ?? null, fn ($query, $category) => $query->where('e.category', $category))
            ->when($filters['branch'] ?? null, fn ($query, $branch) => $branch === 'unassigned'
                ? $query->whereNull('e.branch') : $query->where('e.branch', $branch));

        return Inertia::render('Accounting/Expenses', [
            'expenses' => $expenses->orderByDesc('e.expense_date')->orderByDesc('e.id')->get([
                'e.id', 'e.number', 'e.expense_date', 'e.due_date', 'e.payee', 'e.category', 'a.name as account',
                'e.document_number', 'e.payment_type', 'e.subtotal', 'e.tax', 'e.exempt_amount', 'e.total', 'e.paid_amount', 'e.status',
                'e.branch', 'e.vehicle', 'e.plate', 'e.project', 'e.initial_payment_method', 'e.notes',
            ]),
            'filters' => [...$filters, 'month' => $month],
            'categories' => OperationalExpense::CATEGORIES,
            'branches' => OperationalExpense::BRANCHES,
            'methods' => OperationalExpense::METHODS,
            'canManage' => Gate::allows('accounting.expenses.manage'),
            'expenseAccounts' => DB::table('accounting_accounts')->where('type', 'expense')->where('active', true)->where('accepts_entries', true)->orderBy('code')->get(['id', 'code', 'name']),
            'treasuryAccounts' => DB::table('accounting_treasury_accounts')->where('active', true)->orderBy('name')->get(['id', 'name', 'type']),
        ]);
    }

    public function storeExpense(Request $request, AccountingPostingInterface $posting): RedirectResponse
    {
        Gate::authorize('accounting.expenses.manage');
        $data = $request->validate([
            'operation_key' => ['required', 'uuid'], 'expense_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('America/Tegucigalpa')->toDateString()],
            'due_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:expense_date'], 'payee' => ['required', 'string', 'max:150'],
            'category' => ['required', Rule::in(array_keys(OperationalExpense::CATEGORIES))],
            'expense_account_id' => ['required', 'integer', $this->postableAccount('expense')], 'document_number' => ['nullable', 'string', 'max:100'],
            'payment_type' => ['required', Rule::in(['cash', 'credit'])], 'treasury_account_id' => ['nullable', 'integer', 'exists:accounting_treasury_accounts,id'],
            'subtotal' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999999999.99'],
            'tax' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999999999.99'],
            'exempt_amount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999999999.99'],
            'paid_amount' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999999999.99'],
            'branch' => ['nullable', Rule::in(array_keys(OperationalExpense::BRANCHES))],
            'report_group' => ['sometimes', Rule::in(['operating', 'investment', 'financial'])],
            'initial_payment_method' => ['nullable', Rule::in(array_keys(OperationalExpense::METHODS))],
            'vehicle' => ['nullable', 'string', 'max:120'], 'plate' => ['nullable', 'string', 'max:30'],
            'project' => ['nullable', 'string', 'max:150'], 'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            DB::transaction(function () use ($data, $request, $posting): void {
                if (DB::table('accounting_expenses')->where('operation_key', strtolower($data['operation_key']))->exists()) return;
                $subtotal = BigDecimal::of((string) $data['subtotal'])->toScale(2, RoundingMode::HALF_UP);
                $tax = BigDecimal::of((string) $data['tax'])->toScale(2, RoundingMode::HALF_UP);
                if (! isset($data['exempt_amount']) && $tax->isZero()) {
                    $data['exempt_amount'] = (string) $subtotal;
                    $subtotal = BigDecimal::zero()->toScale(2);
                }
                $exempt = BigDecimal::of((string) ($data['exempt_amount'] ?? '0'))->toScale(2);
                $total = $subtotal->plus($exempt)->plus($tax);
                if ($total->isZero() || ($subtotal->isZero() && ! $tax->isZero())) {
                    throw new DomainException('Registra un gasto mayor a cero. Si tiene impuesto, indica su valor gravado antes de impuesto.');
                }
                $paid = BigDecimal::of((string) $data['paid_amount'])->toScale(2, RoundingMode::HALF_UP);
                if ($paid->isGreaterThan($total) || ($data['payment_type'] === 'cash' && ! $paid->isEqualTo($total))) {
                    throw new DomainException('El pago debe corresponder con el tipo y total del gasto.');
                }
                $treasury = $paid->isGreaterThan('0')
                    ? DB::table('accounting_treasury_accounts')->where('id', (int) ($data['treasury_account_id'] ?? 0))->where('active', true)->first()
                    : null;
                if ($paid->isGreaterThan('0') && $treasury === null) throw new DomainException('Selecciona la cuenta desde la que se pagó.');
                $sequence = (int) DB::table('accounting_expenses')->lockForUpdate()->max('id') + 1;
                $number = sprintf('GTO-%s-%06d', str_replace('-', '', $data['expense_date']), $sequence);
                $now = now(); $userId = (int) $request->user()->getAuthIdentifier();
                $id = DB::table('accounting_expenses')->insertGetId([
                    ...$data, 'operation_key' => strtolower($data['operation_key']), 'number' => $number,
                    'treasury_account_id' => $treasury?->id, 'subtotal' => (string) $subtotal->plus($exempt),
                    'exempt_amount' => (string) $exempt, 'tax' => (string) $tax,
                    'initial_payment_method' => $treasury === null ? null : ($data['initial_payment_method'] ?? null),
                    'total' => (string) $total, 'paid_amount' => (string) $paid, 'status' => 'posted',
                    'journal_entry_id' => null, 'created_by' => $userId, 'posted_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                ]);
                $entryId = $posting->postExpense($id, [
                    'date' => $data['expense_date'], 'description' => 'Gasto '.$number.' - '.$data['payee'], 'reference' => ($data['document_number'] ?? null) ?: $number,
                    'expense_account_id' => $data['expense_account_id'], 'subtotal' => (string) $subtotal->plus($exempt), 'tax' => (string) $tax,
                    'total' => (string) $total, 'paid' => (string) $paid, 'treasury_accounting_id' => $treasury?->accounting_account_id,
                ], $userId);
                DB::table('accounting_expenses')->where('id', $id)->update(['journal_entry_id' => $entryId]);
            }, 5);
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['expense' => $exception->getMessage()]);
        }
        return back()->with('success', 'Gasto registrado y contabilizado.');
    }

    public function payExpense(Request $request, int $expenseId, AccountingPostingInterface $posting): RedirectResponse
    {
        Gate::authorize('accounting.expenses.manage');
        $data = $request->validate([
            'payment_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('America/Tegucigalpa')->toDateString()], 'amount' => ['required', 'numeric', 'gt:0'],
            'treasury_account_id' => ['required', 'integer', 'exists:accounting_treasury_accounts,id'],
            'method' => ['required', Rule::in(['cash', 'bank_transfer', 'card', 'check', 'other'])], 'reference' => ['nullable', 'string', 'max:100'],
        ]);
        try {
            DB::transaction(function () use ($expenseId, $data, $request, $posting): void {
                $expense = DB::table('accounting_expenses')->where('id', $expenseId)->lockForUpdate()->first();
                $treasury = DB::table('accounting_treasury_accounts')->where('id', $data['treasury_account_id'])->where('active', true)->first();
                if ($expense === null || $expense->status !== 'posted' || $treasury === null) throw new DomainException('El gasto o la cuenta de pago no está disponible.');
                $amount = BigDecimal::of((string) $data['amount'])->toScale(2, RoundingMode::HALF_UP);
                $balance = BigDecimal::of((string) $expense->total)->minus((string) $expense->paid_amount);
                if ($data['payment_date'] < $expense->expense_date || $amount->isZero() || $amount->isGreaterThan($balance)) {
                    throw new DomainException('Revisa la fecha y el monto del pago. Debe ser posterior o igual al gasto y estar dentro de su saldo.');
                }
                $now = now(); $userId = (int) $request->user()->getAuthIdentifier();
                $id = DB::table('accounting_expense_payments')->insertGetId([
                    'expense_id' => $expenseId, 'payment_date' => $data['payment_date'], 'amount' => (string) $amount,
                    'treasury_account_id' => $treasury->id, 'method' => $data['method'], 'reference' => $data['reference'] ?? null,
                    'paid_by' => $userId, 'journal_entry_id' => null, 'created_at' => $now, 'updated_at' => $now,
                ]);
                $entryId = $posting->postExpensePayment($id, ['date' => $data['payment_date'], 'amount' => (string) $amount,
                    'treasury_accounting_id' => $treasury->accounting_account_id, 'reference' => $data['reference'] ?? null], $userId);
                DB::table('accounting_expense_payments')->where('id', $id)->update(['journal_entry_id' => $entryId]);
                DB::table('accounting_expenses')->where('id', $expenseId)->update(['paid_amount' => (string) BigDecimal::of((string) $expense->paid_amount)->plus($amount), 'updated_at' => $now]);
            }, 5);
        } catch (DomainException $exception) { throw ValidationException::withMessages(['payment' => $exception->getMessage()]); }
        return back()->with('success', 'Pago de gasto registrado.');
    }

    public function loans(): Response
    {
        Gate::authorize('accounting.loans.view');
        $payments = DB::table('accounting_loan_payments')->orderByDesc('payment_date')->orderByDesc('id')->get([
            'id', 'loan_id', 'payment_date', 'principal_amount', 'interest_amount', 'late_fee', 'other_charges', 'total', 'reference',
        ])->groupBy('loan_id');

        return Inertia::render('Accounting/Loans', [
            'loans' => DB::table('accounting_loans')->orderByDesc('start_date')->orderByDesc('id')->get()->map(function ($loan) use ($payments) {
                $history = $payments->get($loan->id, collect());
                $loan->payments = $history->values();
                $loan->total_paid = (string) $history->reduce(
                    fn (BigDecimal $total, $payment): BigDecimal => $total->plus((string) $payment->total),
                    BigDecimal::zero()->toScale(2),
                );

                return $loan;
            }),
            'canManage' => Gate::allows('accounting.loans.manage'),
            'liabilityAccounts' => DB::table('accounting_accounts')->where('type', 'liability')->where('active', true)->where('accepts_entries', true)->orderBy('code')->get(['id', 'code', 'name']),
            'expenseAccounts' => DB::table('accounting_accounts')->where('type', 'expense')->where('active', true)->where('accepts_entries', true)->orderBy('code')->get(['id', 'code', 'name']),
            'treasuryAccounts' => DB::table('accounting_treasury_accounts')->where('active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function storeLoan(Request $request, AccountingPostingInterface $posting): RedirectResponse
    {
        Gate::authorize('accounting.loans.manage');
        $data = $request->validate([
            'creditor' => ['required', 'string', 'max:150'], 'description' => ['required', 'string', 'max:250'], 'reference' => ['nullable', 'string', 'max:100'],
            'start_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('America/Tegucigalpa')->toDateString()],
            'principal' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:999999999999999.99'],
            'loan_type' => ['sometimes', Rule::in(['vehicle', 'personal', 'other'])],
            'vehicle' => ['exclude_unless:loan_type,vehicle', 'required', 'string', 'max:120'],
            'plate' => ['exclude_unless:loan_type,vehicle', 'nullable', 'string', 'max:30'],
            'monthly_installment' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999999999.99'],
            'down_payment' => ['exclude_unless:loan_type,vehicle', 'nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999999999.99'],
            'insurance_gps' => ['exclude_unless:loan_type,vehicle', 'nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999999999.99'],
            'annual_interest_rate' => ['required', 'numeric', 'min:0', 'max:100'], 'installments' => ['required', 'integer', 'min:1', 'max:600'],
            'liability_account_id' => ['required', 'integer', $this->postableAccount('liability')], 'interest_expense_account_id' => ['required', 'integer', $this->postableAccount('expense')],
            'treasury_account_id' => ['required', 'integer', 'exists:accounting_treasury_accounts,id'],
        ]);
        try {
            DB::transaction(function () use ($data, $request, $posting): void {
                $treasury = DB::table('accounting_treasury_accounts')->where('id', $data['treasury_account_id'])->where('active', true)->first();
                if ($treasury === null) throw new DomainException('La cuenta que recibió el préstamo no está disponible.');
                $principal = BigDecimal::of((string) $data['principal'])->toScale(2, RoundingMode::HALF_UP);
                $sequence = (int) DB::table('accounting_loans')->lockForUpdate()->max('id') + 1;
                $number = sprintf('PRE-%s-%05d', str_replace('-', '', $data['start_date']), $sequence);
                $now = now(); $userId = (int) $request->user()->getAuthIdentifier();
                $id = DB::table('accounting_loans')->insertGetId([
                    ...$data, 'number' => $number, 'principal' => (string) $principal, 'outstanding_principal' => (string) $principal,
                    'status' => 'active', 'journal_entry_id' => null, 'created_by' => $userId, 'created_at' => $now, 'updated_at' => $now,
                ]);
                $entryId = $posting->postLoan($id, ['date' => $data['start_date'], 'description' => 'Préstamo '.$number.' - '.$data['description'],
                    'reference' => $data['reference'] ?? null, 'principal' => (string) $principal,
                    'liability_account_id' => $data['liability_account_id'], 'treasury_accounting_id' => $treasury->accounting_account_id], $userId);
                DB::table('accounting_loans')->where('id', $id)->update(['journal_entry_id' => $entryId]);
            }, 5);
        } catch (DomainException $exception) { throw ValidationException::withMessages(['loan' => $exception->getMessage()]); }
        return back()->with('success', 'Préstamo registrado y contabilizado.');
    }

    public function payLoan(Request $request, int $loanId, AccountingPostingInterface $posting): RedirectResponse
    {
        Gate::authorize('accounting.loans.manage');
        $data = $request->validate([
            'payment_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('America/Tegucigalpa')->toDateString()],
            'principal_amount' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999999999.99'],
            'interest_amount' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999999999.99'],
            'late_fee' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999999999.99'],
            'other_charges' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999999999.99'],
            'operation_key' => ['nullable', 'uuid'],
            'treasury_account_id' => ['required', 'integer', 'exists:accounting_treasury_accounts,id'], 'reference' => ['nullable', 'string', 'max:100'],
        ]);
        try {
            DB::transaction(function () use ($loanId, $data, $request, $posting): void {
                $loan = DB::table('accounting_loans')->where('id', $loanId)->lockForUpdate()->first();
                $treasury = DB::table('accounting_treasury_accounts')->where('id', $data['treasury_account_id'])->where('active', true)->first();
                $operationKey = isset($data['operation_key']) ? strtolower($data['operation_key']) : null;
                if ($operationKey !== null && DB::table('accounting_loan_payments')->where('loan_id', $loanId)->where('operation_key', $operationKey)->exists()) {
                    return;
                }
                if ($loan === null || $loan->status !== 'active' || $treasury === null) throw new DomainException('El préstamo o la cuenta de pago no está disponible.');
                if ($data['payment_date'] < $loan->start_date) throw new DomainException('La cuota no puede tener una fecha anterior al préstamo.');
                $principal = BigDecimal::of((string) $data['principal_amount'])->toScale(2, RoundingMode::HALF_UP);
                $interest = BigDecimal::of((string) $data['interest_amount'])->toScale(2, RoundingMode::HALF_UP);
                $fee = BigDecimal::of((string) $data['late_fee'])->toScale(2, RoundingMode::HALF_UP);
                $outstanding = BigDecimal::of((string) $loan->outstanding_principal);
                if ($principal->isGreaterThan($outstanding)) throw new DomainException('El abono a capital supera el saldo del préstamo.');
                $other = BigDecimal::of((string) ($data['other_charges'] ?? '0'))->toScale(2);
                $total = $principal->plus($interest)->plus($fee)->plus($other);
                if ($total->isZero()) throw new DomainException('El total de la cuota debe ser mayor a cero.');
                $now = now(); $userId = (int) $request->user()->getAuthIdentifier();
                $id = DB::table('accounting_loan_payments')->insertGetId([
                    'loan_id' => $loanId, 'payment_date' => $data['payment_date'], 'principal_amount' => (string) $principal,
                    'interest_amount' => (string) $interest, 'late_fee' => (string) $fee, 'other_charges' => (string) $other,
                    'operation_key' => $operationKey, 'total' => (string) $total,
                    'treasury_account_id' => $treasury->id, 'reference' => $data['reference'] ?? null,
                    'paid_by' => $userId, 'journal_entry_id' => null, 'created_at' => $now, 'updated_at' => $now,
                ]);
                $entryId = $posting->postLoanPayment($id, ['date' => $data['payment_date'], 'loan_number' => $loan->number,
                    'principal' => (string) $principal, 'interest' => (string) $interest, 'late_fee' => (string) $fee->plus($other), 'total' => (string) $total,
                    'liability_account_id' => $loan->liability_account_id, 'interest_account_id' => $loan->interest_expense_account_id,
                    'treasury_accounting_id' => $treasury->accounting_account_id, 'reference' => $data['reference'] ?? null], $userId);
                $newBalance = $outstanding->minus($principal);
                DB::table('accounting_loan_payments')->where('id', $id)->update(['journal_entry_id' => $entryId]);
                DB::table('accounting_loans')->where('id', $loanId)->update(['outstanding_principal' => (string) $newBalance,
                    'status' => $newBalance->isZero() ? 'paid' : 'active', 'updated_at' => $now]);
            }, 5);
        } catch (DomainException $exception) { throw ValidationException::withMessages(['payment' => $exception->getMessage()]); }
        return back()->with('success', 'Cuota registrada.');
    }

    private function postableAccount(string $type): \Illuminate\Validation\Rules\Exists
    {
        return Rule::exists('accounting_accounts', 'id')
            ->where('type', $type)->where('active', true)->where('accepts_entries', true);
    }
}
