<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalog_item_variants', function (Blueprint $table) {
            $table->decimal('initial_cost', 10, 2)->nullable()->after('price');
        });
    }

    public function down(): void
    {
        Schema::table('catalog_item_variants', function (Blueprint $table) {
            $table->dropColumn('initial_cost');
        });
    }
};
