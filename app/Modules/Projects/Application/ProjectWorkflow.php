<?php

declare(strict_types=1);

namespace App\Modules\Projects\Application;

use App\Modules\Inventory\Application\Ports\InventoryOperationsInterface;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ProjectWorkflow
{
    public static function today(): string
    {
        return CarbonImmutable::today('America/Tegucigalpa')->toDateString();
    }

    public static function quoteNumber(int $id): string
    {
        return sprintf('COT-%06d', $id);
    }

    public static function orderNumber(string $kind, int $id): string
    {
        return sprintf('%s-%06d', $kind === 'fabrication' ? 'OF' : 'OE', $id);
    }

    public function issueQuote(array $data, int $userId): int
    {
        return DB::transaction(function () use ($data, $userId): int {
            $key = strtolower($data['operation_key']);
            $existing = DB::table('project_quotes')->where('operation_key', $key)->lockForUpdate()->value('id');
            if ($existing !== null) {
                return (int) $existing;
            }

            $customer = DB::table('sales_customers')->where('id', $data['customer_id'])
                ->where('active', true)->whereNull('deleted_at')->lockForUpdate()->first();
            $validity = DB::table('quotation_validities')->where('id', $data['validity_id'])
                ->where('active', true)->lockForUpdate()->first();
            if ($customer === null || $validity === null) {
                $this->invalid('Selecciona un cliente y un plazo activos.');
            }
            $issued = self::today();
            $lines = [];
            $total = BigDecimal::zero();
            foreach ($data['lines'] as $line) {
                $subtotal = BigDecimal::of((string) $line['quantity'])->multipliedBy((string) $line['unit_price'])
                    ->toScale(2, RoundingMode::HALF_UP);
                $total = $total->plus($subtotal);
                $lines[] = [...$line, 'subtotal' => (string) $subtotal];
            }
            if (! $total->isPositive() || $total->isGreaterThan('9999999999999999.99')) {
                $this->invalid('El total de la cotización debe ser positivo y estar dentro del límite permitido.');
            }

            $quoteId = DB::table('project_quotes')->insertGetId([
                'operation_key' => $key, 'customer_id' => $customer->id, 'created_by' => $userId,
                'copied_from' => $data['copied_from'] ?? null, 'branch' => $data['branch'],
                'area' => $data['area'], 'name' => $data['name'], 'site' => $data['site'],
                'seller' => $data['seller'], 'seller_phone' => $data['seller_phone'] ?? null,
                'customer_snapshot' => json_encode([
                    'name' => $customer->name, 'legal_name' => $customer->legal_name, 'tax_id' => $customer->tax_id,
                    'address' => $customer->address, 'email' => $customer->email, 'phone' => $customer->phone,
                ], JSON_THROW_ON_ERROR),
                'notes' => $data['notes'] ?? null, 'issued_on' => $issued,
                'expires_on' => CarbonImmutable::parse($issued)->addDays((int) $validity->days - 1)->toDateString(),
                'due_on' => $data['due_on'] ?? null, 'valid_days' => $validity->days, 'total' => (string) $total,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('project_quote_lines')->insert(array_map(fn (array $line): array => [...$line, 'quote_id' => $quoteId], $lines));

            return (int) $quoteId;
        }, 5);
    }

    public function sell(int $quoteId, array $data, int $userId): int
    {
        return DB::transaction(function () use ($quoteId, $data, $userId): int {
            $quote = DB::table('project_quotes')->where('id', $quoteId)->lockForUpdate()->first();
            abort_if($quote === null, 404);
            $existing = DB::table('sold_projects')->where('quote_id', $quoteId)->value('id');
            if ($existing !== null) {
                return (int) $existing;
            }
            $today = self::today();
            if (substr((string) $quote->expires_on, 0, 10) < $today) {
                $this->invalid('La cotización venció. Crea una nueva a partir del historial.');
            }
            if ($data['sold_on'] < substr((string) $quote->issued_on, 0, 10) || $data['sold_on'] > $today) {
                $this->invalid('La fecha de venta debe estar entre la emisión y hoy.');
            }
            if (BigDecimal::of((string) $data['required_advance'])->isGreaterThan((string) $quote->total)) {
                $this->invalid('El anticipo acordado no puede superar el valor del proyecto.');
            }

            return (int) DB::table('sold_projects')->insertGetId([
                'quote_id' => $quoteId, 'sold_by' => $userId, 'sold_on' => $data['sold_on'],
                'required_advance' => $data['required_advance'], 'created_at' => now(), 'updated_at' => now(),
            ]);
        }, 5);
    }

    public function recordPayment(int $projectId, array $data, int $userId): void
    {
        DB::transaction(function () use ($projectId, $data, $userId): void {
            $project = $this->lockProject($projectId);
            $key = strtolower($data['operation_key']);
            if (DB::table('sales_payments')->where('project_id', $projectId)->where('project_operation_key', $key)->exists()) {
                return;
            }
            $total = DB::table('project_quotes')->where('id', $project->quote_id)->value('total');
            if ($this->paid($projectId)->plus((string) $data['amount'])->isGreaterThan((string) $total)) {
                $this->invalid('El pago supera el saldo pendiente.');
            }
            if ($data['paid_on'] < substr((string) $project->sold_on, 0, 10) ||
                ! DB::table('accounting_treasury_accounts')->where('id', $data['treasury_account_id'])->where('active', true)->exists()) {
                $this->invalid('Revisa la fecha de cobro y la cuenta de tesorería.');
            }
            DB::table('sales_payments')->insert([
                'sale_id' => null, 'project_id' => $projectId, 'project_operation_key' => $key,
                'payment_date' => $data['paid_on'], 'amount' => $data['amount'], 'method' => $data['method'],
                'reference' => $data['reference'] ?? null, 'treasury_account_id' => $data['treasury_account_id'],
                'received_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }, 5);
    }

    public function paid(int $projectId): BigDecimal
    {
        return BigDecimal::of((string) DB::table('sales_payments')->where('project_id', $projectId)->sum('amount'));
    }

    public function createOrder(int $projectId, string $kind, array $data, int $userId): int
    {
        return DB::transaction(function () use ($projectId, $kind, $data, $userId): int {
            $project = $this->lockProject($projectId);
            $key = strtolower($data['operation_key']);
            $existing = DB::table('project_orders')->where('project_id', $projectId)->where('kind', $kind)
                ->where('operation_key', $key)->value('id');
            if ($existing !== null) {
                return (int) $existing;
            }
            if ($kind === 'fabrication' && $this->paid($projectId)->isLessThan((string) $project->required_advance)) {
                $this->invalid('Registra el anticipo acordado antes de emitir la orden de fabricación.');
            }
            $lineIds = array_map('intval', array_column($data['lines'], 'line_id'));
            if (count($lineIds) !== count(array_unique($lineIds))) {
                $this->invalid('Cada partida debe aparecer una sola vez en la orden.');
            }
            $rows = [];
            foreach ($data['lines'] as $requested) {
                $rows[] = $this->allocateLine($project, $kind, (int) $requested['line_id'], (string) $requested['quantity']);
            }

            $orderId = DB::table('project_orders')->insertGetId([
                'operation_key' => $key, 'project_id' => $projectId, 'created_by' => $userId,
                'kind' => $kind, 'status' => 'issued', 'responsible' => $data['responsible'],
                'issued_on' => self::today(), 'due_on' => $data['due_on'] ?? null, 'notes' => $data['notes'] ?? null,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('project_order_lines')->insert(array_map(fn (array $line): array => [...$line, 'order_id' => $orderId], $rows));

            return (int) $orderId;
        }, 5);
    }

    private function allocateLine(object $project, string $kind, int $sourceId, string $quantity): array
    {
        $assigned = DB::table('project_order_lines as l')->join('project_orders as o', 'o.id', '=', 'l.order_id')
            ->where('o.project_id', $project->id)->where('o.kind', $kind)->where('o.status', '<>', 'cancelled');
        if ($kind === 'fabrication') {
            $source = DB::table('project_quote_lines')->where('quote_id', $project->quote_id)->where('id', $sourceId)->first();
            $assigned->where('l.quote_line_id', $sourceId);
        } else {
            $source = DB::table('project_order_lines as l')->join('project_orders as o', 'o.id', '=', 'l.order_id')
                ->where('o.project_id', $project->id)->where('o.kind', 'fabrication')->where('o.status', 'completed')
                ->where('l.id', $sourceId)->first(['l.quote_line_id', 'l.quantity']);
            $assigned->where('l.fabrication_line_id', $sourceId);
        }
        if ($source === null || BigDecimal::of((string) $assigned->sum('l.quantity'))->plus($quantity)->isGreaterThan((string) $source->quantity)) {
            $this->invalid('Una de las partidas supera la cantidad disponible o todavía no está finalizada.');
        }

        return [
            'quote_line_id' => $kind === 'fabrication' ? $sourceId : $source->quote_line_id,
            'fabrication_line_id' => $kind === 'delivery' ? $sourceId : null, 'quantity' => $quantity,
        ];
    }

    public function advanceOrder(int $projectId, int $orderId, array $data, int $userId): void
    {
        DB::transaction(function () use ($projectId, $orderId, $data, $userId): void {
            $project = $this->lockProject($projectId);
            $order = DB::table('project_orders')->where('project_id', $projectId)->where('id', $orderId)->first();
            abort_if($order === null, 404);
            $next = $data['status'];
            if ($order->status === $next) {
                return;
            }
            $allowed = match ($order->kind.':'.$order->status) {
                'fabrication:issued' => ['in_progress', 'cancelled'],
                'fabrication:in_progress' => ['completed'],
                'delivery:issued' => ['completed', 'cancelled'],
                default => [],
            };
            if (! in_array($next, $allowed, true)) {
                $this->invalid('Ese cambio de estado no está disponible.');
            }
            if ($next === 'in_progress' && $project->material_status !== 'ready') {
                $this->invalid('Confirma que los materiales del proyecto están listos antes de iniciar fabricación.');
            }
            if ($order->kind === 'delivery' && $next === 'completed' && empty($data['received_by'])) {
                $this->invalid('Indica el nombre de quien recibió y dio conformidad.');
            }
            DB::table('project_orders')->where('id', $orderId)->update([
                'status' => $next, 'state_changed_by' => $userId,
                'started_on' => $next === 'in_progress' ? self::today() : $order->started_on, 'completed_on' => $next === 'completed' ? self::today() : null,
                'received_by' => $data['received_by'] ?? null, 'completion_notes' => $data['completion_notes'] ?? null,
                'updated_at' => now(),
            ]);
        }, 5);
    }

    public function issueMaterials(int $projectId, int $orderId, array $data, int $userId, InventoryOperationsInterface $inventory): void
    {
        DB::transaction(function () use ($projectId, $orderId, $data, $userId, $inventory): void {
            $this->lockProject($projectId);
            $order = DB::table('project_orders')->where('project_id', $projectId)->where('kind', 'fabrication')->where('id', $orderId)->first();
            abort_if($order === null, 404);
            $key = strtolower($data['operation_key']);
            if (DB::table('project_material_issues')->where('order_id', $orderId)->where('operation_key', $key)->exists()) {
                return;
            }
            if ($order->status !== 'in_progress') {
                $this->invalid('La orden debe estar en fabricación para registrar consumo.');
            }
            $movement = $inventory->registerExit([
                ...$data, 'operation_key' => $key, 'reason' => 'production',
                'document_date' => self::today(), 'reference' => self::orderNumber('fabrication', $orderId),
            ], $userId);
            if ($movement['repeated']) {
                $this->invalid('La salida ya está asociada a otra operación.');
            }
            DB::table('project_material_issues')->insert([
                'operation_key' => $key, 'order_id' => $orderId, 'movement_id' => $movement['movement_id'],
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }, 5);
    }

    public function lockProject(int $projectId): object
    {
        $project = DB::table('sold_projects')->where('id', $projectId)->lockForUpdate()->first();
        abort_if($project === null, 404);

        return $project;
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['project' => $message]);
    }
}
