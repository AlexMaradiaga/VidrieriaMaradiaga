<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quotation_validities', function (Blueprint $table): void {
            $table->id();
            $table->unsignedSmallInteger('days')->unique();
            $table->boolean('active')->default(true);
        });
        DB::table('quotation_validities')->insert([['days' => 5], ['days' => 10], ['days' => 15], ['days' => 30]]);

        Schema::create('project_quotes', function (Blueprint $table): void {
            $table->id();
            $table->uuid('operation_key')->unique();
            $table->foreignId('customer_id')->constrained('sales_customers');
            $table->foreignId('created_by')->constrained('users');
            $table->foreignId('copied_from')->nullable()->constrained('project_quotes');
            $table->string('branch', 2);
            $table->string('area', 80);
            $table->string('name', 150);
            $table->string('site', 255);
            $table->string('seller', 150);
            $table->string('seller_phone', 40)->nullable();
            $table->text('customer_snapshot');
            $table->text('notes')->nullable();
            $table->date('issued_on');
            $table->date('expires_on')->index();
            $table->date('due_on')->nullable();
            $table->unsignedSmallInteger('valid_days');
            $table->decimal('total', 18, 2);
            $table->timestamps();
        });

        Schema::create('project_quote_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('quote_id')->constrained('project_quotes');
            $table->string('section', 120);
            $table->string('description', 550);
            $table->decimal('width', 12, 4)->nullable();
            $table->decimal('height', 12, 4)->nullable();
            $table->string('measure_unit', 12)->nullable();
            $table->decimal('quantity', 12, 4);
            $table->decimal('unit_price', 14, 2);
            $table->decimal('subtotal', 18, 2);
        });

        Schema::create('sold_projects', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('quote_id')->unique()->constrained('project_quotes');
            $table->foreignId('sold_by')->constrained('users');
            $table->date('sold_on')->index();
            $table->decimal('required_advance', 18, 2);
            $table->string('material_status', 12)->default('pending');
            $table->timestamps();
        });

        Schema::create('sold_project_payments', function (Blueprint $table): void {
            $table->id();
            $table->uuid('operation_key')->unique();
            $table->foreignId('project_id')->constrained('sold_projects');
            $table->foreignId('received_by')->constrained('users');
            $table->foreignId('treasury_account_id')->constrained('accounting_treasury_accounts');
            $table->date('paid_on');
            $table->decimal('amount', 18, 2);
            $table->string('method', 24);
            $table->string('reference', 100)->nullable();
            $table->timestamps();
        });

        Schema::create('project_orders', function (Blueprint $table): void {
            $table->id();
            $table->uuid('operation_key')->unique();
            $table->foreignId('project_id')->constrained('sold_projects');
            $table->foreignId('created_by')->constrained('users');
            $table->string('kind', 16);
            $table->string('status', 16);
            $table->string('responsible', 150);
            $table->date('issued_on');
            $table->date('due_on')->nullable();
            $table->date('started_on')->nullable();
            $table->date('completed_on')->nullable();
            $table->foreignId('state_changed_by')->nullable()->constrained('users');
            $table->string('received_by', 150)->nullable();
            $table->text('notes')->nullable();
            $table->text('completion_notes')->nullable();
            $table->timestamps();
        });

        Schema::create('project_order_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('project_orders');
            $table->foreignId('quote_line_id')->constrained('project_quote_lines');
            $table->foreignId('fabrication_line_id')->nullable()->constrained('project_order_lines');
            $table->decimal('quantity', 12, 4);
        });

        Schema::create('project_material_issues', function (Blueprint $table): void {
            $table->id();
            $table->uuid('operation_key')->unique();
            $table->foreignId('order_id')->constrained('project_orders');
            $table->foreignId('movement_id')->unique()->constrained('inventory_movements');
            $table->timestamps();
        });

        Schema::create('project_fiscal_documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained('sold_projects');
            $table->foreignId('recorded_by')->constrained('users');
            $table->string('fiscal_number', 40)->unique();
            $table->string('modality', 12);
            $table->string('authorization_code', 150);
            $table->date('issued_on');
            $table->decimal('total', 18, 2);
            $table->string('verification_url', 500)->nullable();
            $table->timestamps();
        });

        Schema::table('purchasing_documents', function (Blueprint $table): void {
            $table->foreignId('project_id')->nullable()->constrained('sold_projects');
        });
    }

    public function down(): void
    {
        Schema::table('purchasing_documents', fn (Blueprint $table) => $table->dropConstrainedForeignId('project_id'));
        foreach (['project_fiscal_documents', 'project_material_issues', 'project_order_lines', 'project_orders',
            'sold_project_payments', 'sold_projects', 'project_quote_lines', 'project_quotes', 'quotation_validities'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
