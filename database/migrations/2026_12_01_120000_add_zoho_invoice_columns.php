<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->string('zoho_item_id', 64)->nullable()->after('tax');
        });

        Schema::table('challan_items', function (Blueprint $table): void {
            $table->decimal('gst_rate', 5, 2)->nullable()->change();
        });

        Schema::table('invoice_items', function (Blueprint $table): void {
            $table->decimal('gst_rate', 5, 2)->nullable()->change();
            $table->string('zoho_item_id', 64)->nullable()->after('hsn');
        });

        Schema::table('invoices', function (Blueprint $table): void {
            $table->string('zoho_status', 20)->nullable()->index()->after('created_by');
            $table->string('zoho_invoice_id', 64)->nullable()->unique()->after('zoho_status');
            $table->decimal('zoho_total', 12, 2)->nullable()->after('zoho_invoice_id');
            $table->unsignedInteger('zoho_attempts')->default(0)->after('zoho_total');
            $table->text('zoho_last_error')->nullable()->after('zoho_attempts');
            $table->timestamp('zoho_pushed_at')->nullable()->after('zoho_last_error');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->dropUnique(['zoho_invoice_id']);
            $table->dropIndex(['zoho_status']);
            $table->dropColumn([
                'zoho_status',
                'zoho_invoice_id',
                'zoho_total',
                'zoho_attempts',
                'zoho_last_error',
                'zoho_pushed_at',
            ]);
        });

        Schema::table('invoice_items', function (Blueprint $table): void {
            $table->dropColumn('zoho_item_id');
        });

        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn('zoho_item_id');
        });
    }
};
