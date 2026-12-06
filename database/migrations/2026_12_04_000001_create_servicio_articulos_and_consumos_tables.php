<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('servicio_articulos')) {
            Schema::create('servicio_articulos', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('idservicio')->index();
                $table->unsignedBigInteger('idarticulo')->index();
                $table->decimal('cantidad', 10, 3)->default(1);
                $table->timestamps();

                $table->unique(['idservicio', 'idarticulo'], 'servicio_articulos_unique');
            });
        }

        if (!Schema::hasTable('consumos_servicio')) {
            Schema::create('consumos_servicio', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('id_local')->index();
                $table->unsignedBigInteger('pedido_id')->index();
                $table->unsignedBigInteger('idservicio')->index();
                $table->unsignedBigInteger('idarticulo')->index();
                $table->decimal('cantidad', 10, 3)->default(1);
                $table->decimal('costo_unitario', 10, 2)->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('consumos_servicio');
        Schema::dropIfExists('servicio_articulos');
    }
};
