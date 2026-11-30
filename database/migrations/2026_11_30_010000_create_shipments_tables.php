<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shipments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            // Equals invoice_id while pending / created / needs_check, null otherwise:
            // the unique index allows one live Delhivery shipment per invoice.
            $table->unsignedBigInteger('active_invoice_id')->nullable()->unique();
            $table->string('branch', 20);
            $table->string('status', 20);
            $table->string('reference', 64)->unique();
            $table->string('waybill', 32)->nullable()->unique();
            $table->string('pickup_location', 120);
            $table->string('payment_mode', 10);
            $table->decimal('cod_amount', 12, 2)->default(0);
            $table->decimal('total_amount', 12, 2);
            $table->string('mode', 10);
            $table->unsignedInteger('weight_grams');
            $table->unsignedSmallInteger('length_cm')->nullable();
            $table->unsignedSmallInteger('breadth_cm')->nullable();
            $table->unsignedSmallInteger('height_cm')->nullable();
            $table->string('error', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('admins')->nullOnDelete();
            $table->foreignId('cancelled_by')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->index(['invoice_id', 'id']);
        });

        Schema::create('pickup_requests', function (Blueprint $table): void {
            $table->id();
            $table->string('branch', 20);
            $table->string('pickup_location', 120);
            $table->date('pickup_date');
            $table->string('pickup_time', 8);
            $table->unsignedSmallInteger('package_count');
            $table->string('delhivery_pickup_id', 64)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamps();
            $table->index(['branch', 'pickup_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pickup_requests');
        Schema::dropIfExists('shipments');
    }
};
