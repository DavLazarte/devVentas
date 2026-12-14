<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Local;
use App\Models\PushSubscription;
use App\Services\PushNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

class PushSubscriptionController extends Controller
{
    /**
     * GET /api/push/public-key
     * Devuelve la clave pública VAPID para que el navegador suscriba al usuario.
     */
    public function publicKey()
    {
        return response()->json([
            'publicKey' => config('webpush.public_key', ''),
            'enabled'   => !empty(config('webpush.public_key')),
        ]);
    }

    /**
     * POST /api/push/subscribe
     * Guarda o actualiza la suscripción Web Push del navegador/PWA.
     * Funciona tanto para visitantes de /tienda (audience = 'guia') como para dueños en el POS (audience = 'owner').
     */
    public function subscribe(Request $request)
    {
        if (!Schema::hasTable('push_subscriptions')) {
            return response()->json(['message' => 'Tabla push_subscriptions pendiente de migración.'], 503);
        }

        $request->validate([
            'endpoint'       => 'required|string|max:2000',
            'keys.p256dh'    => 'required|string|max:255',
            'keys.auth'      => 'required|string|max:255',
            'audience'       => 'nullable|in:owner,guia',
        ]);

        // Intentar leer usuario autenticado si mandó Bearer token
        $user = Auth::guard('sanctum')->user();
        $localId = null;
        $audience = $request->input('audience', 'guia');

        if ($user) {
            $local = Local::where('id_user', $user->id)->first();
            $localId = $local?->id;
            if ($audience === 'owner' && !$localId) {
                $audience = 'guia';
            }
        } else {
            $audience = 'guia';
        }

        $endpoint = $request->input('endpoint');
        $hash = hash('sha256', $endpoint);

        $sub = PushSubscription::updateOrCreate(
            ['endpoint_hash' => $hash],
            [
                'endpoint'   => $endpoint,
                'p256dh'     => $request->input('keys.p256dh'),
                'auth'       => $request->input('keys.auth'),
                'audience'   => $audience,
                'user_id'    => $user?->id,
                'id_local'   => $localId,
                'user_agent' => substr((string) $request->userAgent(), 0, 255),
            ]
        );

        return response()->json([
            'message'  => 'Notificaciones activadas',
            'audience' => $sub->audience,
        ]);
    }

    /**
     * POST /api/push/unsubscribe
     */
    public function unsubscribe(Request $request)
    {
        if (!Schema::hasTable('push_subscriptions')) {
            return response()->json(['message' => 'OK']);
        }

        $request->validate([
            'endpoint' => 'required|string|max:2000',
        ]);

        $hash = hash('sha256', $request->input('endpoint'));
        PushSubscription::where('endpoint_hash', $hash)->delete();

        return response()->json(['message' => 'Notificaciones desactivadas']);
    }

    /**
     * POST /api/push/test (auth:sanctum)
     * Envía una notificación de prueba al local del usuario logueado.
     */
    public function sendTest(Request $request, PushNotificationService $push)
    {
        $user = $request->user();
        $local = Local::where('id_user', $user->id)->first();

        if (!$local) {
            return response()->json(['message' => 'No tenés un local asignado.'], 403);
        }

        if (!$push->isConfigured()) {
            return response()->json([
                'message' => 'Falta configurar las claves VAPID o instalar minishlink/web-push en el servidor.',
            ], 422);
        }

        $result = $push->sendToLocalOwner($local->id, [
            'title' => 'Qhatu · Notificación de prueba',
            'body'  => "¡Todo listo en {$local->nombre}! Vas a recibir alertas de turnos y pedidos acá.",
            'url'   => '/pedidos',
            'tag'   => 'qhatu-test',
        ]);

        return response()->json([
            'message' => $result['sent'] > 0
                ? "Notificación enviada a {$result['sent']} dispositivo(s)."
                : 'No se encontraron dispositivos suscriptos para este local. Activá primero las alertas en este navegador.',
            'result' => $result,
        ]);
    }

