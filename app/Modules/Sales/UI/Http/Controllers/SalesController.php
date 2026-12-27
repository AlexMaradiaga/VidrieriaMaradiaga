<?php

declare(strict_types=1);

namespace App\Modules\Sales\UI\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Projects\Application\ProjectWorkflow;
use App\Modules\Sales\Application\Ports\SalesServiceInterface;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class SalesController extends Controller
{
    public function index(): Response
    {
        Gate::authorize('sales.view');
        $catalogueSales = DB::table('sales_documents as sale')
            ->join('sales_customers as customer', 'customer.id', '=', 'sale.customer_id')
            ->select('sale.id', 'sale.number', 'sale.document_date', 'customer.name as customer',
                'sale.payment_type', 'sale.status', 'sale.total', 'sale.paid_amount')
            ->selectRaw("'catalogue' as origin, NULL as quote_id, CAST(NULL AS VARCHAR(8000)) as customer_snapshot, NULL as invoiced_amount");

        $projectPayments = DB::table('sales_payments')->selectRaw('project_id, SUM(amount) as amount')
            ->whereNotNull('project_id')->groupBy('project_id');
        $projectInvoices = DB::table('project_fiscal_documents')->selectRaw('project_id, SUM(total) as amount')
            ->groupBy('project_id');
        $projectSales = DB::table('sold_projects as project')->join('project_quotes as quote', 'quote.id', '=', 'project.quote_id')
            ->leftJoinSub($projectPayments, 'collections', 'collections.project_id', '=', 'project.id')
            ->leftJoinSub($projectInvoices, 'invoices', 'invoices.project_id', '=', 'project.id')
            ->select('project.id')
            ->selectRaw("CAST(NULL AS VARCHAR(30)) as number, project.sold_on as document_date, CAST(NULL AS VARCHAR(150)) as customer,
                CAST(NULL AS VARCHAR(10)) as payment_type, 'confirmed' as status, quote.total, COALESCE(collections.amount, 0) as paid_amount,
                'project' as origin, quote.id as quote_id, quote.customer_snapshot, COALESCE(invoices.amount, 0) as invoiced_amount");

        $sales = DB::query()->fromSub($catalogueSales->unionAll($projectSales), 'unified_sales')
            ->orderByDesc('document_date')->orderByDesc('id')->orderBy('origin')->paginate(40)->withQueryString()
            ->through(function (object $sale): object {
                if ($sale->origin === 'project') {
                    $sale->number = ProjectWorkflow::quoteNumber((int) $sale->quote_id);
                    $sale->customer = json_decode($sale->customer_snapshot, true, 512, JSON_THROW_ON_ERROR)['name'];
                    $sale->document_date = substr((string) $sale->document_date, 0, 10);
                }
                unset($sale->customer_snapshot);
                return $sale;
            });

        return Inertia::render('Sales/Index', [
            'sales' => $sales,
            'canPay' => Gate::allows('sales.payments.manage'),
            'treasuryAccounts' => DB::table('accounting_treasury_accounts')->where('active', true)->orderBy('name')->get(['id', 'name', 'type']),
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('sales.create');
        return Inertia::render('Sales/Create', [
            'customers' => DB::table('sales_customers')->where('active', true)->orderBy('name')->get(['id', 'code', 'name']),
            'locations' => DB::table('inventory_locations as l')->join('inventory_warehouses as w', 'w.id', '=', 'l.warehouse_id')
                ->where('l.active', true)->orderBy('w.name')->orderBy('l.name')->get(['l.id', 'l.name', 'w.name as warehouse']),
            'products' => DB::table('inventory_products as p')->join('inventory_units as u', 'u.id', '=', 'p.base_unit_id')
                ->where('p.active', true)->orderBy('p.name')->get(['p.id', 'p.sku', 'p.name', 'p.sale_price', 'p.base_unit_id as unit_id', 'u.symbol as unit']),
            'treasuryAccounts' => DB::table('accounting_treasury_accounts')->where('active', true)->orderBy('name')->get(['id', 'name', 'type']),
        ]);
    }

    public function store(Request $request, SalesServiceInterface $sales): RedirectResponse
    {
        Gate::authorize('sales.create');
        Gate::authorize('sales.post');
        $data = $request->validate([
            'operation_key' => ['required', 'uuid'], 'customer_id' => ['required', 'integer', 'exists:sales_customers,id'],
            'location_id' => ['required', 'integer', 'exists:inventory_locations,id'],
            'document_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'payment_type' => ['required', Rule::in(['cash', 'credit'])], 'payment_method' => ['nullable', Rule::in(['cash', 'bank_transfer', 'card', 'other'])],
            'treasury_account_id' => ['nullable', 'integer', 'exists:accounting_treasury_accounts,id'],
            'paid_amount' => ['required', 'numeric', 'min:0'], 'notes' => ['nullable', 'string', 'max:1000'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.product_id' => ['required', 'integer', 'exists:inventory_products,id'],
            'lines.*.unit_id' => ['required', 'integer', 'exists:inventory_units,id'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0'], 'lines.*.unit_price' => ['required', 'numeric', 'min:0'],
            'lines.*.discount' => ['required', 'numeric', 'min:0'], 'lines.*.tax_rate' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);
        try {
            $result = $sales->create($data, (int) $request->user()->getAuthIdentifier());
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['sale' => $exception->getMessage()]);
        }
        return redirect()->route('sales.index')->with('success', "Venta {$result['number']} registrada.");
    }

    public function payment(Request $request, int $saleId, SalesServiceInterface $sales): RedirectResponse
    {
        Gate::authorize('sales.payments.manage');
        $data = $request->validate([
            'payment_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'], 'amount' => ['required', 'numeric', 'gt:0'],
            'method' => ['required', Rule::in(['cash', 'bank_transfer', 'card', 'other'])],
            'treasury_account_id' => ['required', 'integer', 'exists:accounting_treasury_accounts,id'],
            'reference' => ['nullable', 'string', 'max:100'], 'notes' => ['nullable', 'string', 'max:500'],
        ]);
        try {
            $sales->registerPayment($saleId, $data, (int) $request->user()->getAuthIdentifier());
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['payment' => $exception->getMessage()]);
        }
        return back()->with('success', 'Cobro registrado correctamente.');
    }
}
