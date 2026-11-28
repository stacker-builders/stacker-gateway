<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('external_sales_page_enabled')->default(false)->after('affiliate_page_url');
            $table->string('external_sales_page_url', 2048)->nullable()->after('external_sales_page_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn([
                'external_sales_page_enabled',
                'external_sales_page_url',
            ]);
        });
    }
};
