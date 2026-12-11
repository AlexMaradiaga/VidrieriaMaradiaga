<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('inventory_tools', 'distribution_type')) {
            Schema::table('inventory_tools', function (Blueprint $table): void {
                // Las herramientas anteriores eran asignables a empleados.
                $table->string('distribution_type', 20)->default('personal');
            });
        }

        if (! Schema::hasColumn('inventory_tool_assignments', 'external_borrower')) {
            Schema::table('inventory_tool_assignments', function (Blueprint $table): void {
                $table->string('external_borrower', 180)->nullable();
            });
        }
        if (! Schema::hasColumn('inventory_tool_assignments', 'distribution_type')) {
            Schema::table('inventory_tool_assignments', function (Blueprint $table): void {
                $table->string('distribution_type', 20)->default('personal');
            });
        }

        // Conserva la FK de empleados; los préstamos externos no crean empleados ficticios.
        $employeeColumn = collect(Schema::getColumns('inventory_tool_assignments'))->firstWhere('name', 'employee_id');
        if (! ($employeeColumn['nullable'] ?? false)) {
            Schema::table('inventory_tool_assignments', function (Blueprint $table): void {
                $table->unsignedBigInteger('employee_id')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        // No eliminar clasificaciones ni historial de préstamos externos al revertir.
    }
};
