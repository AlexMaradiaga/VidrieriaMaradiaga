<?php

declare(strict_types=1);

namespace App\Modules\Inventory\UI\Http\Controllers;

use Illuminate\Http\Response;

final class InventoryPrintDocument
{
    public static function render(string $title, array $meta, array $sections, array $signatures = [], ?string $notes = null, bool $landscape = false, string $footer = ''): Response
    {
        return response()->view('inventory.print', compact('title', 'meta', 'sections', 'signatures', 'notes', 'landscape', 'footer'))
            ->header('Cache-Control', 'private, no-store');
    }

    public static function table(array $columns, array $rows, string $title = ''): array
    {
        return compact('columns', 'rows', 'title');
    }

    public static function date(?string $value): string
    {
        if ($value === null || $value === '') return '—';
        return preg_replace('/^(\d{4})-(\d{2})-(\d{2})/', '$3/$2/$1', substr($value, 0, 19));
    }

    public static function decimal(mixed $value): string
    {
        if ($value === null || $value === '') return '—';
        $text = (string) $value;
        return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }

    public static function label(?string $value): string
    {
        return [
            'purchase' => 'Compra', 'initial_balance' => 'Saldo inicial', 'sale' => 'Venta',
            'work_order' => 'Orden de trabajo', 'production' => 'Producción', 'internal_consumption' => 'Consumo interno',
            'waste' => 'Merma', 'adjustment' => 'Ajuste', 'transfer' => 'Traslado',
            'draft' => 'Borrador', 'posted' => 'Confirmado', 'cancelled' => 'Anulado',
            'inbound' => 'Entrada', 'outbound' => 'Salida', 'good' => 'Buena', 'fair' => 'Regular',
            'maintenance' => 'Mantenimiento', 'damaged' => 'Dañada', 'lost' => 'Extraviada', 'available' => 'Disponible',
            'assigned' => 'Asignada', 'loaned' => 'Prestada', 'inactive' => 'Inactiva', 'blocked' => 'No disponible',
            'personal' => 'Equipo personal', 'workshop' => 'Fija de taller', 'reserve' => 'Reserva', 'all' => 'Todas',
        ][$value ?? ''] ?? ($value ?? '—');
    }
}

