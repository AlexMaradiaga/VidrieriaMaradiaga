<?php

declare(strict_types=1);

namespace App\Modules\Inventory\UI\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Application\Ports\InventoryMovementQueryInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class InventoryHistoryController extends Controller
{
    public function index(
        Request $request,
        InventoryMovementQueryInterface $query,
    ): Response {
        Gate::authorize('inventory.entries.view');

        $filters = $this->filters($request, false);

        return Inertia::render('Inventory/History', [
            'mode' => 'entries',
            'canFilterMovementScope' => $request->user()->hasRole('Administrador'),
            'filters' => $filters,
            'options' => $query->options(),
            'entries' => $query->entries($filters),
            'entry' => null,
            'ledger' => null,
        ]);
    }

    public function show(
        Request $request,
        InventoryMovementQueryInterface $query,
        int $movementId,
    ): Response {
        Gate::authorize('inventory.entries.view');

        $validated = $request->validate([
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ]);

        $entry = $query->entry(
            $movementId,
            (int) ($validated['page'] ?? 1)
        );

        abort_if($entry === null, 404);

        return Inertia::render('Inventory/History', [
            'mode' => 'detail',
            'canFilterMovementScope' => $request->user()->hasRole('Administrador'),
            'filters' => null,
            'options' => null,
            'entries' => null,
            'entry' => $entry,
            'ledger' => null,
        ]);
    }

    public function kardex(
        Request $request,
        InventoryMovementQueryInterface $query,
    ): Response {
        Gate::authorize('inventory.kardex.view');

        $view = $request->validate(['view' => ['nullable', Rule::in(['product', 'supplier'])]])['view'] ?? 'product';
        if ($view === 'supplier') {
            return $this->supplierInventory($request, $query);
        }

        $filters = $this->filters($request, true);

        $ledger = $filters['product_id'] === null
            ? null
            : $query->kardex($filters);

        abort_if(
            $filters['product_id'] !== null && $ledger === null,
            404
        );

        return Inertia::render('Inventory/History', [
            'mode' => 'kardex',
            'filters' => $filters,
            'options' => $query->options(),
            'entries' => null,
            'entry' => null,
            'ledger' => $ledger,
        ]);
    }

    private function supplierInventory(Request $request, InventoryMovementQueryInterface $query): Response
    {
        $data = $request->validate([
            'supplier_id' => ['nullable', 'integer', 'min:1', Rule::exists('inventory_suppliers', 'id')],
            'location_id' => ['nullable', 'integer', 'min:1', Rule::exists('inventory_locations', 'id')],
        ]);

        $supplierId = isset($data['supplier_id']) ? (int) $data['supplier_id'] : null;
        $locationId = isset($data['location_id']) ? (int) $data['location_id'] : null;

        return Inertia::render('Inventory/History', [
            'mode' => 'kardex',
            'filters' => [
                'view' => 'supplier',
                'supplier_id' => $supplierId,
                'location_id' => $locationId,
            ],
            'options' => $query->options(),
            'entries' => null,
            'entry' => null,
            'ledger' => null,
            'supplierInventory' => $supplierId === null ? null : $query->supplierInventory($supplierId, $locationId),
        ]);
    }

    public function printMovements(Request $request, InventoryMovementQueryInterface $query): \Illuminate\Http\Response
    {
        Gate::authorize('inventory.entries.view');
        $filters = $this->filters($request, false);
        $rows = $query->entries([...$filters, 'all' => true])['data'];
        $meta = $this->printScope($filters, $query);
        $meta += [
            'Vista' => match ($filters['scope']) {
                'purchases' => 'Compras',
                'exits' => 'Órdenes de salida',
                default => 'Todos los movimientos',
            },
            'Búsqueda' => $filters['search'] ?: 'Todas',
            'Motivo' => InventoryPrintDocument::label($filters['reason'] ?: 'all'),
            'Estado' => InventoryPrintDocument::label($filters['status'] ?: 'all'),
            'Registros' => count($rows),
        ];
        return InventoryPrintDocument::render('Reporte de movimientos de inventario', $meta, [
            InventoryPrintDocument::table(['No.', 'Fecha', 'Tipo / motivo', 'Referencia', 'Proveedor', 'Estado', 'Líneas', 'Costo total (L)', 'Usuario'],
                array_map(fn ($r) => [$r['id'], InventoryPrintDocument::date($r['document_date']), InventoryPrintDocument::label($r['direction']).' / '.InventoryPrintDocument::label($r['reason']), $r['reference'], $r['supplier'], InventoryPrintDocument::label($r['status']), $r['line_count'], InventoryPrintDocument::decimal($r['total_cost']), $r['creator']], $rows)),
        ], landscape: true);
    }

