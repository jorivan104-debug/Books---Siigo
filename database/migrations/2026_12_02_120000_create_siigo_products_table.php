<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('siigo_products', function (Blueprint $table) {
            $table->id();
            $table->string('organization_id', 50);
            $table->string('zoho_item_id', 50);
            $table->string('zoho_sku', 100)->nullable();
            $table->string('siigo_code', 30);
            $table->string('siigo_product_id', 50)->nullable();
            $table->string('name', 100)->nullable();
            $table->boolean('stock_control')->default(true);
            $table->timestamps();

            $table->unique(['organization_id', 'zoho_item_id']);
            $table->index('siigo_code');
        });

        Schema::table('integration_logs', function (Blueprint $table) {
            $table->string('siigo_adjustment_id', 50)->nullable()->after('siigo_invoice_id');
        });
    }

    public function down(): void
    {
        Schema::table('integration_logs', function (Blueprint $table) {
            $table->dropColumn('siigo_adjustment_id');
        });
        Schema::dropIfExists('siigo_products');
    }
};
