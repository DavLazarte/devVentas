<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddIngredientesBaseToArticulosTable extends Migration
{
    public function up()
    {
        if (Schema::hasTable('articulos') && !Schema::hasColumn('articulos', 'ingredientes_base')) {
            Schema::table('articulos', function (Blueprint $table) {
                $table->json('ingredientes_base')->nullable()->after('precios_por_cantidad');
            });
        }
    }

    public function down()
    {
        if (Schema::hasTable('articulos') && Schema::hasColumn('articulos', 'ingredientes_base')) {
            Schema::table('articulos', function (Blueprint $table) {
                $table->dropColumn('ingredientes_base');
            });
        }
    }
}
