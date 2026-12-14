<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddCostosToHistorialRegistrosTable extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('historial_registros')) {
            return;
        }

        Schema::table('historial_registros', function (Blueprint $table) {
            if (!Schema::hasColumn('historial_registros', 'items_usados')) {
                $table->json('items_usados')->nullable()->after('detalle');
            }
            if (!Schema::hasColumn('historial_registros', 'mano_obra')) {
                $table->decimal('mano_obra', 12, 2)->default(0)->after('items_usados');
            }
            if (!Schema::hasColumn('historial_registros', 'total_estimado')) {
                $table->decimal('total_estimado', 12, 2)->default(0)->after('mano_obra');
            }
        });
    }

    public function down()
    {
        if (!Schema::hasTable('historial_registros')) {
            return;
        }

        Schema::table('historial_registros', function (Blueprint $table) {
            foreach (['total_estimado', 'mano_obra', 'items_usados'] as $col) {
                if (Schema::hasColumn('historial_registros', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
}
