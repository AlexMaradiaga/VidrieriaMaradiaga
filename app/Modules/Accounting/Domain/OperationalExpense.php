<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Domain;

final class OperationalExpense
{
    public const BRANCHES = [
        'choluteca' => 'Choluteca',
        'san_lorenzo' => 'San Lorenzo',
    ];

    public const METHODS = [
        'cash' => 'Efectivo',
        'bank_transfer' => 'Transferencia bancaria',
        'card' => 'Tarjeta',
        'check' => 'Cheque',
        'other' => 'Otro',
    ];

    public const CATEGORIES = [
        'payroll' => 'Sueldos y salarios (planilla)',
        'overtime' => 'Horas extras',
        'vacation' => 'Vacaciones',
        'transport' => 'Transporte',
        'fourteenth_salary' => 'Catorceavo',
        'sales_commission' => 'Comisiones por ventas',
        'travel' => 'Viáticos',
        'fuel' => 'Combustible de vehículos',
        'freight' => 'Acarreo, fletes y parqueo',
        'staff_meals' => 'Alimentación y refrigerio de empleados',
        'vehicle_maintenance' => 'Mantenimiento y reparación vehicular',
        'warehouse_tools' => 'Mantenimiento y compra de herramientas para bodega',
        'vehicle_registration' => 'Esquelas y matrículas de vehículos',
        'personal' => 'Gastos personales',
        'uniforms' => 'Uniformes, ropa de trabajo y equipo de seguridad',
        'office_equipment' => 'Mantenimiento y compra de equipo de oficina',
        'office_supplies' => 'Papelería y útiles de oficina',
        'electricity' => 'Energía eléctrica',
        'internet' => 'Internet, recargas y cable',
        'water' => 'Agua potable o purificada',
        'contractors' => 'Servicios técnicos externos y contratistas',
        'professional' => 'Servicios externos y honorarios',
        'donations' => 'Donaciones y obra social',
        'security' => 'Seguridad y vigilancia',
        'losses' => 'Pérdidas, desperdicios y daños de instalación',
        'creditors' => 'Acreedores varios',
        'rent' => 'Alquiler de local',
        'public_services' => 'Otros servicios públicos',
        'san_lorenzo_expenses' => 'Otros gastos de San Lorenzo',
        'insurance' => 'Seguros',
        'telephone' => 'Telefonía',
        'maintenance' => 'Mantenimiento general',
        'tax' => 'Impuestos y tasas',
        'other' => 'Otros gastos',
    ];
}