    public function printKardex(Request $request, InventoryMovementQueryInterface $query): \Illuminate\Http\Response
    {
        Gate::authorize('inventory.kardex.view');
        $view = $request->validate(['view' => ['nullable', Rule::in(['product', 'supplier'])]])['view'] ?? 'product';
        if ($view === 'supplier') {
            $data = $request->validate([
                'supplier_id' => ['required', 'integer', Rule::exists('inventory_suppliers', 'id')],
                'location_id' => ['nullable', 'integer', Rule::exists('inventory_locations', 'id')],
                'inventory_search' => ['nullable', 'string', 'max:150'],
            ]);
            $supplierId = (int) $data['supplier_id'];
            $locationId = isset($data['location_id']) ? (int) $data['location_id'] : null;
            $name = $this->optionName($query, 'suppliers', $supplierId);
            $search = trim((string) ($data['inventory_search'] ?? ''));
            $normalize = fn ($v) => mb_strtolower(Str::ascii((string) $v));
            $terms = preg_split('/\s+/u', $normalize($search), -1, PREG_SPLIT_NO_EMPTY);
            $products = array_values(array_filter($query->supplierInventory($supplierId, $locationId), function ($p) use ($terms, $normalize) {
                $haystack = $normalize(implode(' ', [$p['sku'], $p['name'], $p['description'], $p['category'], $p['supplier_sku'], ...$p['attributes']]));
                foreach ($terms as $term) if (! str_contains($haystack, $term)) return false;
                return true;
            }));
            return InventoryPrintDocument::render('Inventario por proveedor', [
                'Proveedor' => $name, 'Ubicación' => $this->optionName($query, 'locations', $locationId), 'Búsqueda' => $search ?: 'Todos', 'Productos' => count($products),
            ], [InventoryPrintDocument::table(['SKU', 'Producto', 'Categoría', 'Unidad', 'Existencia actual', 'Código proveedor'], array_map(fn ($p) => [$p['sku'], $p['name'], $p['category'], $p['unit'], InventoryPrintDocument::decimal($p['quantity']), $p['supplier_sku']], $products))], landscape: true, footer: 'Existencia total de los productos asociados al proveedor en la ubicación consultada.');
        }
        $filters = $this->filters($request, true);
        abort_if($filters['product_id'] === null, 422, 'Selecciona un producto.');
        $ledger = $query->kardex([...$filters, 'all' => true]);
        abort_if($ledger === null, 404);
        $s = $ledger['summary'];
        return InventoryPrintDocument::render('Kardex valorizado por producto', [
            ...$this->printScope($filters, $query), 'Unidad de control' => $ledger['product']['unit'], 'Registros' => $ledger['rows']['total'],
        ], [
            InventoryPrintDocument::table(['Saldo anterior', 'Entradas', 'Salidas', 'Saldo al cierre', 'Existencia actual'], [[...array_map([InventoryPrintDocument::class, 'decimal'], [$s['opening'], $s['incoming'], $s['outgoing'], $s['closing'], $s['current']])]], 'Resumen del período'),
            InventoryPrintDocument::table(['Confirmación', 'Mov.', 'Motivo / referencia', 'Ubicación', 'Entrada', 'Salida', 'Saldo', 'Costo total (L)', 'Costo promedio (L)'], array_map(fn ($r) => [InventoryPrintDocument::date($r['posted_at']), $r['movement_id'], InventoryPrintDocument::label($r['reason'])."\n".($r['reference'] ?? '—'), $r['warehouse'].' / '.$r['location'], $r['direction'] === 'inbound' ? InventoryPrintDocument::decimal($r['base_quantity']) : '—', $r['direction'] === 'outbound' ? InventoryPrintDocument::decimal($r['base_quantity']) : '—', InventoryPrintDocument::decimal($r['running_balance']), InventoryPrintDocument::decimal($r['total_cost']), InventoryPrintDocument::decimal($r['average_cost_after'])], $ledger['rows']['data']), 'Movimientos'),
        ], landscape: true, footer: 'El saldo al cierre puede diferir de la existencia actual si el período es histórico.');
    }

