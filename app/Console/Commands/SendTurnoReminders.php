<?php

namespace App\Console\Commands;

use App\Models\Pedido;
use App\Services\PushNotificationService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class SendTurnoReminders extends Command
{
    protected $signature = 'push:recordatorios-turnos';
    protected $description = 'Envía recordatorios Web Push 1 hora antes al cliente y al dueño del local (con acceso a WhatsApp)';

    public function handle(PushNotificationService $push)
    {
        if (!$push->isConfigured() || !Schema::hasColumn('pedidos', 'recordatorio_enviado_at')) {
            return 0;
        }

        $tz = 'America/Argentina/Buenos_Aires';
        $ahora = Carbon::now($tz);
        $hoy = $ahora->toDateString();

        // Ventana de 45 a 75 minutos antes del turno (el cron corre cada 10 min)
        $desde = $ahora->copy()->addMinutes(45)->format('H:i:s');
        $hasta = $ahora->copy()->addMinutes(75)->format('H:i:s');

        $turnos = Pedido::with(['local', 'detalles.servicio'])
            ->where('tipo_pedido', 'servicio')
            ->where('estado_atencion', 'en_espera')
            ->whereDate('fecha_servicio', $hoy)
            ->whereNotNull('hora_inicio')
            ->whereNull('recordatorio_enviado_at')
            ->whereBetween('hora_inicio', [$desde, $hasta])
            ->get();

        $enviados = 0;

        foreach ($turnos as $turno) {
            $horaFmt = substr((string) $turno->hora_inicio, 0, 5);
            $localNombre = $turno->local?->nombre ?? 'el local';
            $servicioNombre = $turno->detalles->first()?->servicio?->nombre ?? 'tu turno';
            $clienteNombre = $turno->nombre_cliente ?: 'Un cliente';

            // 1. Push al cliente final (si tenía notificaciones activas cuando sacó el turno)
            if (!empty($turno->push_endpoint_hash)) {
                $push->sendToEndpointHash($turno->push_endpoint_hash, [
                    'title' => "¡Tu turno en {$localNombre} es en 1 hora!",
                    'body'  => "{$servicioNombre} hoy a las {$horaFmt} hs.",
                    'url'   => $turno->token_publico ? "/tienda/turno/{$turno->token_publico}" : '/tienda',
                    'tag'   => "qhatu-rec-cli-{$turno->id}",
                ]);
            }

            // 2. Push al dueño del local sugiriendo enviar recordatorio por WhatsApp
            $push->sendToLocalOwner((int) $turno->id_local, [
                'title' => "Turno en 1 hora: {$clienteNombre} ({$horaFmt} hs)",
                'body'  => "{$servicioNombre} · Tocá para enviarle recordatorio por WhatsApp.",
                'url'   => '/turnos',
                'tag'   => "qhatu-rec-owner-{$turno->id}",
            ]);

            $turno->recordatorio_enviado_at = Carbon::now();
            $turno->save();
            $enviados++;
        }

        if ($enviados > 0) {
            $this->info("Recordatorios procesados: {$enviados}");
        }

        return 0;
    }
}
