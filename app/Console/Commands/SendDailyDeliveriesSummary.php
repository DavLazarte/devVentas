<?php

namespace App\Console\Commands;

use App\Models\Pedido;
use App\Services\PushNotificationService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class SendDailyDeliveriesSummary extends Command
{
    protected $signature = 'push:resumen-entregas-hoy {--dry-run : Muestra qué avisos se enviarían sin disparar Push}';
    protected $description = 'Envía un resumen Web Push matutino a cada local con los pedidos pendientes para entregar hoy';

    public function handle(PushNotificationService $push)
    {
        $dryRun = (bool) $this->option('dry-run');

        if (!$dryRun && !$push->isConfigured()) {
            $this->warn('Web Push no está configurado (VAPID / minishlink/web-push).');
            return 0;
        }

        $hoy = Carbon::today('America/Argentina/Buenos_Aires')->toDateString();
        $hasSena = Schema::hasColumn('pedidos', 'sena_monto');

        $pedidosPorLocal = Pedido::where(function ($q) {
                $q->where('tipo_pedido', '!=', 'servicio')
                  ->orWhereNull('tipo_pedido');
            })
            ->whereDoesntHave('detalles', function ($qd) {
                $qd->whereNotNull('idservicio');
            })
            ->whereIn('estado', ['pendiente', 'en_proceso'])
            ->whereDate('fecha_servicio', $hoy)
            ->get(['id', 'id_local', 'total', ...($hasSena ? ['sena_monto'] : [])])
            ->groupBy('id_local');

        if ($pedidosPorLocal->isEmpty()) {
            $this->info("Sin entregas programadas para hoy ({$hoy}).");
            return 0;
        }

        $notificados = 0;

        foreach ($pedidosPorLocal as $localId => $pedidos) {
            if (!$localId) continue;

            $cantidad = $pedidos->count();
            $aCobrar = $pedidos->sum(function ($p) use ($hasSena) {
                $total = (float) ($p->total ?? 0);
                $sena = $hasSena ? (float) ($p->sena_monto ?? 0) : 0.0;
                return max(0, $total - $sena);
            });

            $aCobrarFmt = number_format($aCobrar, 0, ',', '.');
            $titulo = $cantidad === 1
                ? 'Tenés 1 pedido para entregar hoy'
                : "Tenés {$cantidad} pedidos para entregar hoy";
            $cuerpo = $aCobrar > 0
                ? "Total estimado a cobrar: \${$aCobrarFmt}. Tocá para ver la hoja de ruta."
                : 'Tocá para revisar el detalle en Pedidos.';

            if ($dryRun) {
                $this->line("[DRY-RUN] Local #{$localId}: {$titulo} — {$cuerpo}");
                $notificados++;
                continue;
            }

            $res = $push->sendToLocalOwner((int) $localId, [
                'title' => $titulo,
                'body'  => $cuerpo,
                'url'   => '/pedidos',
                'tag'   => "qhatu-resumen-entregas-{$hoy}-{$localId}",
            ]);

            $this->line("Local #{$localId}: {$cantidad} pedido(s) — enviados: {$res['sent']}");
            $notificados++;
        }

        $this->info("Resumen matutino procesado para {$notificados} local(es).");
        return 0;
    }
}
