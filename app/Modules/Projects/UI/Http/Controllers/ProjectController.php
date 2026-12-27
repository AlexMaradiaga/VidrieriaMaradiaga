<?php

declare(strict_types=1);

namespace App\Modules\Projects\UI\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Application\Ports\InventoryOperationsInterface;
use App\Modules\Projects\Application\ProjectWorkflow;
use Brick\Math\BigDecimal;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class ProjectController extends Controller
{
    public function index(Request $request): Response
    {
        $this->authorizeRead();
        $filters = $request->validate([
            'branch' => ['nullable', Rule::in(['SL', 'CH'])],
            'month' => ['nullable', 'date_format:Y-m'],
            'view' => ['nullable', Rule::in(['quotes', 'sold', 'control'])],
            'pending' => ['nullable', 'boolean'],
        ]);
        $quotes = DB::table('project_quotes as q')->leftJoin('sold_projects as p', 'p.quote_id', '=', 'q.id')
            ->select('q.id', 'q.branch', 'q.area', 'q.name', 'q.site', 'q.customer_snapshot', 'q.issued_on', 'q.expires_on', 'q.total',
                'q.due_on', 'p.id as project_id', 'p.sold_on', 'p.material_status')
            ->when($filters['branch'] ?? null, fn ($query, $branch) => $query->where('q.branch', $branch));
        $view = Gate::allows('sales.view') ? ($filters['view'] ?? 'quotes') : 'control';
        if ($view !== 'quotes' || ! Gate::allows('sales.view')) {
            $quotes->whereNotNull('p.id');
        }
        if (! empty($filters['pending'])) {
            $quotes->whereRaw("COALESCE((SELECT SUM(l.quantity) FROM project_order_lines l JOIN project_orders o ON o.id = l.order_id WHERE o.project_id = p.id AND o.kind = 'delivery' AND o.status = 'completed'), 0) < (SELECT SUM(ql.quantity) FROM project_quote_lines ql WHERE ql.quote_id = q.id)");
        }
        if (! empty($filters['month'])) {
            $field = $view === 'quotes' ? 'q.issued_on' : 'p.sold_on';
            $quotes->where($field, '<=', \Carbon\CarbonImmutable::parse($filters['month'].'-01')->endOfMonth()->toDateString());
            if (empty($filters['pending'])) {
                $quotes->where($field, '>=', $filters['month'].'-01');
            }
        }

        $rows = $quotes->orderByDesc('q.id')->paginate(30)->withQueryString();
        $ids = $rows->getCollection()->pluck('project_id')->filter()->values();
        $orders = DB::table('project_orders')->whereIn('project_id', $ids)->orderBy('id')->get()->groupBy('project_id');
        $payments = DB::table('sales_payments')->whereIn('project_id', $ids)->groupBy('project_id')
            ->selectRaw('project_id, SUM(amount) as paid')->pluck('paid', 'project_id');
        $purchases = DB::table('purchasing_documents as p')->join('inventory_suppliers as s', 's.id', '=', 'p.supplier_id')
            ->whereIn('p.project_id', $ids)->where('p.status', 'posted')
            ->get(['p.project_id', 'p.number', 'p.subtotal', 'p.discount', 's.legal_name as supplier'])->groupBy('project_id');

        return Inertia::render('Projects/Index', [
            'quotes' => $rows->through(function (object $q) use ($orders, $payments, $purchases): array {
                $row = $this->quoteData($q);
                $paid = BigDecimal::of((string) ($payments[$q->project_id] ?? 0));
                $buys = $purchases[$q->project_id] ?? collect();
                $saleData = Gate::allows('sales.view') ? [
                    'paid' => (string) $paid, 'balance' => (string) BigDecimal::of((string) $q->total)->minus($paid),
                    'material_cost' => (string) $buys->reduce(
                        fn (BigDecimal $sum, $buy) => $sum->plus((string) $buy->subtotal)->minus((string) $buy->discount), BigDecimal::zero()
                    ),
                ] : ['paid' => null, 'balance' => null, 'material_cost' => null];
                return [...$row, ...$saleData, 'orders' => collect($orders[$q->project_id] ?? [])->map(fn ($o) => $this->orderData($o))->values(),
                    'purchases' => $buys->map(fn ($buy) => ['number' => $buy->number, 'supplier' => $buy->supplier]),
                ];
            }),
            'filters' => [...$filters, 'view' => $view],
            'validities' => Gate::allows('sales.create') ? DB::table('quotation_validities')->orderBy('days')->get() : [],
            'canSell' => Gate::allows('sales.create'),
            'canViewSales' => Gate::allows('sales.view'),
        ]);
    }

    public function create(Request $request): Response
    {
        Gate::authorize('sales.create');
        $copy = $request->validate(['copy' => ['nullable', 'integer', 'exists:project_quotes,id']])['copy'] ?? null;
        $quote = $copy === null ? null : DB::table('project_quotes')->where('id', $copy)->first();

        return Inertia::render('Projects/QuoteForm', [
            'customers' => DB::table('sales_customers')->where('active', true)->whereNull('deleted_at')->orderBy('name')->get(['id', 'name', 'code']),
            'validities' => DB::table('quotation_validities')->where('active', true)->orderBy('days')->get(),
            'seller' => $request->user()->name,
            'copy' => $quote === null ? null : [
                ...$this->quoteData($quote), 'lines' => $this->quoteLines((int) $quote->id),
            ],
        ]);
    }

    public function store(Request $request, ProjectWorkflow $workflow): RedirectResponse
    {
        Gate::authorize('sales.create');
        $data = $request->validate([
            'operation_key' => ['required', 'uuid'],
            'customer_id' => ['required', 'integer', 'exists:sales_customers,id'],
            'validity_id' => ['required', 'integer', 'exists:quotation_validities,id'],
            'copied_from' => ['nullable', 'integer', 'exists:project_quotes,id'],
            'branch' => ['required', Rule::in(['SL', 'CH'])],
            'area' => ['required', 'string', 'max:80'], 'name' => ['required', 'string', 'max:150'],
            'site' => ['required', 'string', 'max:255'], 'seller' => ['required', 'string', 'max:150'],
            'seller_phone' => ['nullable', 'string', 'max:40'], 'notes' => ['nullable', 'string', 'max:2000'],
            'due_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.ProjectWorkflow::today()],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*' => ['array:section,description,width,height,measure_unit,quantity,unit_price'],
            'lines.*.section' => ['required', 'string', 'max:120'], 'lines.*.description' => ['required', 'string', 'max:550'],
            'lines.*.width' => ['nullable', 'numeric', 'decimal:0,4', 'gt:0', 'max:99999999'],
            'lines.*.height' => ['nullable', 'numeric', 'decimal:0,4', 'gt:0', 'max:99999999'],
            'lines.*.measure_unit' => ['nullable', 'required_with:lines.*.width,lines.*.height', Rule::in(['mm', 'cm', 'm', 'in'])],
            'lines.*.quantity' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:99999999'],
            'lines.*.unit_price' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999999.99'],
        ]);
        $id = $workflow->issueQuote($data, $this->userId($request));

        return redirect()->route('projects.show', $id)->with('success', 'Cotización emitida.');
    }

    public function validity(Request $request, ?int $validityId = null): RedirectResponse
    {
        Gate::authorize('sales.create');
        if ($validityId === null) {
            $data = $request->validate(['days' => ['required', 'integer', 'between:1,3650', 'unique:quotation_validities,days']]);
            DB::table('quotation_validities')->insert($data);
        } else {
            $data = $request->validate(['active' => ['required', 'boolean']]);
            $option = DB::table('quotation_validities')->where('id', $validityId);
            abort_unless($option->exists(), 404);
            $option->update($data);
        }

        return back()->with('success', 'Plazo de cotización actualizado.');
    }

    public function show(int $quoteId, ProjectWorkflow $workflow): Response
    {
        $quote = $this->quote($quoteId);
        $project = DB::table('sold_projects')->where('quote_id', $quoteId)->first();
        $this->authorizeRead();
        abort_if($project === null && ! Gate::allows('sales.view'), 403);
        $canOperate = Gate::allows('inventory.exits.create');
        $canSell = Gate::allows('sales.create');
        $id = $project?->id;
        $orders = $id === null ? collect() : DB::table('project_orders')->where('project_id', $id)->orderBy('id')->get()
            ->map(fn ($o) => [...$this->orderData($o), 'lines' => $this->orderLines((int) $o->id)]);
        $payments = $id === null || ! Gate::allows('sales.view') ? [] : DB::table('sales_payments as p')
            ->join('accounting_treasury_accounts as t', 't.id', '=', 'p.treasury_account_id')->where('p.project_id', $id)
            ->orderByDesc('p.payment_date')->get(['p.id', 'p.payment_date as paid_on', 'p.amount', 'p.method', 'p.reference', 't.name as treasury']);
        $purchases = $id === null ? [] : DB::table('purchasing_documents as p')
            ->join('inventory_suppliers as s', 's.id', '=', 'p.supplier_id')->where('p.project_id', $id)
            ->where('p.status', 'posted')->orderByDesc('p.document_date')->get([
                'p.number', 'p.document_date', 'p.supplier_document', 's.legal_name as supplier', 'p.subtotal', 'p.discount', 'p.total',
            ]);
        $issues = $id === null ? [] : DB::table('project_material_issues as i')->join('project_orders as o', 'o.id', '=', 'i.order_id')
            ->join('inventory_movement_lines as l', 'l.movement_id', '=', 'i.movement_id')
            ->join('inventory_products as p', 'p.id', '=', 'l.product_id')->where('o.project_id', $id)
            ->get(['i.id', 'i.order_id', 'i.movement_id', 'p.sku', 'p.name', 'l.total_cost']);
        $paid = $id === null ? BigDecimal::zero() : $workflow->paid((int) $id);
        $canViewSales = Gate::allows('sales.view');
        $advanceReady = $project !== null && ! $paid->isLessThan((string) $project->required_advance);
        $lines = $this->quoteLines($quoteId);
        if (! $canViewSales && $project !== null) {
            unset($project->required_advance);
            foreach ($lines as $line) {
                unset($line->unit_price, $line->subtotal);
            }
            foreach ($purchases as $purchase) {
                unset($purchase->subtotal, $purchase->discount, $purchase->total);
            }
            foreach ($issues as $issue) {
                unset($issue->total_cost);
            }
        }

        return Inertia::render('Projects/Show', [
            'quote' => $this->quoteData($quote), 'lines' => $lines, 'advanceReady' => $advanceReady,
            'project' => $project, 'orders' => $orders, 'payments' => $payments, 'purchases' => $purchases, 'issues' => $issues,
            'paid' => $canViewSales ? (string) $paid : null,
            'balance' => $canViewSales ? (string) BigDecimal::of((string) $quote->total)->minus($paid) : null,
            'fiscal' => $id === null || ! Gate::allows('sales.view') ? [] : DB::table('project_fiscal_documents')->where('project_id', $id)->orderBy('id')->get(),
            'treasury' => Gate::allows('sales.payments.manage') ? DB::table('accounting_treasury_accounts')->where('active', true)->orderBy('name')->get(['id', 'name']) : [],
            'products' => $canOperate && $id !== null ? DB::table('inventory_products')->where('active', true)->where('track_stock', true)
                ->whereNull('deleted_at')->orderBy('name')->get(['id', 'name', 'sku', 'base_unit_id']) : [],
            'locations' => $canOperate && $id !== null ? DB::table('inventory_locations as l')->join('inventory_warehouses as w', 'w.id', '=', 'l.warehouse_id')
                ->where('l.active', true)->whereNull('l.deleted_at')->orderBy('w.name')->get(['l.id', 'l.name', 'w.name as warehouse']) : [],
            'canSell' => $canSell, 'canOperate' => $canOperate, 'canBuy' => Gate::allows('purchases.create'),
            'canViewSales' => Gate::allows('sales.view'), 'canPay' => Gate::allows('sales.payments.manage'),
            'canInvoice' => Gate::allows('sales.post'), 'today' => ProjectWorkflow::today(),
        ]);
    }

    public function sell(Request $request, int $quoteId, ProjectWorkflow $workflow): RedirectResponse
    {
        Gate::authorize('sales.create');
        $data = $request->validate([
            'sold_on' => ['required', 'date_format:Y-m-d'],
            'required_advance' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999999999.99'],
        ]);
        $workflow->sell($quoteId, $data, $this->userId($request));

        return back()->with('success', 'Venta del proyecto confirmada.');
    }

    public function pay(Request $request, int $projectId, ProjectWorkflow $workflow): RedirectResponse
    {
        Gate::authorize('sales.payments.manage');
        $data = $request->validate([
            'operation_key' => ['required', 'uuid'],
            'paid_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.ProjectWorkflow::today()],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999999999.99'],
            'treasury_account_id' => ['required', 'integer', 'exists:accounting_treasury_accounts,id'],
            'method' => ['required', Rule::in(['cash', 'bank_transfer', 'card', 'check', 'other'])],
            'reference' => ['nullable', 'string', 'max:100'],
        ]);
        $workflow->recordPayment($projectId, $data, $this->userId($request));

        return back()->with('success', 'Pago registrado en el expediente.');
    }

    public function material(Request $request, int $projectId, ProjectWorkflow $workflow): RedirectResponse
    {
        Gate::authorize('inventory.exits.create');
        $data = $request->validate(['material_status' => ['required', Rule::in(['pending', 'partial', 'ready'])]]);
        DB::transaction(function () use ($workflow, $projectId, $data): void {
            $workflow->lockProject($projectId);
            DB::table('sold_projects')->where('id', $projectId)->update([...$data, 'updated_at' => now()]);
        }, 5);

        return back()->with('success', 'Disponibilidad de materiales actualizada.');
    }

    public function order(Request $request, int $projectId, string $kind, ProjectWorkflow $workflow): RedirectResponse
    {
        Gate::authorize('inventory.exits.create');
        $data = $request->validate([
            'operation_key' => ['required', 'uuid'], 'responsible' => ['required', 'string', 'max:150'],
            'due_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.ProjectWorkflow::today()],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.line_id' => ['required', 'integer', 'distinct'],
            'lines.*.quantity' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:99999999'],
        ]);
        $workflow->createOrder($projectId, $kind, $data, $this->userId($request));

        return back()->with('success', 'Orden emitida.');
    }

    public function orderStatus(Request $request, int $projectId, int $orderId, ProjectWorkflow $workflow): RedirectResponse
    {
        Gate::authorize('inventory.exits.create');
        $data = $request->validate([
            'status' => ['required', Rule::in(['in_progress', 'completed', 'cancelled'])],
            'received_by' => ['nullable', 'string', 'max:150'],
            'completion_notes' => ['nullable', 'required_if:status,cancelled', 'string', 'max:2000'],
        ]);
        $workflow->advanceOrder($projectId, $orderId, $data, $this->userId($request));

        return back()->with('success', 'Orden actualizada.');
    }

    public function issue(Request $request, int $projectId, int $orderId, ProjectWorkflow $workflow, InventoryOperationsInterface $inventory): RedirectResponse
    {
        Gate::authorize('inventory.exits.create');
        Gate::authorize('inventory.exits.post');
        $data = $request->validate([
            'operation_key' => ['required', 'uuid'], 'product_id' => ['required', 'integer', 'exists:inventory_products,id'],
            'location_id' => ['required', 'integer', 'exists:inventory_locations,id'],
            'quantity' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:99999999'],
        ]);
        $data['unit_id'] = (int) DB::table('inventory_products')->where('id', $data['product_id'])->value('base_unit_id');
        try {
            $workflow->issueMaterials($projectId, $orderId, $data, $this->userId($request), $inventory);
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['project' => $exception->getMessage()]);
        }

        return back()->with('success', 'Consumo registrado en inventario.');
    }

    public function fiscal(Request $request, int $projectId, ProjectWorkflow $workflow): RedirectResponse
    {
        Gate::authorize('sales.post');
        $data = $request->validate([
            'modality' => ['required', Rule::in(['cai', 'dfe'])],
            'fiscal_number' => ['required', 'string', 'max:40', 'unique:project_fiscal_documents,fiscal_number'],
            'authorization_code' => ['required', 'string', 'max:150'],
            'issued_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.ProjectWorkflow::today()],
            'total' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999999999.99'],
            'verification_url' => ['nullable', 'required_if:modality,dfe', 'url:https', 'max:500'],
        ]);
        if ($data['modality'] === 'cai' && ! preg_match('/^\d{3}-\d{3}-01-\d{8}$/D', $data['fiscal_number'])) {
            throw ValidationException::withMessages(['fiscal_number' => 'Usa el número fiscal completo de la factura emitida.']);
        }
        try {
            DB::transaction(function () use ($workflow, $projectId, $request, $data): void {
                $project = $workflow->lockProject($projectId);
                $total = DB::table('project_quotes')->where('id', $project->quote_id)->value('total');
                $invoiced = DB::table('project_fiscal_documents')->where('project_id', $projectId)->sum('total');
                if ($data['issued_on'] < substr((string) $project->sold_on, 0, 10) ||
                    BigDecimal::of((string) $invoiced)->plus((string) $data['total'])->isGreaterThan((string) $total)) {
                    throw ValidationException::withMessages(['project' => 'Revisa la fecha de emisión y el importe pendiente de facturar.']);
                }
                DB::table('project_fiscal_documents')->insert([
                    ...$data, 'project_id' => $projectId, 'recorded_by' => $this->userId($request),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }, 5);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['fiscal_number' => 'El número fiscal ya fue registrado.']);
        }

        return back()->with('success', 'Factura emitida externamente vinculada al proyecto.');
    }

    public function printQuote(int $quoteId): View
    {
        Gate::authorize('sales.view');
        return view('projects.print', [
            'quote' => $this->quoteData($this->quote($quoteId)), 'lines' => $this->quoteLines($quoteId), 'order' => null, 'receipt' => null,
        ]);
    }

    public function printOrder(int $orderId): View
    {
        $this->authorizeRead();
        $order = DB::table('project_orders')->where('id', $orderId)->first();
        abort_if($order === null, 404);
        $quoteId = (int) DB::table('sold_projects')->where('id', $order->project_id)->value('quote_id');

        return view('projects.print', [
            'quote' => $this->quoteData($this->quote($quoteId)), 'lines' => $this->orderLines($orderId),
            'order' => $this->orderData($order), 'receipt' => null,
        ]);
    }

    public function printLegacyReceipt(int $paymentId): View
    {
        Gate::authorize('sales.payments.manage');
        $id = DB::table('sold_project_payments as legacy')->join('sales_payments as p', function ($join): void {
            $join->on('legacy.operation_key', '=', 'p.project_operation_key')->on('legacy.project_id', '=', 'p.project_id');
        })->where('legacy.id', $paymentId)->value('p.id');
        abort_if($id === null, 404);

        return $this->printReceipt((int) $id);
    }

    public function printReceipt(int $paymentId): View
    {
        Gate::authorize('sales.payments.manage');
        $receipt = DB::table('sales_payments as p')->join('sold_projects as s', 's.id', '=', 'p.project_id')
            ->leftJoin('sold_project_payments as legacy', function ($join): void {
                $join->on('legacy.operation_key', '=', 'p.project_operation_key')->on('legacy.project_id', '=', 'p.project_id');
            })->where('p.id', $paymentId)->first([
                DB::raw('COALESCE(legacy.id, p.id) as id'), 'p.payment_date as paid_on',
                'p.amount', 'p.reference', 'p.method', 's.quote_id',
            ]);
        abort_if($receipt === null, 404);

        return view('projects.print', [
            'quote' => $this->quoteData($this->quote((int) $receipt->quote_id)),
            'lines' => [], 'order' => null, 'receipt' => $receipt,
        ]);
    }

    private function authorizeRead(): void
    {
        abort_unless(Gate::any(['sales.view', 'inventory.exits.create']), 403);
    }

    private function userId(Request $request): int
    {
        return (int) $request->user()->getAuthIdentifier();
    }

    private function quote(int $id): object
    {
        $quote = DB::table('project_quotes')->where('id', $id)->first();
        abort_if($quote === null, 404);

        return $quote;
    }

    private function quoteData(object $quote): array
    {
        $row = (array) $quote;
        unset($row['operation_key'], $row['customer_snapshot']);
        $customer = json_decode($quote->customer_snapshot, true, 512, JSON_THROW_ON_ERROR);
        if (! Gate::allows('sales.view')) {
            unset($row['total']);
            $customer = ['name' => $customer['name']];
        }
        return [...$row, 'reference' => ProjectWorkflow::quoteNumber((int) $quote->id),
            'customer' => $customer,
            'expired' => substr((string) $quote->expires_on, 0, 10) < ProjectWorkflow::today(),
        ];
    }

    private function quoteLines(int $id): mixed
    {
        return DB::table('project_quote_lines')->where('quote_id', $id)->orderBy('id')->get();
    }

    private function orderData(object $order): array
    {
        $row = (array) $order;
        unset($row['operation_key']);
        return [...$row, 'number' => ProjectWorkflow::orderNumber($order->kind, (int) $order->id)];
    }

    private function orderLines(int $id): mixed
    {
        return DB::table('project_order_lines as l')->join('project_quote_lines as q', 'q.id', '=', 'l.quote_line_id')
            ->where('l.order_id', $id)->orderBy('l.id')
            ->get(['l.id', 'l.quote_line_id', 'l.fabrication_line_id', 'l.quantity', 'q.description', 'q.section', 'q.width', 'q.height', 'q.measure_unit']);
    }
}
