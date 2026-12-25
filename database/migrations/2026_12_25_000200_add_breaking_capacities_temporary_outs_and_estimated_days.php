<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Item #1: Per-product breaking capacity (kA) list + line/movement/serial selection
        if (! Schema::hasColumn('products', 'breaking_capacities')) {
            Schema::table('products', function (Blueprint $table) {
                $table->jsonb('breaking_capacities')->nullable()->after('model');
            });
        }

        $lineTables = [
            'sales_quotation_lines',
            'sales_order_lines',
            'rp_customer_invoice_lines',
            'purchasing_order_lines',
            'purchasing_receipt_lines',
            'inventory_document_lines',
            'inventory_movements',
            'inventory_serials',
        ];

        foreach ($lineTables as $tableName) {
            if (Schema::hasTable($tableName) && ! Schema::hasColumn($tableName, 'breaking_capacity')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->string('breaking_capacity', 60)->nullable()->index();
                });
            }
        }

        // Item #5: Workshop estimated days (keeps estimated_minutes for backward compatibility & backfills)
        if (Schema::hasTable('workshop_jobs') && ! Schema::hasColumn('workshop_jobs', 'estimated_days')) {
            Schema::table('workshop_jobs', function (Blueprint $table) {
                $table->decimal('estimated_days', 8, 2)->nullable()->after('estimated_minutes');
            });
            DB::statement('UPDATE workshop_jobs SET estimated_days = ROUND(estimated_minutes / 1440.0, 2) WHERE estimated_minutes IS NOT NULL AND estimated_minutes > 0 AND estimated_days IS NULL');
        }

        // Item #2: Unified Temporary Out workflow (Replacement & Rental)
        if (! Schema::hasTable('workshop_temporary_outs')) {
            Schema::create('workshop_temporary_outs', function (Blueprint $table) {
                $table->id();
                $table->string('number', 40)->unique();
                $table->foreignId('branch_id')->constrained('branches');
                $table->string('kind', 20);
                $table->string('status', 20)->default('out');
                $table->unsignedBigInteger('customer_id');
                $table->string('customer_name', 200);
                $table->foreignId('intake_id')->nullable()->constrained('workshop_intakes');
                $table->foreignId('job_id')->nullable()->constrained('workshop_jobs');
                $table->string('original_ampere', 80)->nullable();
                $table->string('replacement_ampere', 80)->nullable();
                $table->boolean('ampere_mismatch_acknowledged')->default(false);
                $table->unsignedBigInteger('product_id');
                $table->string('product_sku', 60);
                $table->string('product_name', 250);
                $table->string('breaking_capacity', 60)->nullable();
                $table->decimal('quantity', 18, 8)->default(1);
                $table->string('serial_number', 200)->nullable();
                $table->unsignedBigInteger('warehouse_id')->nullable();
                $table->unsignedBigInteger('issue_document_id')->nullable();
                $table->unsignedBigInteger('return_movement_id')->nullable();
                $table->unsignedBigInteger('sold_order_id')->nullable();
                $table->date('issued_on');
                $table->date('expected_return_on');
                $table->date('returned_on')->nullable();
                $table->string('return_condition', 30)->nullable();
                $table->string('rental_rate_mode', 20)->nullable();
                $table->decimal('rental_unit_rate', 18, 2)->nullable();
                $table->decimal('rental_duration_value', 10, 2)->nullable();
                $table->decimal('deposit_amount', 18, 2)->nullable();
                $table->boolean('deposit_refundable')->default(true);
                $table->boolean('deposit_returned')->default(false);
                $table->text('notes')->nullable();
                $table->integer('version')->default(1);
                $table->unsignedBigInteger('created_by');
                $table->unsignedBigInteger('updated_by');
                $table->timestamps();

                $table->index(['branch_id', 'status']);
                $table->index(['customer_id', 'status']);
                $table->index('job_id');
                $table->index(['expected_return_on', 'status']);
            });

            DB::statement("ALTER TABLE workshop_temporary_outs ADD CONSTRAINT workshop_temporary_outs_kind_check CHECK (kind IN ('replacement','rental'))");
            DB::statement("ALTER TABLE workshop_temporary_outs ADD CONSTRAINT workshop_temporary_outs_status_check CHECK (status IN ('out','returned','sold'))");
            DB::statement("ALTER TABLE workshop_temporary_outs ADD CONSTRAINT workshop_temporary_outs_return_condition_check CHECK (return_condition IS NULL OR return_condition IN ('good','used','damaged'))");
            DB::statement("ALTER TABLE workshop_temporary_outs ADD CONSTRAINT workshop_temporary_outs_rental_mode_check CHECK (rental_rate_mode IS NULL OR rental_rate_mode IN ('daily','monthly'))");
            DB::statement('ALTER TABLE workshop_temporary_outs ADD CONSTRAINT workshop_temporary_outs_quantity_check CHECK (quantity > 0)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('workshop_temporary_outs');

        if (Schema::hasTable('workshop_jobs') && Schema::hasColumn('workshop_jobs', 'estimated_days')) {
            Schema::table('workshop_jobs', function (Blueprint $table) {
                $table->dropColumn('estimated_days');
            });
        }

        $lineTables = [
            'inventory_serials',
            'inventory_movements',
            'inventory_document_lines',
            'purchasing_receipt_lines',
            'purchasing_order_lines',
            'rp_customer_invoice_lines',
            'sales_order_lines',
            'sales_quotation_lines',
        ];

        foreach ($lineTables as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'breaking_capacity')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->dropColumn('breaking_capacity');
                });
            }
        }

        if (Schema::hasColumn('products', 'breaking_capacities')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropColumn('breaking_capacities');
            });
        }
    }
};
