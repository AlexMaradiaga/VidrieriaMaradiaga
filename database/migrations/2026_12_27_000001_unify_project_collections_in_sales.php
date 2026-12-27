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
        $this->changeSaleNullability(true);

        Schema::table('sales_payments', function (Blueprint $table): void {
            $table->foreignId('project_id')->nullable()->constrained('sold_projects');
            $table->uuid('project_operation_key')->nullable();
            $table->index('project_id', 'ix_sales_payments_project');
        });

        DB::statement('CREATE UNIQUE INDEX ux_sales_payments_project_operation ON sales_payments (project_operation_key) WHERE project_operation_key IS NOT NULL');

        // Conservar la tabla anterior como archivo y trasladar sus cobros al registro común.
        DB::table('sold_project_payments')->orderBy('id')->chunkById(100, function ($payments): void {
            DB::table('sales_payments')->insert($payments->map(fn ($payment): array => [
                'sale_id' => null,
                'project_id' => $payment->project_id,
                'project_operation_key' => $payment->operation_key,
                'payment_date' => $payment->paid_on,
                'amount' => $payment->amount,
                'method' => $payment->method,
                'reference' => $payment->reference,
                'treasury_account_id' => $payment->treasury_account_id,
                'received_by' => $payment->received_by,
                'created_at' => $payment->created_at,
                'updated_at' => $payment->updated_at,
            ])->all());
        });
    }

    public function down(): void
    {
        $projects = DB::table('sales_payments')->whereNotNull('project_id');
        if ((clone $projects)->where(function ($query): void {
            $query->whereNotNull('sale_id')->orWhereNotNull('journal_entry_id')
                ->orWhereNotExists(function ($legacy): void {
                    $legacy->selectRaw('1')->from('sold_project_payments')
                        ->whereColumn('sold_project_payments.operation_key', 'sales_payments.project_operation_key');
                });
        })->exists()) {
            throw new LogicException('La reversión requiere conciliar los cobros de proyectos nuevos o contabilizados.');
        }
        $projects->delete();

        Schema::table('sales_payments', function (Blueprint $table): void {
            $table->dropIndex('ux_sales_payments_project_operation');
            $table->dropIndex('ix_sales_payments_project');
            $table->dropConstrainedForeignId('project_id');
            $table->dropColumn('project_operation_key');
        });
        $this->changeSaleNullability(false);
    }

    private function changeSaleNullability(bool $nullable): void
    {
        Schema::table('sales_payments', fn (Blueprint $table) => $table->dropForeign(['sale_id']));
        Schema::table('sales_payments', fn (Blueprint $table) => $table->foreignId('sale_id')->nullable($nullable)->change());
        Schema::table('sales_payments', fn (Blueprint $table) => $table->foreign('sale_id')->references('id')->on('sales_documents'));
    }
};