    public function printMovement(Request $request, InventoryMovementQueryInterface $query, int $movementId): \Illuminate\Http\Response
    {
        $movement = DB::table('inventory_movements')->where('id', $movementId)->first();
        abort_if($movement === null, 404);
        $this->authorizeReceipt($request, $movement);
        if ($movement->reason === 'transfer') {
            $transfer = DB::table('inventory_transfers')->where('outbound_movement_id', $movementId)->orWhere('inbound_movement_id', $movementId)->first();
            if ($transfer) return $this->printTransfer($request, $query, (int) $transfer->id);
        }
        $entry = $query->entry($movementId, 1, true);
        abort_if($entry === null, 404);
        $header = $entry['header'];
        $incoming = $header['direction'] === 'inbound';
        $meta = [
            'Documento' => 'MOV-'.$movementId, 'Fecha' => InventoryPrintDocument::date($header['document_date']),
            'Estado' => InventoryPrintDocument::label($header['status']), 'Motivo' => InventoryPrintDocument::label($header['reason']),
            'Referencia' => $header['reference'], 'Proveedor' => $header['supplier'], 'Registrado por' => $header['creator'],
            'Confirmado por' => $header['poster'], 'Confirmación' => InventoryPrintDocument::date($header['posted_at']),
        ];
        if (!$incoming) $meta += ['Solicitado por' => $movement->requested_by ?? null, 'Cliente' => $movement->customer_name ?? null, 'Domicilio' => $movement->customer_address ?? null];
        if ($header['status'] === 'cancelled') $meta += ['Anulado por' => $header['canceller'], 'Fecha anulación' => InventoryPrintDocument::date($header['cancelled_at']), 'Motivo anulación' => $header['cancellation_reason']];
        // Las salidas incluyen cantidades; el costo interno no se imprime en el comprobante de entrega al cliente.
        $columns = ['SKU / producto', 'Bodega / ubicación', 'Cantidad', 'Unidad', 'Cantidad base'];
        if ($incoming) $columns = [...$columns, 'Costo unit. (L)', 'Total (L)'];
        $rows = array_map(function ($r) use ($incoming) {
            $row = [$r['sku']."\n".$r['product'], $r['warehouse'].' / '.$r['location'], InventoryPrintDocument::decimal($r['quantity']), $r['unit'], InventoryPrintDocument::decimal($r['base_quantity']).' '.$r['base_unit']];
            return $incoming ? [...$row, InventoryPrintDocument::decimal($r['unit_cost']), InventoryPrintDocument::decimal($r['total_cost'])] : $row;
        }, $entry['lines']['data']);
        if ($incoming) $meta['Costo total (L)'] = InventoryPrintDocument::decimal($entry['total_cost']);
        return InventoryPrintDocument::render($incoming ? 'Comprobante de entrada' : 'Comprobante de salida', $meta, [InventoryPrintDocument::table($columns, $rows)], ['Entregó', 'Recibió', 'Autorizó'], $header['notes']);
    }

    public function printTransfer(Request $request, InventoryMovementQueryInterface $query, int $transferId): \Illuminate\Http\Response
    {
        $transfer = DB::table('inventory_transfers')->where('id', $transferId)->first();
        abort_if($transfer === null, 404);
        abort_unless(Gate::allows('inventory.entries.view') || (Gate::allows('inventory.transfers.create') && (int) $transfer->created_by === (int) $request->user()->getAuthIdentifier()), 403);
        $out = $query->entry((int) $transfer->outbound_movement_id, 1, true);
        $in = $query->entry((int) $transfer->inbound_movement_id, 1, true);
        abort_if(!$out || !$in, 404);
        $rows = [];
        foreach ([$out, $in] as $entry) {
            foreach ($entry['lines']['data'] as $r) $rows[] = [InventoryPrintDocument::label($entry['header']['direction']), $r['sku']."\n".$r['product'], $r['warehouse'].' / '.$r['location'], InventoryPrintDocument::decimal($r['base_quantity']), $r['base_unit']];
        }
        return InventoryPrintDocument::render('Comprobante de traslado de existencias', [
            'Documento' => 'TRA-'.$transferId, 'Fecha' => InventoryPrintDocument::date((string) $transfer->document_date), 'Referencia' => $transfer->reference,
            'Responsable' => $transfer->responsible_name ?? $out['header']['creator'], 'Registrado por' => $out['header']['creator'],
            'Movimiento salida' => '#'.$transfer->outbound_movement_id.' · '.InventoryPrintDocument::label($out['header']['status']),
            'Movimiento entrada' => '#'.$transfer->inbound_movement_id.' · '.InventoryPrintDocument::label($in['header']['status']),
        ], [InventoryPrintDocument::table(['Operación', 'SKU / producto', 'Ubicación', 'Cantidad', 'Unidad'], $rows)], ['Entregó en origen', 'Recibió en destino', 'Autorizó'], $transfer->notes);
    }

