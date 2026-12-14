<?php

namespace App\Console\Commands;

use App\Models\HistorialRegistro;
use App\Services\PushNotificationService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class SendUpcomingControlsReminder extends Command
{
    protected $signature = 'push:proximos-controles {--dry-run : Muestra qué avisos se enviarían sin disparar Push}';
    protected $description = 'Envía un aviso Web Push diario al dueño del local con los controles/services próximos (hoy, mañana o en 3 días)';

    public function handle(PushNotificationService $push)
    {
        $dryRun = (bool) $this->option('dry-run');

        if (!Schema::hasTable('historial_registros')) {
            $this->info('Tabla historial_registros no existe aún.');
            return 0;
        }

        if (!$dryRun && !$push->isConfigured()) {
            $this->warn('Web Push no está configurado.');
            return 0;
        }

        $hoy = Carbon::today('America/Argentina/Buenos_Aires');
        $fechasObjetivo = [
            $hoy->toDateString(),
            $hoy->copy()->addDay()->toDateString(),
            $hoy->copy()->addDays(3)->toDateString(),
        ];

        $porLocal = HistorialRegistro::with(['ficha.cliente'])
            ->whereIn('proximo_control', $fechasObjetivo)
            ->get()
            ->groupBy('id_local');

        if ($porLocal->isEmpty()) {
            $this->info('Sin controles/services próximos para hoy, mañana o dentro de 3 días.');
            return 0;
        }

        $notificados = 0;

        foreach ($porLocal as $localId => $registros) {
            if (!$localId) continue;

            $cantidad = $registros->count();
            $primero = $registros->first();
            $fichaTitulo = $primero->ficha?->titulo ?? $primero->titulo;
            $clienteNombre = $primero->ficha?->cliente?->nombre ?? 'un cliente';

            $titulo = $cantidad === 1
                ? "Próximo control: {$fichaTitulo} ({$clienteNombre})"
                : "Tenés {$cantidad} controles / services próximos";

            $cuerpo = $cantidad === 1
                ? "{$primero->titulo} · Fecha: " . Carbon::parse($primero->proximo_control)->format('d/m') . '. Tocá para avisar por WhatsApp.'
                : 'Revisalos en tu panel de inicio y enviá recordatorio por WhatsApp.';

            if ($dryRun) {
                $this->line("[DRY-RUN] Local #{$localId}: {$titulo} — {$cuerpo}");
                $notificados++;
                continue;
            }

            $res = $push->sendToLocalOwner((int) $localId, [
                'title' => $titulo,
                'body'  => $cuerpo,
                'url'   => '/',
                'tag'   => "qhatu-controles-{$hoy->toDateString()}-{$localId}",
            ]);

            $this->line("Local #{$localId}: {$cantidad} control(es) — enviados: {$res['sent']}");
            $notificados++;
        }

        $this->info("Recordatorios de controles procesados para {$notificados} local(es).");
        return 0;
    }
}
