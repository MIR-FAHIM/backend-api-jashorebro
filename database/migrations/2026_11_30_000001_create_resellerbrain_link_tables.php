<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Products imported from the ResellerBrain catalog, and orders sent there for delivery.
 * Kept in their own tables so wholesale prices never reach customer-facing product responses.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('resellerbrain_product_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->unique()->constrained('products')->cascadeOnDelete();
            $table->unsignedBigInteger('rb_product_id')->unique();
            $table->decimal('wholesale_price', 10, 2);
            $table->decimal('max_price', 10, 2)->nullable();
            $table->decimal('suggested_price', 10, 2)->nullable();
            $table->string('price_mode', 20)->default('markup_percent'); // fixed, markup_percent, markup_amount
            $table->decimal('price_value', 10, 2)->default(0);
            $table->integer('rb_stock')->default(0);
            $table->string('sync_status', 30)->default('active'); // active, unavailable, price_too_low
            $table->boolean('hidden_by_sync')->default(false);
            $table->json('variant_map')->nullable(); // {"<product_variant_id>": <rb variant id>}
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });

        Schema::create('resellerbrain_order_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained('orders')->cascadeOnDelete();
            $table->string('external_order_id', 100)->unique();
            $table->string('status', 20)->default('queued'); // queued, sent, failed
            $table->string('rb_order_number', 100)->nullable()->index();
            $table->string('rb_status_name', 100)->nullable();
            $table->string('rb_status_type', 50)->nullable();
            $table->decimal('rb_total_cod', 10, 2)->nullable();
            $table->decimal('rb_profit', 10, 2)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('resellerbrain_order_links');
        Schema::dropIfExists('resellerbrain_product_links');
    }
};
