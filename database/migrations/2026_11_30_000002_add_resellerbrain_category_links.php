<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AddaBuy keeps the same category tree as ResellerBrain:
 * - categories.rb_category_id: the ResellerBrain category this AddaBuy category mirrors;
 * - resellerbrain_product_links.rb_category_id: the ResellerBrain category of an imported product.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->unsignedBigInteger('rb_category_id')->nullable()->unique()->after('parent_id');
        });

        Schema::table('resellerbrain_product_links', function (Blueprint $table) {
            $table->unsignedBigInteger('rb_category_id')->nullable()->index()->after('rb_product_id');
        });
    }

    public function down(): void
    {
        Schema::table('resellerbrain_product_links', function (Blueprint $table) {
            $table->dropIndex(['rb_category_id']);
            $table->dropColumn('rb_category_id');
        });

        Schema::table('categories', function (Blueprint $table) {
            $table->dropUnique(['rb_category_id']);
            $table->dropColumn('rb_category_id');
        });
    }
};
