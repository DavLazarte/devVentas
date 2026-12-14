<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateFichasEHistorialTables extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('fichas_cliente')) {
            Schema::create('fichas_cliente', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('id_local')->index();
                $table->unsignedBigInteger('idpersona')->index();
                $table->string('tipo', 30)->default('general'); // paciente | vehiculo | equipo | mascota | general
                $table->string('titulo', 150);
                $table->string('identificador', 80)->nullable(); // DNI / Patente / IMEI / Raza
                $table->json('datos_extra')->nullable(); // obra_social, alergias, km, clave, peso, etc.
                $table->string('estado', 20)->default('activo');
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('historial_registros')) {
            Schema::create('historial_registros', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('id_local')->index();
                $table->unsignedBigInteger('ficha_id')->index();
                $table->unsignedBigInteger('idpersona')->index();
                $table->unsignedBigInteger('pedido_id')->nullable()->index();
                $table->unsignedBigInteger('id_empleado')->nullable();
                $table->date('fecha');
                $table->string('titulo', 160);
                $table->text('detalle')->nullable();
                $table->string('estado', 30)->default('registrado'); // registrado | recibido | presupuestado | en_reparacion | listo | entregado
                $table->date('proximo_control')->nullable();
                $table->unsignedInteger('proximo_km')->nullable();
                $table->string('token_publico', 40)->nullable()->unique();
                $table->timestamps();
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('historial_registros');
        Schema::dropIfExists('fichas_cliente');
    }
}
