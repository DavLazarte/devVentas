<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pedidos', function (Blueprint $table) {
            if (!Schema::hasColumn('pedidos', 'idcliente')) {
                $table->unsignedBigInteger('idcliente')->nullable()->after('id_user')->index();
            }
            if (!Schema::hasColumn('pedidos', 'sena_monto')) {
                $table->decimal('sena_monto', 10, 2)->default(0)->after('total');
            }
            if (!Schema::hasColumn('pedidos', 'sena_metodo')) {
                $table->string('sena_metodo', 30)->nullable()->after('sena_monto');
            }
        });
    }

    public function down(): void
    {
        Schema::table('pedidos', function (Blueprint $table) {
            if (Schema::hasColumn('pedidos', 'sena_metodo')) {
                $table->dropColumn('sena_metodo');
            }
            if (Schema::hasColumn('pedidos', 'sena_monto')) {
                $table->dropColumn('sena_monto');
            }
            if (Schema::hasColumn('pedidos', 'idcliente')) {
                $table->dropColumn('idcliente');
            }
        });
    }
};
