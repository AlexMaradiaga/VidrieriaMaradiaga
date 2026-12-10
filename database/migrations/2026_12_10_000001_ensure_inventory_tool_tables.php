<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('inventory_tools')) {
            Schema::create('inventory_tools', function (Blueprint $table): void {
                $table->id();
                $table->string('code', 50)->unique();
                $table->string('name', 180);
                $table->string('brand', 100)->nullable();
                $table->string('model', 100)->nullable();
                $table->string('serial_number', 100)->nullable();
                $table->string('condition', 20)->default('good');
                $table->string('status', 20)->default('available');
                $table->foreignId('location_id')->nullable();
                $table->string('description', 1000)->nullable();
                $table->string('notes', 1000)->nullable();
                $table->boolean('active')->default(true);
                $table->timestamps();
                $table->softDeletes();

                $table->foreign('location_id', 'fk_inv_tools_location')
                    ->references('id')->on('inventory_locations');
                $table->index(['active', 'status'], 'ix_inv_tools_status');
            });
        }

        if (! Schema::hasTable('inventory_tool_assignments')) {
            Schema::create('inventory_tool_assignments', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('tool_id');
                $table->foreignId('employee_id');
                $table->date('assigned_at');
                $table->date('expected_return_at')->nullable();
                $table->date('returned_at')->nullable();
                $table->string('condition_out', 20)->default('good');
                $table->string('condition_return', 20)->nullable();
                $table->string('notes', 1000)->nullable();
                $table->foreignId('assigned_by');
                $table->foreignId('returned_by')->nullable();
                $table->timestamps();

                $table->foreign('tool_id', 'fk_inv_tool_assignments_tool')
                    ->references('id')->on('inventory_tools');
                $table->foreign('employee_id', 'fk_inv_tool_assignments_employee')
                    ->references('id')->on('employees');
                $table->foreign('assigned_by', 'fk_inv_tool_assignments_assigned_by')
                    ->references('id')->on('users');
                $table->foreign('returned_by', 'fk_inv_tool_assignments_returned_by')
                    ->references('id')->on('users');
                $table->index(['tool_id', 'returned_at'], 'ix_inv_tool_assignments_active');
                $table->index(['employee_id', 'returned_at'], 'ix_inv_tool_assignments_employee');
            });
        }
    }

    public function down(): void
    {
        // Las tablas pueden proceder de la migración original y contener historial.
    }
};
