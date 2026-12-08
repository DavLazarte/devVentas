<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddPushRecordatorioToPedidosTable extends Migration
{
    public function up()
    {
        Schema::table('pedidos', function (Blueprint $table) {
            if (!Schema::hasColumn('pedidos', 'push_endpoint_hash')) {
                $table->string('push_endpoint_hash', 64)->nullable()->index()->after('token_publico');
            }
            if (!Schema::hasColumn('pedidos', 'recordatorio_enviado_at')) {
                $table->timestamp('recordatorio_enviado_at')->nullable()->after('push_endpoint_hash');
            }
        });
    }

    public function down()
    {
        Schema::table('pedidos', function (Blueprint $table) {
            if (Schema::hasColumn('pedidos', 'recordatorio_enviado_at')) {
                $table->dropColumn('recordatorio_enviado_at');
            }
            if (Schema::hasColumn('pedidos', 'push_endpoint_hash')) {
                $table->dropColumn('push_endpoint_hash');
            }
        });
    }
}
