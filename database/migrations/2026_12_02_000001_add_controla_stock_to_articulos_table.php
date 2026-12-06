<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('articulos', 'controla_stock')) {
            Schema::table('articulos', function (Blueprint $table) {
                $table->boolean('controla_stock')->default(true)->after('stock_decimal');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('articulos', 'controla_stock')) {
            Schema::table('articulos', function (Blueprint $table) {
                $table->dropColumn('controla_stock');
            });
        }
    }
};