    private function authorizeReceipt(Request $request, object $movement): void
    {
        if (Gate::allows('inventory.entries.view')) return;
        $permissions = $movement->reason === 'transfer' ? ['inventory.transfers.create'] : ($movement->direction === 'inbound' ? ['inventory.entries.create', 'inventory.entries.post'] : ['inventory.exits.create', 'inventory.exits.post']);
        abort_unless((int) $movement->created_by === (int) $request->user()->getAuthIdentifier() && Gate::allows($permissions[0]) && (count($permissions) === 1 || Gate::allows($permissions[1])), 403);
    }

    private function optionName(InventoryMovementQueryInterface $query, string $type, ?int $id): string
    {
        if ($id === null) return 'Todas';
        return collect($query->options()[$type])->firstWhere('id', $id)['name'] ?? "#$id";
    }

    private function printScope(array $filters, InventoryMovementQueryInterface $query): array
    {
        return [
            'Desde' => $filters['from'] ? InventoryPrintDocument::date($filters['from']) : 'Sin límite',
            'Hasta' => $filters['to'] ? InventoryPrintDocument::date($filters['to']) : 'Sin límite',
            'Producto' => $this->optionName($query, 'products', $filters['product_id']),
            'Ubicación' => $this->optionName($query, 'locations', $filters['location_id']),
            ...isset($filters['supplier_id']) ? ['Proveedor' => $this->optionName($query, 'suppliers', $filters['supplier_id'])] : [],
        ];
    }

    private function filters(Request $request, bool $kardex): array
    {
        $rules = [
            'from' => [
                'nullable',
                'date_format:Y-m-d',
                'before_or_equal:9998-12-31',
            ],
            'to' => [
                'nullable',
                'date_format:Y-m-d',
                'before_or_equal:9998-12-31',
            ],
            'product_id' => [
                'nullable',
                'integer',
                'min:1',
                Rule::exists('inventory_products', 'id'),
            ],
            'location_id' => [
                'nullable',
                'integer',
                'min:1',
                Rule::exists('inventory_locations', 'id'),
            ],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ];

        if ($request->filled('from')) {
            $rules['to'][] = 'after_or_equal:from';
        }

        if (! $kardex) {
            $rules['scope'] = ['nullable', Rule::in(['all', 'purchases', 'exits'])];
            $rules['search'] = ['nullable', 'string', 'max:100'];
            $rules['status'] = [
                'nullable',
                Rule::in(['draft', 'posted', 'cancelled']),
            ];
            $rules['reason'] = [
                'nullable',
                Rule::in(['purchase', 'initial_balance', 'sale', 'work_order', 'production', 'internal_consumption', 'waste', 'adjustment', 'transfer']),
            ];
            $rules['supplier_id'] = [
                'nullable',
                'integer',
                'min:1',
                Rule::exists('inventory_suppliers', 'id'),
            ];
        }

        $data = $request->validate($rules, [
            'to.after_or_equal' => __('inventory.validation.end_date'),
        ]);

        $data = array_replace([
            'from' => null,
            'to' => null,
            'product_id' => null,
            'location_id' => null,
            'page' => 1,
        ], $data);

        if (! $kardex) {
            $data = array_replace([
                'scope' => 'all',
                'search' => '',
                'status' => '',
                'reason' => '',
                'supplier_id' => null,
            ], $data);
        }

        foreach (['product_id', 'location_id', 'supplier_id'] as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = isset($data[$key])
                    ? (int) $data[$key]
                    : null;
            }
        }

        $data['page'] = (int) ($data['page'] ?? 1);

        if (! $kardex) {
            $data['scope'] ??= 'all';
            abort_if($data['scope'] !== 'all' && ! $request->user()->hasRole('Administrador'), 403);
            $data['search'] = trim((string) ($data['search'] ?? ''));

            if ($data['scope'] === 'purchases') {
                $data['reason'] = 'purchase';
            } elseif ($data['scope'] === 'exits') {
                $data['supplier_id'] = null;

                if (in_array($data['reason'], ['purchase', 'initial_balance', 'transfer'], true)) {
                    $data['reason'] = '';
                }
            }
        }

        return $data;
    }
}


