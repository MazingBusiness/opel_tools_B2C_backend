<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_shipping_quotes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('branch', 20);
            $table->string('origin_pincode', 6);
            $table->string('destination_pincode', 6);
            $table->string('mode', 10);
            $table->string('payment_type', 10);
            $table->decimal('cod_amount', 12, 2)->default(0);
            $table->unsignedInteger('weight_grams');
            $table->unsignedSmallInteger('length_cm')->nullable();
            $table->unsignedSmallInteger('breadth_cm')->nullable();
            $table->unsignedSmallInteger('height_cm')->nullable();
            $table->unsignedInteger('chargeable_grams');
            $table->unsignedInteger('charged_weight_grams')->nullable();
            $table->string('zone', 10)->nullable();
            $table->decimal('gross_amount', 10, 2);
            $table->decimal('total_amount', 10, 2);
            $table->json('breakdown');
            $table->foreignId('admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->index(['order_id', 'branch']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_shipping_quotes');
    }
};
