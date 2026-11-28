<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            // Delhivery answer at placement: serviceable | unknown (COD placed while Delhivery was down).
            $table->string('serviceability_status', 20)->nullable()->after('shipping_pincode');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('serviceability_status');
        });
    }
};