    /**
     * POST /api/superadmin/locales/{id}/notificar-nuevo (auth:sanctum + admin)
     * Envía un push global avisando a todos los usuarios que este local se sumó a Qhatu.
     */
    public function notifyNewLocal(Request $request, $id, PushNotificationService $push)
    {
        $user = $request->user();
        if (!$user || ((int) $user->role_id !== 1 && $user->role?->name !== 'admin')) {
            return response()->json(['message' => 'Acceso denegado'], 403);
        }

        $local = Local::findOrFail($id);

        if (!$push->isConfigured()) {
            return response()->json([
                'message' => 'Falta configurar las claves VAPID o instalar minishlink/web-push en el servidor.',
            ], 422);
        }

        $result = $push->broadcastToGuia([
            'title' => '¡Nuevo local en Qhatu!',
            'body'  => "{$local->nombre} ya está disponible en la guía. Entrá a conocerlo.",
            'url'   => "/tienda/local/{$local->slug}",
            'tag'   => "qhatu-nuevo-local-{$local->id}",
        ]);

        return response()->json([
            'message' => "Aviso enviado a {$result['sent']} dispositivo(s).",
            'result'  => $result,
        ]);
    }

    /**
     * GET /api/notificaciones/resumen (auth:sanctum)
     * Devuelve alertas accionables en vivo para la campanita del POS (0 migraciones):
     * - Turnos pendientes de confirmación manual (+15 min cierre)
     * - Pedidos activos (atrasados / hoy / sin fecha)
     * - Próximos controles / services de Fichas (vencidos últimos 3 días, hoy o mañana)
     */
    public function resumenAlertas(Request $request)
    {
        $user = $request->user();
        $local = Local::where('id_user', $user->id)->first();
        if (!$local) {
            return response()->json(['total' => 0, 'items' => []]);
        }

        $hoy = \Carbon\Carbon::today('America/Argentina/Buenos_Aires');
        $hoyStr = $hoy->toDateString();
        $mananaStr = $hoy->copy()->addDay()->toDateString();
        $hace3Str = $hoy->copy()->subDays(3)->toDateString();

        $items = [];

        // 1. Turnos por confirmar manualmente
        $turnosPorConfirmar = \App\Models\Pedido::where('id_local', $local->id)
            ->where('tipo_pedido', 'servicio')
            ->where('estado_atencion', 'en_espera')
            ->where('estado_reserva', 'pendiente')
            ->whereDate('fecha_servicio', '>=', $hoyStr)
            ->orderBy('fecha_servicio', 'asc')
            ->orderBy('hora_inicio', 'asc')
            ->limit(5)
            ->get(['id', 'nombre_cliente', 'fecha_servicio', 'hora_inicio']);

        foreach ($turnosPorConfirmar as $t) {
            $hora = $t->hora_inicio ? substr((string) $t->hora_inicio, 0, 5) . ' hs' : '';
            $fecha = $t->fecha_servicio ? \Carbon\Carbon::parse($t->fecha_servicio)->format('d/m') : '';
            $items[] = [
                'id'      => "turno-pend-{$t->id}",
                'tipo'    => 'turno',
                'nivel'   => 'urgente',
                'titulo'  => 'Turno por confirmar',
                'detalle' => trim("{$t->nombre_cliente} · {$fecha} {$hora}"),
                'url'     => '/turnos',
            ];
        }

        // 1b. Turnos nuevos agendados en las últimas 24 hs (en espera)
        $hace24h = \Carbon\Carbon::now('America/Argentina/Buenos_Aires')->subDay();
        $turnosNuevos = \App\Models\Pedido::with('detalles.servicio')
            ->where('id_local', $local->id)
            ->where('tipo_pedido', 'servicio')
            ->where('estado_atencion', 'en_espera')
            ->where('estado_reserva', '!=', 'pendiente')
            ->where('created_at', '>=', $hace24h)
            ->orderByDesc('created_at')
            ->limit(5)
            ->get();

        foreach ($turnosNuevos as $t) {
            $serv = $t->detalles->first()?->servicio?->nombre ?? 'Turno';
            $hora = $t->hora_inicio ? substr((string) $t->hora_inicio, 0, 5) . ' hs' : '';
            $fecha = $t->fecha_servicio ? \Carbon\Carbon::parse($t->fecha_servicio)->format('d/m') : '';
            $items[] = [
                'id'      => "turno-nuevo-{$t->id}",
                'tipo'    => 'turno',
                'nivel'   => 'atencion',
                'titulo'  => 'Nuevo turno agendado',
                'detalle' => trim("{$t->nombre_cliente} · {$serv} {$fecha} {$hora}"),
                'url'     => '/turnos',
            ];
        }

        // 1c. Turnos cancelados en las últimas 24 hs
        $turnosCancelados = \App\Models\Pedido::with('detalles.servicio')
            ->where('id_local', $local->id)
            ->where('tipo_pedido', 'servicio')
            ->where('estado_reserva', 'cancelada')
            ->where('updated_at', '>=', $hace24h)
            ->orderByDesc('updated_at')
            ->limit(5)
            ->get();

        foreach ($turnosCancelados as $t) {
            $serv = $t->detalles->first()?->servicio?->nombre ?? 'Turno';
            $hora = $t->hora_inicio ? substr((string) $t->hora_inicio, 0, 5) . ' hs' : '';
            $items[] = [
                'id'      => "turno-canc-{$t->id}",
                'tipo'    => 'turno',
                'nivel'   => 'urgente',
                'titulo'  => 'Turno cancelado',
                'detalle' => trim("{$t->nombre_cliente} · {$serv} {$hora}"),
                'url'     => '/turnos',
            ];
        }

        // 2. Pedidos pendientes / en proceso (atrasados, hoy o nuevos)
        $pedidosBase = \App\Models\Pedido::where('id_local', $local->id)
            ->where(function ($q) {
                $q->where('tipo_pedido', '!=', 'servicio')
                  ->orWhereNull('tipo_pedido');
            })
            ->whereDoesntHave('detalles', function ($qd) {
                $qd->whereNotNull('idservicio');
            })
            ->whereIn('estado', ['pendiente', 'en_proceso']);

        $atrasadosCount = (clone $pedidosBase)->whereNotNull('fecha_servicio')->whereDate('fecha_servicio', '<', $hoyStr)->count();
        $hoyPedidosCount = (clone $pedidosBase)->whereNotNull('fecha_servicio')->whereDate('fecha_servicio', '=', $hoyStr)->count();
        $sinFechaCount = (clone $pedidosBase)->whereNull('fecha_servicio')->where('estado', 'pendiente')->count();

        if ($atrasadosCount > 0) {
            $items[] = [
                'id'      => 'pedidos-atrasados',
                'tipo'    => 'pedido',
                'nivel'   => 'urgente',
                'titulo'  => $atrasadosCount === 1 ? '1 pedido atrasado' : "{$atrasadosCount} pedidos atrasados",
                'detalle' => 'Tenés entregas con fecha pasada pendientes.',
                'url'     => '/pedidos?entrega=atrasados',
            ];
        }

        if ($hoyPedidosCount > 0) {
            $items[] = [
                'id'      => 'pedidos-hoy',
                'tipo'    => 'pedido',
                'nivel'   => 'atencion',
                'titulo'  => $hoyPedidosCount === 1 ? '1 pedido para entregar hoy' : "{$hoyPedidosCount} pedidos para entregar hoy",
                'detalle' => 'Revisalos en Pedidos o abrí la Hoja de Ruta.',
                'url'     => '/pedidos?entrega=hoy',
            ];
        }

        if ($sinFechaCount > 0) {
            $items[] = [
                'id'      => 'pedidos-nuevos',
                'tipo'    => 'pedido',
                'nivel'   => 'info',
                'titulo'  => $sinFechaCount === 1 ? '1 pedido nuevo pendiente' : "{$sinFechaCount} pedidos nuevos pendientes",
                'detalle' => 'Ingresados sin fecha asignada.',
                'url'     => '/pedidos',
            ];
        }

        // 3. Próximos controles / services de Fichas (vencidos 3d, hoy o mañana)
        if (Schema::hasTable('historial_registros')) {
            $controlesCount = \App\Models\HistorialRegistro::where('id_local', $local->id)
                ->whereNotNull('proximo_control')
                ->whereBetween('proximo_control', [$hace3Str, $mananaStr])
                ->count();

            if ($controlesCount > 0) {
                $items[] = [
                    'id'      => 'controles-proximos',
                    'tipo'    => 'control',
                    'nivel'   => 'info',
                    'titulo'  => $controlesCount === 1 ? '1 control / service próximo' : "{$controlesCount} controles / services próximos",
                    'detalle' => 'Para hoy, mañana o vencidos recientes.',
                    'url'     => '/',
                ];
            }
        }

        return response()->json([
            'total' => count($items),
            'items' => $items,
        ]);
    }
}
