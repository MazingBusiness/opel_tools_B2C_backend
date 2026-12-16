<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('offers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            // Full catalogue from day one; OfferType::PRODUCT_LEVEL_ACTIVE says which are priced today.
            $table->string('type', 40);
            // Admin intent. Draft / Scheduled / Live / Ended are derived from this plus the schedule.
            $table->string('state', 20)->default('draft');
            $table->string('discount_type', 20);
            $table->decimal('discount_value', 12, 2);
            $table->decimal('discount_cap', 12, 2)->nullable();
            // all | targeted (offer_targets rows, non-excluded).
            $table->string('applies_to', 20)->default('targeted');
            $table->decimal('min_order_value', 12, 2)->nullable();
            $table->unsignedInteger('min_quantity')->nullable();
            $table->boolean('new_customers_only')->default(false);
            $table->unsignedInteger('per_customer_limit')->nullable();
            $table->unsignedInteger('total_usage_limit')->nullable();
            // UTC. Admin converts from IST.
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->integer('priority')->default(0);
            $table->boolean('stackable')->default(false);
            $table->string('badge_text', 60)->nullable();
            $table->string('image_url', 2048)->nullable();
            $table->text('terms')->nullable();
            $table->timestamps();

            $table->index(['state', 'type']);
        });

        Schema::create('offer_targets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('offer_id')->constrained()->cascadeOnDelete();
            // product | category | group | brand
            $table->string('target_type', 20);
            $table->unsignedBigInteger('target_id');
            $table->boolean('excluded')->default(false);

            $table->unique(['offer_id', 'target_type', 'target_id']);
            $table->index(['target_type', 'target_id']);
        });

        Schema::table('order_items', function (Blueprint $table) {
            // Price before the product offer; unit_price stays the price paid.
            $table->decimal('base_unit_price', 12, 2)->nullable()->after('unit_price');
            $table->decimal('offer_discount', 12, 2)->default(0)->after('base_unit_price');
            $table->unsignedBigInteger('offer_id')->nullable()->after('offer_discount');
            $table->string('offer_name')->nullable()->after('offer_id');
            $table->index('offer_id');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropIndex(['offer_id']);
            $table->dropColumn(['base_unit_price', 'offer_discount', 'offer_id', 'offer_name']);
        });
        Schema::dropIfExists('offer_targets');
        Schema::dropIfExists('offers');
    }
};
