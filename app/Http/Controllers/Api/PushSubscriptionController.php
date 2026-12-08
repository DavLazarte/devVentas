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
}
