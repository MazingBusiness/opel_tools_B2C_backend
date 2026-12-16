<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offers', function (Blueprint $table) {
            // Off: the offer never takes a unit below the raw B2B price (or Rs 1, whichever is higher).
            $table->boolean('allow_below_b2b')->default(false)->after('stackable');
        });
    }

    public function down(): void
    {
        Schema::table('offers', function (Blueprint $table) {
            $table->dropColumn('allow_below_b2b');
        });
    }
};
