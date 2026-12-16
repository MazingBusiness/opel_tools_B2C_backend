<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offers', function (Blueprint $table) {
            // Optimistic lock for admin saves (409 on a stale version).
            $table->unsignedInteger('version')->default(0)->after('terms');
        });

        Schema::create('offer_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('offer_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('action', 40);
            $table->json('changes')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['offer_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('offer_audit_logs');
        Schema::table('offers', function (Blueprint $table) {
            $table->dropColumn('version');
        });
    }
};
