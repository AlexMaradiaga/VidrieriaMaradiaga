<?php

declare(strict_types=1);

namespace App\Modules\Inventory\UI\Http\Controllers;

use App\Http\Controllers\Controller;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class InventoryToolController extends Controller
{
    public function index(): Response
    {
        Gate::authorize('inventory.tools.view');

        $tools = $this->toolRows();
        $history = $this->historyRows();

        return Inertia::render('Inventory/Tools/Index', [
            'tools' => $tools,
            'history' => $history,
            'employees' => DB::table('employees')
                ->where('active', true)->whereNull('deleted_at')
                ->orderBy('first_name')->orderBy('last_name')
                ->get(['id', 'employee_code', 'first_name', 'last_name'])
                ->map(fn (object $employee): array => [
                    'id' => (int) $employee->id,
                    'name' => trim($employee->first_name.' '.$employee->last_name),
                    'code' => $employee->employee_code,
                ])->all(),
            'locations' => DB::table('inventory_locations as locations')
                ->join('inventory_warehouses as warehouses', 'warehouses.id', '=', 'locations.warehouse_id')
                ->where('locations.active', true)->whereNull('locations.deleted_at')
                ->where('warehouses.active', true)->whereNull('warehouses.deleted_at')
                ->orderBy('warehouses.name')->orderBy('locations.name')
                ->get(['locations.id', 'locations.name', 'warehouses.name as warehouse_name'])
                ->map(fn (object $location): array => [
                    'id' => (int) $location->id,
                    'name' => $location->warehouse_name.' / '.$location->name,
                ])->all(),
            'groups' => DB::table('inventory_tools')->whereNull('deleted_at')->whereNotNull('group_name')->distinct()->orderBy('group_name')->pluck('group_name'),
            'categories' => DB::table('inventory_tools')->whereNull('deleted_at')->whereNotNull('category')->distinct()->orderBy('category')->pluck('category'),
            'events' => DB::table('inventory_tool_events as e')->join('inventory_tools as t','t.id','=','e.tool_id')->join('users as u','u.id','=','e.user_id')->orderByDesc('e.id')->limit(100)->get(['e.*','t.code','t.name','u.name as user_name']),
            'today' => now()->toDateString(),
        ]);
    }

    private function toolRows(): array
    {
        $assignments = DB::table('inventory_tool_assignments as assignments')
            ->leftJoin('employees','employees.id','=','assignments.employee_id')
            ->whereNull('assignments.returned_at')->whereNull('assignments.closed_at')
            ->orderByDesc('assignments.id')
            ->get(['assignments.id','assignments.tool_id','assignments.employee_id','assignments.assigned_at','assignments.expected_return_at','assignments.condition_out','assignments.notes','assignments.external_borrower','employees.employee_code','employees.first_name','employees.last_name'])
            ->groupBy('tool_id')->map(fn ($rows) => $rows->first());
        $previous = DB::table('inventory_tool_assignments')->distinct()->pluck('tool_id')->mapWithKeys(fn ($id) => [(int)$id=>true]);
        return DB::table('inventory_tools as tools')
            ->leftJoin('inventory_locations as locations', 'locations.id', '=', 'tools.location_id')
            ->leftJoin('inventory_warehouses as warehouses', 'warehouses.id', '=', 'locations.warehouse_id')
            ->whereNull('tools.deleted_at')
            ->orderBy('tools.name')
            ->get(['tools.*','locations.name as location_name','warehouses.name as warehouse_name'])
            ->map(function (object $tool) use ($assignments,$previous): array {
                $assignment = $assignments->get($tool->id);

                return [
                    ...((array) $tool),
                    'id' => (int) $tool->id,
                    'location_id' => $tool->location_id === null ? null : (int) $tool->location_id,
                    'active' => (bool) $tool->active,
                    'replacement_required' => (bool) $tool->replacement_required,
                    'assignable' => self::isAssignable($tool) && $assignment === null,
                    'review_required' => str_contains((string)$tool->notes,'[REVISAR]'),
                    'initial_eligible' => $tool->active && $tool->distribution_type==='personal' && $tool->source_document!==null && !$previous->has((int)$tool->id),
                    'location' => $tool->warehouse_name === null
                        ? null
                        : $tool->warehouse_name.' / '.$tool->location_name,
                    'assignment' => $assignment === null ? null : [
                        'id' => (int) $assignment->id,
                        'employee' => $assignment->external_borrower ?? trim($assignment->first_name.' '.$assignment->last_name),
                        'external' => $assignment->external_borrower !== null,
                        'employee_code' => $assignment->employee_code,
                        'employee_id' => $assignment->employee_id === null ? null : (int) $assignment->employee_id,
                        'assigned_at' => (string) $assignment->assigned_at,
                        'expected_return_at' => $assignment->expected_return_at === null
                            ? null
                            : (string) $assignment->expected_return_at,
                        'condition_out' => $assignment->condition_out,
                        'notes' => $assignment->notes,
                    ],
                ];
            })->all();
    }

    private function historyRows(bool $all = false, ?int $assignmentId = null): array
    {
        return DB::table('inventory_tool_assignments as assignments')
            ->join('inventory_tools as tools', 'tools.id', '=', 'assignments.tool_id')
            ->leftJoin('employees', 'employees.id', '=', 'assignments.employee_id')
            ->join('users as assigners', 'assigners.id', '=', 'assignments.assigned_by')
            ->leftJoin('users as returners', 'returners.id', '=', 'assignments.returned_by')
            ->whereNull('tools.deleted_at')
            ->when($assignmentId !== null, fn ($query) => $query->where('assignments.id', $assignmentId))
            ->orderByDesc('assignments.id')
            ->when(! $all, fn ($query) => $query->limit(100))
            ->get([
                'assignments.id', 'assignments.assigned_at',
                'assignments.expected_return_at', 'assignments.returned_at', 'assignments.closed_at', 'assignments.closure_reason',
                'assignments.condition_out', 'assignments.condition_return',
                'assignments.notes', 'assignments.external_borrower', 'assignments.distribution_type', 'tools.code as tool_code',
                'tools.name as tool_name', 'employees.employee_code',
                'employees.first_name', 'employees.last_name',
                'assigners.name as assigned_by_name',
                'returners.name as returned_by_name',
            ])->map(function (object $assignment): array {
                $returnedCondition = $assignment->condition_return === null
                    ? null
                    : (string) $assignment->condition_return;

                return [
                    'id' => (int) $assignment->id,
                    'tool' => $assignment->tool_code.' — '.$assignment->tool_name,
                    'employee' => $assignment->external_borrower ?? ($assignment->employee_code.' — '.trim(
                        $assignment->first_name.' '.$assignment->last_name
                    )),
                    'external' => $assignment->external_borrower !== null,
                    'distribution_type' => $assignment->distribution_type,
                    'assigned_at' => (string) $assignment->assigned_at,
                    'expected_return_at' => $assignment->expected_return_at === null
                        ? null
                        : (string) $assignment->expected_return_at,
                    'closed_at' => $assignment->closed_at === null ? null : (string) $assignment->closed_at,
                    'closure_reason' => $assignment->closure_reason,
                    'returned_at' => $assignment->returned_at === null
                        ? null
                        : (string) $assignment->returned_at,
                    'condition_out' => (string) $assignment->condition_out,
                    'condition_return' => $returnedCondition,
                    'deteriorated' => $returnedCondition !== null
                        && self::conditionRank($returnedCondition)
                            > self::conditionRank((string) $assignment->condition_out),
                    'notes' => $assignment->notes,
                    'assigned_by' => $assignment->assigned_by_name,
                    'returned_by' => $assignment->returned_by_name,
                ];
            })->all();
    }

    private function inventoryDisplayStatus(array $item): string
    {
        return match (true) {
            in_array($item['status'], ['lost', 'damaged', 'maintenance'], true) => $item['status'],
            $item['assignment'] !== null || $item['status'] === 'assigned' => $item['distribution_type'] === 'reserve' ? 'loaned' : 'assigned',
            !$item['active'] => 'inactive',
            $item['distribution_type'] === 'workshop' => 'workshop',
            $item['assignable'] => 'available',
            default => 'blocked',
        };
    }

    private function inventoryResponsibleGroup(array $item): array
    {
        $assignment = $item['assignment'];
        if ($assignment && $assignment['external']) {
            return ['external:'.$assignment['employee'], $assignment['employee'].' (Subcontratista)'];
        }
        if (($assignment['employee_id'] ?? null) !== null) {
            return ['employee:'.$assignment['employee_id'], $assignment['employee']];
        }

        return match ($item['distribution_type']) {
            'workshop' => ['workshop', 'Taller · Herramientas fijas'],
            'reserve' => ['reserve', 'Reserva · Sin préstamo'],
            default => ['unassigned', 'Equipo personal sin responsable'],
        };
    }

    private function inventoryViewGroup(array $item, string $mode): array
    {
        if ($mode === 'state') {
            $status = $this->inventoryDisplayStatus($item);
            return [$status, InventoryPrintDocument::label($status)];
        }

        return $this->inventoryResponsibleGroup($item);
    }

    public function printInventory(Request $request): \Illuminate\Http\Response
    {
        Gate::authorize('inventory.tools.view');
        $filters = $request->validate([
            'distribution' => ['nullable', Rule::in(['all', 'personal', 'workshop', 'reserve'])],
            'availability' => ['nullable', Rule::in(['all', 'available', 'assigned', 'blocked', 'lost', 'replacement', 'review'])],
            'search' => ['nullable', 'string', 'max:250'],
            'group_name' => ['nullable','string','max:120'],
            'category' => ['nullable','string','max:100'],
            'employee_id' => ['nullable','integer','exists:employees,id'],
            'view_group' => ['nullable', Rule::in(['responsible', 'state'])],
            'view_key' => ['nullable', 'string', 'max:250'],
        ]);
        $distribution = $filters['distribution'] ?? 'all';
        $availability = $filters['availability'] ?? 'all';
        $search = trim((string) ($filters['search'] ?? ''));
        $mode = $filters['view_group'] ?? 'responsible';
        $groupKey = $filters['view_key'] ?? null;
        $tools = array_values(array_filter($this->toolRows(), function ($item) use ($distribution, $availability, $search, $filters, $mode, $groupKey) {
            if ($groupKey !== null && $this->inventoryViewGroup($item, $mode)[0] !== $groupKey) return false;
            if (!empty($filters['group_name']) && $item['group_name'] !== $filters['group_name']) return false;
            if (!empty($filters['category']) && $item['category'] !== $filters['category']) return false;
            if (!empty($filters['employee_id']) && ($item['assignment']['employee_id'] ?? null) !== (int)$filters['employee_id']) return false;
            if ($availability === 'review' && !$item['review_required']) return false;
            if ($availability === 'lost' && $item['status'] !== 'lost') return false;
            if ($availability === 'replacement' && !$item['replacement_required']) return false;
            if ($distribution !== 'all' && $item['distribution_type'] !== $distribution) return false;
            if ($availability === 'available' && !$item['assignable']) return false;
            if ($availability === 'assigned' && !$item['assignment'] && $item['status'] !== 'assigned') return false;
            if ($availability === 'blocked' && !in_array($item['status'], ['damaged', 'maintenance', 'lost'], true)) return false;
            $haystack = implode(' ', array_filter([$item['code'], $item['name'], $item['brand'], $item['model'], $item['serial_number'], $item['location'], $item['assignment']['employee'] ?? null]));
            return $search === '' || str_contains(mb_strtolower($haystack), mb_strtolower($search));
        }));
        usort($tools, function ($a, $b) use ($mode) {
            $ga = $this->inventoryViewGroup($a, $mode);
            $gb = $this->inventoryViewGroup($b, $mode);
            return strnatcasecmp($ga[1], $gb[1])
                ?: strcmp($ga[0], $gb[0])
                ?: strnatcasecmp($a['name'], $b['name'])
                ?: strcmp($a['code'], $b['code']);
        });
        $groupLabel = $groupKey === null ? 'Todos' : ($tools ? $this->inventoryViewGroup($tools[0], $mode)[1] : 'Sin coincidencias');
        $columns = ['Código', 'Herramienta', 'Cajón / grupo', 'Categoría', 'Marca / modelo / serie', 'Distribución', 'Ubicación', 'Estado', 'Condición', 'Responsable', 'Devolución prevista'];
        $groups = [];
        foreach ($tools as $item) {
            [$key, $label] = $this->inventoryViewGroup($item, $mode);
            $groups[$key] ??= ['label' => $label, 'rows' => []];
            $status = $this->inventoryDisplayStatus($item);
            $assignment = $item['assignment'];
            $groups[$key]['rows'][] = [$item['code'], $item['name'], $item['group_name'], $item['category'], implode(' / ', array_filter([$item['brand'], $item['model'], $item['serial_number']])), InventoryPrintDocument::label($item['distribution_type']), $item['location'], InventoryPrintDocument::label($status), InventoryPrintDocument::label($item['condition']).($item['replacement_required'] ? ' / Reemplazo pendiente' : ''), $assignment ? $assignment['employee'].($assignment['external'] ? ' (Subcontratista)' : '') : null, $assignment ? InventoryPrintDocument::date($assignment['expected_return_at']) : null];
        }
        $sections = array_map(fn ($group) => InventoryPrintDocument::table($columns, $group['rows'], $group['label'].' · '.count($group['rows']).' herramientas'), array_values($groups));
        if (!$sections) $sections[] = InventoryPrintDocument::table($columns, [], 'Sin coincidencias');
        return InventoryPrintDocument::render('Inventario de herramientas', [
            'Agrupación' => $mode === 'state' ? 'Por estado' : 'Por responsable',
            'Grupo consultado' => $groupLabel,
            'Distribución' => InventoryPrintDocument::label($distribution),
            'Disponibilidad' => match ($availability) {'available' => 'Disponibles para asignar', 'assigned' => 'Asignadas o prestadas', 'blocked' => 'No disponibles', 'lost' => 'Extraviadas', 'replacement' => 'Por reemplazar', 'review' => 'Pendientes de revisión', default => 'Todo el inventario'},
            'Empleado' => empty($filters['employee_id']) ? 'Todos' : (function () use ($filters) { $e=DB::table('employees')->where('id',$filters['employee_id'])->first(['first_name','last_name']); return $e ? trim($e->first_name.' '.$e->last_name) : '—'; })(),
            'Cajón / grupo' => $filters['group_name'] ?? 'Todos', 'Categoría' => $filters['category'] ?? 'Todas', 'Búsqueda' => $search ?: 'Todas', 'Herramientas' => count($tools), 'Grupos' => count($groups),
        ], $sections, ['Responsable de inventario', 'Revisó'], landscape: true);
    }

    public function printHistory(): \Illuminate\Http\Response
    {
        Gate::authorize('inventory.tools.view');
        $history = $this->historyRows(true);
        return InventoryPrintDocument::render('Historial de asignaciones y devoluciones', ['Registros' => count($history)], [
            InventoryPrintDocument::table(['No.', 'Herramienta / distribución', 'Responsable', 'Entrega', 'Prevista', 'Devolución', 'Condiciones', 'Registrado por', 'Observaciones'], array_map(fn ($r) => [
                $r['id'], $r['tool']."\n".InventoryPrintDocument::label($r['distribution_type']), $r['employee'].($r['external'] ? ' (Subcontratista)' : ''), InventoryPrintDocument::date($r['assigned_at']), InventoryPrintDocument::date($r['expected_return_at']), $r['returned_at'] ? InventoryPrintDocument::date($r['returned_at']) : ($r['closed_at'] ? 'Cierre por extravío: '.InventoryPrintDocument::date($r['closed_at']) : 'Pendiente'), InventoryPrintDocument::label($r['condition_out']).' → '.InventoryPrintDocument::label($r['condition_return']).($r['deteriorated'] ? ' (Deterioro)' : ''), $r['assigned_by'].($r['returned_by'] ? ' / '.$r['returned_by'] : ''), trim((string)$r['notes'].' '.(string)$r['closure_reason']),
            ], $history)),
        ], landscape: true);
    }

    public function printReceipt(int $assignmentId, string $type): \Illuminate\Http\Response
    {
        Gate::authorize('inventory.tools.view');
        abort_unless(in_array($type, ['delivery', 'return'], true), 404);
        $row = $this->historyRows(true, $assignmentId)[0] ?? null;
        abort_if(!$row || ($type === 'return' && !$row['returned_at']), 404);
        $returning = $type === 'return';
        $meta = [
            'Documento' => ($returning ? 'DEV-' : 'ENT-').$assignmentId,
            'Responsable' => $row['employee'], 'Tipo de responsable' => $row['external'] ? 'Subcontratista' : 'Empleado',
            'Fecha de entrega' => InventoryPrintDocument::date($row['assigned_at']), 'Devolución prevista' => InventoryPrintDocument::date($row['expected_return_at']),
            'Entregó (registro)' => $row['assigned_by'],
        ];
        if ($returning) $meta += ['Fecha de devolución' => InventoryPrintDocument::date($row['returned_at']), 'Recibió (registro)' => $row['returned_by'], 'Deterioro detectado' => $row['deteriorated'] ? 'Sí' : 'No'];
        $tool = DB::table('inventory_tool_assignments as a')->join('inventory_tools as t', 't.id', '=', 'a.tool_id')->where('a.id', $assignmentId)->first(['t.brand', 't.model', 't.serial_number']);
        $columns = ['Herramienta', 'Marca / modelo / serie', 'Distribución al entregar', 'Condición de entrega'];
        $values = [$row['tool'], implode(' / ', array_filter([$tool->brand, $tool->model, $tool->serial_number])), InventoryPrintDocument::label($row['distribution_type']), InventoryPrintDocument::label($row['condition_out'])];
        if ($returning) { $columns[] = 'Condición de devolución'; $values[] = InventoryPrintDocument::label($row['condition_return']); }
        $notes = (string) ($row['notes'] ?? '');
        if (!$returning) $notes = explode('Observación de devolución:', $notes, 2)[0];
        return InventoryPrintDocument::render($returning ? 'Comprobante de devolución de herramienta' : 'Comprobante de entrega de herramienta', $meta, [
            InventoryPrintDocument::table($columns, [$values]),
        ], $returning ? ['Firma de quien devuelve', 'Firma de quien recibe'] : ['Firma de quien entrega', 'Firma del responsable'], trim($notes) ?: null, footer: $returning ? 'La condición de retorno corresponde al registro de devolución.' : 'El responsable se compromete a custodiar y devolver la herramienta; la firma acredita su recepción.');
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('inventory.tools.manage');
        $data = $request->validate([
            'code' => ['required', 'string', 'max:50', 'unique:inventory_tools,code'],
            'name' => ['required', 'string', 'max:180'],
            'distribution_type' => ['sometimes', 'required', Rule::in(['personal', 'workshop', 'reserve'])],
            'brand' => ['nullable', 'string', 'max:100'],
            'model' => ['nullable', 'string', 'max:100'],
            'serial_number' => ['nullable', 'string', 'max:100'],
            'condition' => ['required', Rule::in(['good', 'fair', 'damaged', 'maintenance', 'lost'])],
            'group_name' => ['nullable','string','max:120'],
            'category' => ['nullable','string','max:100'],
            'replacement_required' => ['sometimes','boolean'],
            'location_id' => ['nullable', 'integer', 'exists:inventory_locations,id'],
            'description' => ['nullable', 'string', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        DB::table('inventory_tools')->insert([
            ...$data,
            'status' => in_array($data['condition'], ['damaged', 'maintenance', 'lost'], true)
                ? $data['condition']
                : 'available',
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return back()->with('success', 'Herramienta registrada correctamente.');
    }

    public function assign(Request $request, int $toolId): RedirectResponse
    {
        Gate::authorize('inventory.tools.assign');
        $data = $request->validate([
            'employee_id' => ['nullable', 'required_without:external_borrower', 'prohibits:external_borrower', 'integer', 'exists:employees,id'],
            'external_borrower' => ['nullable', 'required_without:employee_id', 'prohibits:employee_id', 'string', 'max:180'],
            'assigned_at' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'expected_return_at' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:assigned_at'],
            'condition_out' => ['required', Rule::in(['good', 'fair'])],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            DB::transaction(function () use ($data, $request, $toolId): void {
                if (!empty($data['employee_id']) && !DB::table('employees')->where('id',$data['employee_id'])->where('active',true)->whereNull('deleted_at')->lockForUpdate()->first()) {
                    throw new DomainException('Selecciona un empleado activo.');
                }
                $tool = DB::table('inventory_tools')
                    ->where('id', $toolId)->whereNull('deleted_at')
                    ->lockForUpdate()->first();

                if ($tool === null || ! self::isAssignable($tool)) {
                    throw new DomainException('La herramienta no está disponible para asignación.');
                }

                $externalBorrower = trim((string) ($data['external_borrower'] ?? ''));
                $employeeId = $data['employee_id'] ?? null;

                if ($externalBorrower !== '') {
                    if ($tool->distribution_type !== 'reserve' || $employeeId !== null) {
                        throw new DomainException('Solo las herramientas de reserva pueden prestarse a subcontratistas.');
                    }
                } elseif ($employeeId === null || ! DB::table('employees')
                    ->where('id', $employeeId)->where('active', true)
                    ->whereNull('deleted_at')->lockForUpdate()->first()) {
                    throw new DomainException('Selecciona un empleado activo o un subcontratista válido.');
                }

                $hasOpenAssignment = DB::table('inventory_tool_assignments')
                    ->where('tool_id', $toolId)->whereNull('returned_at')->whereNull('closed_at')
                    ->lockForUpdate()->exists();

                if ($hasOpenAssignment) {
                    throw new DomainException('La herramienta ya tiene una asignación activa.');
                }

                $now = now();
                DB::table('inventory_tool_assignments')->insert([
                    ...$data,
                    'tool_id' => $toolId,
                    'employee_id' => $employeeId,
                    'external_borrower' => $externalBorrower === '' ? null : $externalBorrower,
                    'distribution_type' => $tool->distribution_type,
                    'assigned_by' => (int) $request->user()->getAuthIdentifier(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                DB::table('inventory_tools')->where('id', $toolId)
                    ->update(['status' => 'assigned', 'updated_at' => $now]);
            }, 5);
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['tool' => $exception->getMessage()]);
        }

        return back()->with('success', 'Entrega de herramienta registrada correctamente.');
    }

    public function returnTool(Request $request, int $toolId): RedirectResponse
    {
        Gate::authorize('inventory.tools.assign');
        $data = $request->validate([
            'assignment_id' => ['required', 'integer', 'min:1'],
            'returned_at' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'condition_return' => ['required', Rule::in(['good', 'fair', 'damaged', 'maintenance'])],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $deterioration = null;

        try {
            DB::transaction(function () use ($data, $request, $toolId, &$deterioration): void {
                $tool = DB::table('inventory_tools')
                    ->where('id', $toolId)->whereNull('deleted_at')
                    ->lockForUpdate()->first();

                if ($tool === null) {
                    throw new DomainException('La herramienta no existe.');
                }

                $assignment = DB::table('inventory_tool_assignments')
                    ->where('tool_id', $toolId)->where('id', $data['assignment_id'])
                    ->whereNull('returned_at')->whereNull('closed_at')->lockForUpdate()->first();

                if ($assignment === null) {
                    throw new DomainException('La asignación ya fue devuelta o cambió. Actualiza el listado antes de recibir la herramienta.');
                }

                if ($data['returned_at'] < substr((string) $assignment->assigned_at, 0, 10)) {
                    throw new DomainException('La fecha de devolución no puede ser anterior a la asignación.');
                }

                if ($tool->status === 'lost' && trim((string)($data['notes'] ?? '')) === '') {
                    throw new DomainException('Confirma en las notas cómo se recuperó la herramienta extraviada.');
                }

                if (
                    self::conditionRank($data['condition_return'])
                    > self::conditionRank((string) $assignment->condition_out)
                ) {
                    if (trim((string) ($data['notes'] ?? '')) === '') {
                        throw new DomainException(
                            'Describe la avería o diferencia encontrada al recibir la herramienta.'
                        );
                    }

                    $deterioration = sprintf(
                        'ALERTA: la herramienta salió en condición %s y regresó en condición %s.',
                        self::conditionLabel((string) $assignment->condition_out),
                        self::conditionLabel($data['condition_return']),
                    );
                }

                $previousNotes = trim((string) ($assignment->notes ?? ''));
                $returnNotes = trim((string) ($data['notes'] ?? ''));
                $notes = $returnNotes === ''
                    ? $previousNotes
                    : trim($previousNotes."\nObservación de devolución: ".$returnNotes);

                $now = now();
                DB::table('inventory_tool_assignments')->where('id', $assignment->id)->update([
                    'returned_at' => $data['returned_at'],
                    'condition_return' => $data['condition_return'],
                    'notes' => $notes === '' ? null : $notes,
                    'returned_by' => (int) $request->user()->getAuthIdentifier(),
                    'updated_at' => $now,
                ]);

                $status = in_array($data['condition_return'], ['damaged', 'maintenance', 'lost'], true)
                    ? $data['condition_return']
                    : 'available';
                DB::table('inventory_tools')->where('id', $toolId)->update([
                    'condition' => $data['condition_return'],
                    'status' => $status,
                    'updated_at' => $now,
                ]);
            }, 5);
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['tool' => $exception->getMessage()]);
        }

        if ($deterioration !== null) {
            $isBlocked = in_array($data['condition_return'], ['damaged', 'maintenance', 'lost'], true);

            return back()->with('warning', $deterioration.($isBlocked ? ' La herramienta quedó bloqueada hasta revisión.' : ''));
        }

        return back()->with('success', 'Devolución registrada correctamente.');
    }

    public function updateStatus(Request $request, int $toolId): RedirectResponse
    {
        Gate::authorize('inventory.tools.manage');
        $data = $request->validate([
            'distribution_type' => ['sometimes', 'required', Rule::in(['personal', 'workshop', 'reserve'])],
            'condition' => ['required', Rule::in(['good', 'fair', 'damaged', 'maintenance', 'lost'])],
            'group_name' => ['nullable','string','max:120'],
            'category' => ['nullable','string','max:100'],
            'replacement_required' => ['sometimes','boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            DB::transaction(function () use ($data, $toolId, $request): void {
                $tool = DB::table('inventory_tools')
                    ->where('id', $toolId)->whereNull('deleted_at')
                    ->lockForUpdate()->first();

                if ($tool === null || ! $tool->active) {
                    throw new DomainException('La herramienta no existe o está inactiva.');
                }

                $hasOpenAssignment = DB::table('inventory_tool_assignments')
                    ->where('tool_id', $toolId)->whereNull('returned_at')->whereNull('closed_at')
                    ->lockForUpdate()->exists();

                if ($tool->status === 'assigned' || $hasOpenAssignment) {
                    throw new DomainException('No puedes cambiar el estado mientras la herramienta esté asignada.');
                }

                if (
                    in_array($tool->status, ['damaged', 'maintenance', 'lost'], true)
                    && in_array($data['condition'], ['good', 'fair'], true)
                    && trim((string) ($data['notes'] ?? '')) === ''
                ) {
                    throw new DomainException(
                        'Indica qué reparación, revisión o prueba permitió volver a habilitar la herramienta.'
                    );
                }

                if ($data['condition'] === 'lost' && trim((string)($data['notes'] ?? '')) === '') {
                    throw new DomainException('Indica las circunstancias del extravío.');
                }
                $status = in_array($data['condition'], ['damaged', 'maintenance', 'lost'], true)
                    ? $data['condition']
                    : 'available';

                $previousNotes = trim((string) ($tool->notes ?? ''));
                $statusNotes = trim((string) ($data['notes'] ?? ''));
                $notes = $statusNotes === ''
                    ? $previousNotes
                    : trim($previousNotes."\n".now()->toDateString().': '.$statusNotes);

                DB::table('inventory_tools')->where('id', $toolId)->update([
                    'distribution_type' => $data['distribution_type'] ?? $tool->distribution_type,
                    'group_name' => array_key_exists('group_name',$data) ? $data['group_name'] : $tool->group_name,
                    'category' => array_key_exists('category',$data) ? $data['category'] : $tool->category,
                    'replacement_required' => $data['replacement_required'] ?? $tool->replacement_required,
                    'condition' => $data['condition'],
                    'status' => $status,
                    'notes' => $notes === '' ? null : mb_substr($notes,0,1000),
                    'updated_at' => now(),
                ]);
                $this->event($toolId, (int)$request->user()->getAuthIdentifier(), 'status_updated', mb_substr($tool->status.' → '.$status.'; '.(string)($data['notes'] ?? ''),0,1000));
            }, 5);
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['tool' => $exception->getMessage()]);
        }

        return back()->with('success', 'Estado de la herramienta actualizado correctamente.');
    }

    public function batchRegister(Request $request): RedirectResponse
    {
        Gate::authorize('inventory.tools.manage');
        $data = $request->validate([
            'rows' => ['required','array','min:1','max:500'],
            'rows.*.code' => ['required','string','max:50','distinct:ignore_case','unique:inventory_tools,code'],
            'rows.*.name' => ['required','string','max:180'],
            'rows.*.brand' => ['nullable','string','max:100'],
            'rows.*.condition' => ['required',Rule::in(['good','fair','damaged','maintenance','lost'])],
            'rows.*.notes' => ['nullable','string','max:1000'],
            'rows.*.replacement_required' => ['sometimes','boolean'],
            'distribution_type' => ['required',Rule::in(['personal','workshop','reserve'])],
            'group_name' => ['required','string','max:120'],
            'category' => ['nullable','string','max:100'],
            'location_id' => ['nullable','integer','exists:inventory_locations,id'],
            'source_document' => ['required','string','max:200'],
            'source_date' => ['nullable','date_format:Y-m-d','before_or_equal:today'],
            'employee_id' => ['nullable','integer','exists:employees,id'],
        ]);
        $employeeId = $data['employee_id'] ?? null;
        if ($employeeId !== null) {
            Gate::authorize('inventory.tools.assign');
            if ($data['distribution_type'] !== 'personal') throw ValidationException::withMessages(['employee_id'=>'La custodia inicial corresponde solo a equipo personal.']);
        }
        DB::transaction(function () use ($data,$employeeId,$request): void {
            if ($employeeId !== null && !DB::table('employees')->where('id',$employeeId)->where('active',true)->whereNull('deleted_at')->lockForUpdate()->first()) {
                throw ValidationException::withMessages(['employee_id'=>'Selecciona un empleado activo.']);
            }
            $now = now();
            $userId = (int)$request->user()->getAuthIdentifier();
            foreach ($data['rows'] as $row) {
                $condition = $row['condition'];
                $status = in_array($condition,['damaged','maintenance','lost'],true) ? $condition : 'available';
                $id = (int) DB::table('inventory_tools')->insertGetId([
                    ...$row, 'distribution_type'=>$data['distribution_type'], 'group_name'=>$data['group_name'],
                    'category'=>$data['category'] ?? null, 'location_id'=>$data['location_id'] ?? null,
                    'source_document'=>$data['source_document'],'source_date'=>$data['source_date'] ?? null,
                    'status'=>$employeeId !== null && $status==='available' ? 'assigned' : $status,
                    'active'=>true,'created_at'=>$now,'updated_at'=>$now,
                ]);
                // Inventario inicial observado, no representa una nueva entrega física.
                if ($employeeId !== null) DB::table('inventory_tool_assignments')->insert([
                    'tool_id'=>$id,'employee_id'=>$employeeId,'assigned_at'=>$now->toDateString(),
                    'condition_out'=>$condition,'distribution_type'=>'personal','assigned_by'=>$userId,
                    'notes'=>'Custodia inicial registrada desde inventario revisado. No es una entrega física nueva.',
                    'created_at'=>$now,'updated_at'=>$now,
                ]);
                $this->event($id,$userId,'initial_inventory',$data['source_document']);
            }
        },5);
        return back()->with('success',count($data['rows']).' herramientas registradas.');
    }

    public function batchAssign(Request $request): RedirectResponse
    {
        Gate::authorize('inventory.tools.assign');
        $data = $request->validate([
            'tool_ids'=>['required','array','min:1','max:500'],
            'tool_ids.*'=>['required','integer','distinct','exists:inventory_tools,id'],
            'employee_id'=>['required','integer','exists:employees,id'],
            'assigned_at'=>['required','date_format:Y-m-d','before_or_equal:today'],
            'expected_return_at'=>['nullable','date_format:Y-m-d','after_or_equal:assigned_at'],
            'notes'=>['nullable','string','max:1000'],
            'initial_custody'=>['sometimes','boolean'],
        ]);
        DB::transaction(function () use ($data,$request): void {
            $employee = DB::table('employees')->where('id',$data['employee_id'])->where('active',true)->whereNull('deleted_at')->lockForUpdate()->first();
            if (!$employee) throw ValidationException::withMessages(['employee_id'=>'Selecciona un empleado activo.']);
            $initial = (bool)($data['initial_custody'] ?? false);
            if ($initial) Gate::authorize('inventory.tools.manage');
            $ids = array_map('intval',$data['tool_ids']); sort($ids);
            $now=now();
            foreach ($ids as $id) {
                $tool=DB::table('inventory_tools')->where('id',$id)->whereNull('deleted_at')->lockForUpdate()->first();
                $history = DB::table('inventory_tool_assignments')->where('tool_id',$id);
                $eligible = $initial
                    ? ($tool && $tool->active && $tool->distribution_type==='personal' && $tool->source_document!==null && !$history->exists() && in_array($tool->status,['available','damaged','maintenance','lost'],true))
                    : ($tool && self::isAssignable($tool) && !$history->whereNull('returned_at')->whereNull('closed_at')->exists());
                if (!$eligible) {
                    throw ValidationException::withMessages(['tool_ids'=>'Al menos una herramienta no está disponible. No se registró ninguna asignación.']);
                }
                DB::table('inventory_tool_assignments')->insert([
                    'tool_id'=>$id,'employee_id'=>$data['employee_id'],'assigned_at'=>$data['assigned_at'],
                    'expected_return_at'=>$data['expected_return_at'] ?? null,'condition_out'=>$tool->condition,
                    'distribution_type'=>$tool->distribution_type,'notes'=>$initial ? mb_substr('Regularización de custodia inicial; no representa nueva entrega. '.($data['notes'] ?? ''),0,1000) : ($data['notes'] ?? null),
                    'assigned_by'=>(int)$request->user()->getAuthIdentifier(),'created_at'=>$now,'updated_at'=>$now,
                ]);
                DB::table('inventory_tools')->where('id',$id)->update(['status'=>$initial && $tool->status!=='available' ? $tool->status : 'assigned','updated_at'=>$now]);
            }
        },5);
        return back()->with('success','Asignación múltiple registrada.');
    }

    public function reportLoss(Request $request, int $toolId): RedirectResponse
    {
        Gate::authorize('inventory.tools.manage');
        $data=$request->validate(['notes'=>['required','string','max:1000'],'close_custody'=>['sometimes','boolean']]);
        DB::transaction(function () use ($request,$toolId,$data): void {
            $tool=DB::table('inventory_tools')->where('id',$toolId)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_if(!$tool || !$tool->active,404);
            $assignment=DB::table('inventory_tool_assignments')->where('tool_id',$toolId)->whereNull('returned_at')->whereNull('closed_at')->lockForUpdate()->first();
            $actor=(int)$request->user()->getAuthIdentifier();
            if ($data['close_custody'] ?? false) {
                Gate::authorize('inventory.tools.assign');
                if (!$assignment || $tool->status !== 'lost') throw ValidationException::withMessages(['notes'=>'Primero registra el extravío. Luego puedes cerrar la custodia sin devolución física.']);
                DB::table('inventory_tool_assignments')->where('id',$assignment->id)->update(['closed_at'=>now(),'closed_by'=>$actor,'closure_reason'=>$data['notes'],'updated_at'=>now()]);
            } else {
                if ($tool->status === 'lost') throw ValidationException::withMessages(['notes'=>'Ya está registrada como extraviada.']);
                DB::table('inventory_tools')->where('id',$toolId)->update(['status'=>'lost','condition'=>'lost','updated_at'=>now()]);
            }
            $this->event($toolId,$actor,($data['close_custody'] ?? false) ? 'loss_closed' : 'loss_reported',$data['notes']);
        },5);
        return back()->with('success',($data['close_custody'] ?? false) ? 'Custodia cerrada por extravío, sin simular devolución.' : 'Extravío registrado. La herramienta queda bloqueada.');
    }

    public function replacement(Request $request, int $toolId): RedirectResponse
    {
        Gate::authorize('inventory.tools.manage');
        $data=$request->validate(['required'=>['required','boolean'],'notes'=>['required','string','max:1000']]);
        DB::transaction(function () use ($request,$toolId,$data): void {
            $tool=DB::table('inventory_tools')->where('id',$toolId)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_if(!$tool,404);
            DB::table('inventory_tools')->where('id',$toolId)->update(['replacement_required'=>$data['required'],'updated_at'=>now()]);
            $this->event($toolId,(int)$request->user()->getAuthIdentifier(),$data['required'] ? 'replacement_requested' : 'replacement_resolved',$data['notes']);
        },5);
        return back()->with('success','Seguimiento de reemplazo actualizado.');
    }

    private function event(int $toolId,int $userId,string $type,?string $notes): void
    {
        DB::table('inventory_tool_events')->insert(['tool_id'=>$toolId,'user_id'=>$userId,'event_type'=>$type,'notes'=>$notes,'created_at'=>now()]);
    }

    public function editMetadata(Request $request,int $toolId): RedirectResponse
    {
        Gate::authorize('inventory.tools.manage');
        $data=$request->validate([
            'name'=>['required','string','max:180'],'brand'=>['nullable','string','max:100'],
            'model'=>['nullable','string','max:100'],'serial_number'=>['nullable','string','max:100'],
            'location_id'=>['sometimes','nullable','integer'],
            'notes'=>['nullable','string','max:1000'],'resolve_review'=>['sometimes','boolean'],
            'resolution'=>['nullable','required_if:resolve_review,true','string','max:700'],
        ]);
        DB::transaction(function () use ($data,$request,$toolId): void {
            $tool=DB::table('inventory_tools')->where('id',$toolId)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_if(!$tool,404);
            $actor=(int)$request->user()->getAuthIdentifier();
            $changes = [];
            $eventNotes = 'Datos descriptivos actualizados; custodia y estado conservados.';
            if (array_key_exists('location_id', $data)) {
                $before = $tool->location_id === null ? null : (int) $tool->location_id;
                $after = $data['location_id'] === null ? null : (int) $data['location_id'];
                if ($before !== $after) {
                    $locations = DB::table('inventory_locations as locations')
                        ->join('inventory_warehouses as warehouses', 'warehouses.id', '=', 'locations.warehouse_id');
                    $newLocation = $after === null ? null : (clone $locations)
                        ->where('locations.id', $after)->where('locations.active', true)->whereNull('locations.deleted_at')
                        ->where('warehouses.active', true)->whereNull('warehouses.deleted_at')
                        ->first(['locations.name', 'warehouses.name as warehouse_name']);
                    if ($after !== null && $newLocation === null) {
                        throw ValidationException::withMessages(['location_id' => 'Selecciona una ubicación activa del inventario.']);
                    }
                    $oldLocation = $before === null ? null : (clone $locations)->where('locations.id', $before)
                        ->first(['locations.name', 'warehouses.name as warehouse_name']);
                    $oldLabel = $oldLocation ? $oldLocation->warehouse_name.' / '.$oldLocation->name : 'Sin ubicación';
                    $newLabel = $newLocation ? $newLocation->warehouse_name.' / '.$newLocation->name : 'Sin ubicación';
                    $changes['location_id'] = $after;
                    $eventNotes .= ' Ubicación: '.$oldLabel.' → '.$newLabel.'.';
                }
            }
            $notes=$data['notes'] ?? null;
            if ($data['resolve_review'] ?? false) {
                if (trim((string)($data['resolution']??''))==='') throw ValidationException::withMessages(['resolution'=>'Describe la verificación realizada.']);
                $this->event($toolId,$actor,'document_review_resolved',mb_substr('Observación original: '.(string)$tool->notes.' | Resolución: '.$data['resolution'],0,1000));
                $notes=trim(str_replace('[REVISAR]','',(string)$notes));
            } elseif (str_contains((string)$tool->notes,'[REVISAR]') && !str_contains((string)$notes,'[REVISAR]')) {
                $notes=mb_substr('[REVISAR] '.(string)$notes,0,1000);
            }
            DB::table('inventory_tools')->where('id',$toolId)->update([...$changes,'name'=>$data['name'],'brand'=>$data['brand']??null,'model'=>$data['model']??null,'serial_number'=>$data['serial_number']??null,'notes'=>$notes,'updated_at'=>now()]);
            $this->event($toolId,$actor,'metadata_updated',$eventNotes);
        },5);
        return back()->with('success','Datos de herramienta actualizados.');
    }

    private static function isAssignable(object $tool): bool
    {
        return (bool) $tool->active
            && in_array($tool->distribution_type, ['personal', 'reserve'], true)
            && $tool->status === 'available'
            && in_array($tool->condition, ['good', 'fair'], true);
    }

    private static function conditionRank(string $condition): int
    {
        return match ($condition) {
            'good' => 0,
            'fair' => 1,
            'maintenance' => 2,
            'damaged' => 3,
            'lost' => 4,
            default => 0,
        };
    }

    private static function conditionLabel(string $condition): string
    {
        return match ($condition) {
            'good' => 'buena',
            'fair' => 'regular',
            'maintenance' => 'mantenimiento',
            'damaged' => 'dañada',
            'lost' => 'extraviada',
            default => $condition,
        };
    }
}





