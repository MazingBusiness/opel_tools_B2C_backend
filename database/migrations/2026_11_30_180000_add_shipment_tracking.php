<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table): void {
            $table->string('tracking_status', 32)->nullable()->after('status');
            $table->date('expected_delivery_date')->nullable()->after('height_cm');
            $table->string('last_location', 120)->nullable()->after('expected_delivery_date');
            $table->timestamp('last_scan_at')->nullable()->after('last_location');
            $table->timestamp('last_polled_at')->nullable()->after('last_scan_at');
            $table->boolean('tracking_stale')->default(false)->after('last_polled_at');
            $table->string('tracking_error', 255)->nullable()->after('tracking_stale');
        });

        // Booked parcels start in "booked" until a Delhivery scan moves them.
        DB::table('shipments')->where('status', 'created')->whereNotNull('waybill')
            ->update(['tracking_status' => 'booked']);

        Schema::create('shipment_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shipment_id')->constrained()->cascadeOnDelete();
            $table->string('event_hash', 64);
            $table->string('scan', 120);
            $table->string('scan_type', 20)->nullable();
            $table->timestamp('scanned_at')->nullable();
            $table->string('location', 120)->nullable();
            $table->string('instructions', 255)->nullable();
            $table->timestamps();
            $table->unique(['shipment_id', 'event_hash']);
            $table->index(['shipment_id', 'scanned_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipment_events');
        Schema::table('shipments', function (Blueprint $table): void {
            $table->dropColumn([
                'tracking_status', 'expected_delivery_date', 'last_location',
                'last_scan_at', 'last_polled_at', 'tracking_stale', 'tracking_error',
            ]);
        });
    }
};
