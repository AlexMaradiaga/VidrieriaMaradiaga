<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('inventory_tools', function (Blueprint $table): void {
            $table->string('group_name', 120)->nullable();
            $table->string('category', 100)->nullable();
            $table->boolean('replacement_required')->default(false);
            $table->string('source_document', 200)->nullable();
            $table->date('source_date')->nullable();
        });
        Schema::table('inventory_tool_assignments', function (Blueprint $table): void {
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users');
            $table->string('closure_reason', 1000)->nullable();
        });
        Schema::create('inventory_tool_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tool_id')->constrained('inventory_tools');
            $table->foreignId('user_id')->constrained('users');
            $table->string('event_type', 40);
            $table->string('notes', 1000)->nullable();
            $table->timestamp('created_at');
            $table->index(['tool_id','created_at']);
        });
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('archived_at')->nullable();
        });
    }

    public function down(): void
    {
        // No borrar el historial ni los nuevos datos en producción.
    }
};
