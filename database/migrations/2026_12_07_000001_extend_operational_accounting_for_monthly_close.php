<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounting_expenses', function (Blueprint $table): void {
            $table->string('branch', 20)->nullable();
            $table->string('report_group', 15)->default('operating');
            $table->decimal('exempt_amount', 18, 2)->nullable();
            $table->string('initial_payment_method', 30)->nullable();
            $table->string('vehicle', 120)->nullable();
            $table->string('plate', 30)->nullable();
            $table->string('project', 150)->nullable();
        });

        Schema::table('accounting_loans', function (Blueprint $table): void {
            $table->string('loan_type', 15)->default('other');
            $table->string('vehicle', 120)->nullable();
            $table->string('plate', 30)->nullable();
            $table->decimal('monthly_installment', 18, 2)->nullable();
            $table->decimal('down_payment', 18, 2)->nullable();
            $table->decimal('insurance_gps', 18, 2)->nullable();
        });

        Schema::table('accounting_loan_payments', function (Blueprint $table): void {
            $table->uuid('operation_key')->nullable();
            $table->decimal('other_charges', 18, 2)->default(0);
        });

        Schema::create('accounting_monthly_closures', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('period_id')->unique()->constrained('accounting_periods');
            $table->text('report');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accounting_monthly_closures');
        Schema::table('accounting_loan_payments', fn (Blueprint $table) => $table->dropColumn(['operation_key', 'other_charges']));
        Schema::table('accounting_loans', fn (Blueprint $table) => $table->dropColumn(['loan_type', 'vehicle', 'plate', 'monthly_installment', 'down_payment', 'insurance_gps']));
        Schema::table('accounting_expenses', fn (Blueprint $table) => $table->dropColumn(['branch', 'report_group', 'exempt_amount', 'initial_payment_method', 'vehicle', 'plate', 'project']));
    }
};
