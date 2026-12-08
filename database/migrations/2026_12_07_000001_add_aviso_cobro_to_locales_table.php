<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddAvisoCobroToLocalesTable extends Migration
{
    public function up()
    {
        Schema::table('locales', function (Blueprint $table) {
            if (!Schema::hasColumn('locales', 'aviso_cobro_estado')) {
                $table->string('aviso_cobro_estado', 20)->default('ninguno')->after('estado');
            }
            if (!Schema::hasColumn('locales', 'aviso_cobro_mensaje')) {
                $table->string('aviso_cobro_mensaje', 255)->nullable()->after('aviso_cobro_estado');
            }
            if (!Schema::hasColumn('locales', 'aviso_cobro_fecha')) {
                $table->date('aviso_cobro_fecha')->nullable()->after('aviso_cobro_mensaje');
            }
        });
    }

    public function down()
    {
        Schema::table('locales', function (Blueprint $table) {
            $cols = [];
            foreach (['aviso_cobro_estado', 'aviso_cobro_mensaje', 'aviso_cobro_fecha'] as $col) {
                if (Schema::hasColumn('locales', $col)) {
                    $cols[] = $col;
                }
            }
            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
}
