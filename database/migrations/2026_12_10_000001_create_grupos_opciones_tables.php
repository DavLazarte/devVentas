<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateGruposOpcionesTables extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('grupos_opciones')) {
            Schema::create('grupos_opciones', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('id_local')->index();
                $table->string('nombre', 120);
                $table->unsignedSmallInteger('min_selecciones')->default(0);
                $table->unsignedSmallInteger('max_selecciones')->default(1);
                $table->boolean('permite_repetir')->default(false);
                $table->boolean('activo')->default(true);
                $table->unsignedSmallInteger('orden')->default(0);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('opciones_grupo')) {
            Schema::create('opciones_grupo', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('grupo_id')->index();
                $table->string('nombre', 120);
                $table->decimal('precio_extra', 10, 2)->default(0);
                $table->boolean('disponible')->default(true);
                $table->unsignedSmallInteger('orden')->default(0);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('articulo_grupo_opcion')) {
            Schema::create('articulo_grupo_opcion', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('idarticulo')->index();
                $table->unsignedBigInteger('grupo_id')->index();
                $table->unsignedSmallInteger('min_override')->nullable();
                $table->unsignedSmallInteger('max_override')->nullable();
                $table->unsignedSmallInteger('orden')->default(0);
                $table->timestamps();

                $table->unique(['idarticulo', 'grupo_id'], 'art_grp_opc_unique');
            });
        }

        if (Schema::hasTable('detalle_pedidos') && !Schema::hasColumn('detalle_pedidos', 'opciones_seleccionadas')) {
            Schema::table('detalle_pedidos', function (Blueprint $table) {
                $table->json('opciones_seleccionadas')->nullable()->after('descripcion_variante');
            });
        }

        if (Schema::hasTable('detalle_ventas') && !Schema::hasColumn('detalle_ventas', 'opciones_seleccionadas')) {
            Schema::table('detalle_ventas', function (Blueprint $table) {
                $table->json('opciones_seleccionadas')->nullable()->after('descripcion_variante');
            });
        }
    }

    public function down()
    {
        if (Schema::hasTable('detalle_ventas') && Schema::hasColumn('detalle_ventas', 'opciones_seleccionadas')) {
            Schema::table('detalle_ventas', function (Blueprint $table) {
                $table->dropColumn('opciones_seleccionadas');
            });
        }

        if (Schema::hasTable('detalle_pedidos') && Schema::hasColumn('detalle_pedidos', 'opciones_seleccionadas')) {
            Schema::table('detalle_pedidos', function (Blueprint $table) {
                $table->dropColumn('opciones_seleccionadas');
            });
        }

        Schema::dropIfExists('articulo_grupo_opcion');
        Schema::dropIfExists('opciones_grupo');
        Schema::dropIfExists('grupos_opciones');
    }
}
