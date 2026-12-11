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
            'today' => now()->toDateString(),
        ]);
    }

    private function toolRows(): array
    {
        return DB::table('inventory_tools as tools')
            ->leftJoin('inventory_locations as locations', 'locations.id', '=', 'tools.location_id')
            ->leftJoin('inventory_warehouses as warehouses', 'warehouses.id', '=', 'locations.warehouse_id')
            ->whereNull('tools.deleted_at')
            ->orderBy('tools.name')
            ->get([
                'tools.*', 'locations.name as location_name',
                'warehouses.name as warehouse_name',
            ])->map(function (object $tool): array {
                $assignment = DB::table('inventory_tool_assignments as assignments')
                    ->leftJoin('employees', 'employees.id', '=', 'assignments.employee_id')
                    ->where('assignments.tool_id', $tool->id)
                    ->whereNull('assignments.returned_at')
                    ->orderByDesc('assignments.id')
                    ->first([
                        'assignments.id', 'assignments.assigned_at',
                        'assignments.expected_return_at', 'assignments.condition_out',
                        'assignments.notes', 'assignments.external_borrower', 'employees.employee_code',
                        'employees.first_name', 'employees.last_name',
                    ]);

                return [
                    ...((array) $tool),
                    'id' => (int) $tool->id,
                    'active' => (bool) $tool->active,
                    'assignable' => self::isAssignable($tool) && $assignment === null,
                    'location' => $tool->warehouse_name === null
                        ? null
                        : $tool->warehouse_name.' / '.$tool->location_name,
                    'assignment' => $assignment === null ? null : [
                        'id' => (int) $assignment->id,
                        'employee' => $assignment->external_borrower ?? trim($assignment->first_name.' '.$assignment->last_name),
                        'external' => $assignment->external_borrower !== null,
                        'employee_code' => $assignment->employee_code,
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
                'assignments.expected_return_at', 'assignments.returned_at',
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

    public function printInventory(Request $request): \Illuminate\Http\Response
    {
        Gate::authorize('inventory.tools.view');
        $filters = $request->validate([
            'distribution' => ['nullable', Rule::in(['all', 'personal', 'workshop', 'reserve'])],
            'availability' => ['nullable', Rule::in(['all', 'available', 'assigned', 'blocked'])],
            'search' => ['nullable', 'string', 'max:250'],
        ]);
        $distribution = $filters['distribution'] ?? 'all';
        $availability = $filters['availability'] ?? 'all';
        $search = trim((string) ($filters['search'] ?? ''));
        $tools = array_values(array_filter($this->toolRows(), function ($item) use ($distribution, $availability, $search) {
            if ($distribution !== 'all' && $item['distribution_type'] !== $distribution) return false;
            if ($availability === 'available' && !$item['assignable']) return false;
            if ($availability === 'assigned' && !$item['assignment'] && $item['status'] !== 'assigned') return false;
            if ($availability === 'blocked' && !in_array($item['status'], ['damaged', 'maintenance'], true)) return false;
            $haystack = implode(' ', array_filter([$item['code'], $item['name'], $item['brand'], $item['model'], $item['serial_number'], $item['location'], $item['assignment']['employee'] ?? null]));
            return $search === '' || str_contains(mb_strtolower($haystack), mb_strtolower($search));
        }));
        $rows = array_map(function ($item) {
            $status = match (true) {
                $item['assignment'] !== null || $item['status'] === 'assigned' => $item['distribution_type'] === 'reserve' ? 'loaned' : 'assigned',
                !$item['active'] => 'inactive',
                in_array($item['status'], ['damaged', 'maintenance'], true) => $item['status'],
                $item['distribution_type'] === 'workshop' => 'workshop',
                $item['assignable'] => 'available',
                default => 'blocked',
            };
            $assignment = $item['assignment'];
            return [$item['code'], $item['name'], implode(' / ', array_filter([$item['brand'], $item['model'], $item['serial_number']])), InventoryPrintDocument::label($item['distribution_type']), $item['location'], InventoryPrintDocument::label($status), InventoryPrintDocument::label($item['condition']), $assignment ? $assignment['employee'].($assignment['external'] ? ' (Subcontratista)' : '') : null, $assignment ? InventoryPrintDocument::date($assignment['expected_return_at']) : null];
        }, $tools);
        return InventoryPrintDocument::render('Inventario de herramientas', [
            'Distribución' => InventoryPrintDocument::label($distribution),
            'Disponibilidad' => match ($availability) {'available' => 'Disponibles para asignar', 'assigned' => 'Asignadas o prestadas', 'blocked' => 'Dañadas o en mantenimiento', default => 'Todo el inventario'},
            'Búsqueda' => $search ?: 'Todas', 'Herramientas' => count($rows),
        ], [InventoryPrintDocument::table(['Código', 'Herramienta', 'Marca / modelo / serie', 'Distribución', 'Ubicación', 'Estado', 'Condición', 'Responsable', 'Devolución prevista'], $rows)], ['Responsable de inventario', 'Revisó'], landscape: true);
    }

    public function printHistory(): \Illuminate\Http\Response
    {
        Gate::authorize('inventory.tools.view');
        $history = $this->historyRows(true);
        return InventoryPrintDocument::render('Historial de asignaciones y devoluciones', ['Registros' => count($history)], [
            InventoryPrintDocument::table(['No.', 'Herramienta / distribución', 'Responsable', 'Entrega', 'Prevista', 'Devolución', 'Condiciones', 'Registrado por', 'Observaciones'], array_map(fn ($r) => [
                $r['id'], $r['tool']."\n".InventoryPrintDocument::label($r['distribution_type']), $r['employee'].($r['external'] ? ' (Subcontratista)' : ''), InventoryPrintDocument::date($r['assigned_at']), InventoryPrintDocument::date($r['expected_return_at']), $r['returned_at'] ? InventoryPrintDocument::date($r['returned_at']) : 'Pendiente', InventoryPrintDocument::label($r['condition_out']).' → '.InventoryPrintDocument::label($r['condition_return']).($r['deteriorated'] ? ' (Deterioro)' : ''), $r['assigned_by'].($r['returned_by'] ? ' / '.$r['returned_by'] : ''), $r['notes'],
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
            'condition' => ['required', Rule::in(['good', 'fair', 'damaged', 'maintenance'])],
            'location_id' => ['nullable', 'integer', 'exists:inventory_locations,id'],
            'description' => ['nullable', 'string', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        DB::table('inventory_tools')->insert([
            ...$data,
            'status' => in_array($data['condition'], ['damaged', 'maintenance'], true)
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
                    ->whereNull('deleted_at')->exists()) {
                    throw new DomainException('Selecciona un empleado activo o un subcontratista válido.');
                }

                $hasOpenAssignment = DB::table('inventory_tool_assignments')
                    ->where('tool_id', $toolId)->whereNull('returned_at')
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
                    ->whereNull('returned_at')->lockForUpdate()->first();

                if ($assignment === null) {
                    throw new DomainException('La asignación ya fue devuelta o cambió. Actualiza el listado antes de recibir la herramienta.');
                }

                if ($data['returned_at'] < substr((string) $assignment->assigned_at, 0, 10)) {
                    throw new DomainException('La fecha de devolución no puede ser anterior a la asignación.');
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

                $status = in_array($data['condition_return'], ['damaged', 'maintenance'], true)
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
            $isBlocked = in_array($data['condition_return'], ['damaged', 'maintenance'], true);

            return back()->with('warning', $deterioration.($isBlocked ? ' La herramienta quedó bloqueada hasta revisión.' : ''));
        }

        return back()->with('success', 'Devolución registrada correctamente.');
    }

    public function updateStatus(Request $request, int $toolId): RedirectResponse
    {
        Gate::authorize('inventory.tools.manage');
        $data = $request->validate([
            'distribution_type' => ['sometimes', 'required', Rule::in(['personal', 'workshop', 'reserve'])],
            'condition' => ['required', Rule::in(['good', 'fair', 'damaged', 'maintenance'])],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            DB::transaction(function () use ($data, $toolId): void {
                $tool = DB::table('inventory_tools')
                    ->where('id', $toolId)->whereNull('deleted_at')
                    ->lockForUpdate()->first();

                if ($tool === null || ! $tool->active) {
                    throw new DomainException('La herramienta no existe o está inactiva.');
                }

                $hasOpenAssignment = DB::table('inventory_tool_assignments')
                    ->where('tool_id', $toolId)->whereNull('returned_at')
                    ->lockForUpdate()->exists();

                if ($tool->status === 'assigned' || $hasOpenAssignment) {
                    throw new DomainException('No puedes cambiar el estado mientras la herramienta esté asignada.');
                }

                if (
                    in_array($tool->status, ['damaged', 'maintenance'], true)
                    && in_array($data['condition'], ['good', 'fair'], true)
                    && trim((string) ($data['notes'] ?? '')) === ''
                ) {
                    throw new DomainException(
                        'Indica qué reparación, revisión o prueba permitió volver a habilitar la herramienta.'
                    );
                }

                $status = in_array($data['condition'], ['damaged', 'maintenance'], true)
                    ? $data['condition']
                    : 'available';

                $previousNotes = trim((string) ($tool->notes ?? ''));
                $statusNotes = trim((string) ($data['notes'] ?? ''));
                $notes = $statusNotes === ''
                    ? $previousNotes
                    : trim($previousNotes."\n".now()->toDateString().': '.$statusNotes);

                DB::table('inventory_tools')->where('id', $toolId)->update([
                    'distribution_type' => $data['distribution_type'] ?? $tool->distribution_type,
                    'condition' => $data['condition'],
                    'status' => $status,
                    'notes' => $notes === '' ? null : $notes,
                    'updated_at' => now(),
                ]);
            }, 5);
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['tool' => $exception->getMessage()]);
        }

        return back()->with('success', 'Estado de la herramienta actualizado correctamente.');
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
            default => $condition,
        };
    }
}


