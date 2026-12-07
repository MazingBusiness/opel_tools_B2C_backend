<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Product sort order is retired: browse order is in stock, OPEL, then price.
 * Clear saved values so none linger unseen. The column stays; nothing reads it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('product_overrides')->whereNotNull('sort_order')->update(['sort_order' => null]);
    }

    public function down(): void
    {
        // Values are not restorable.
    }
};
