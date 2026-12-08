<?php

namespace App\Services;

use App\Models\PushSubscription;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class PushNotificationService
{
    /**
     * Verifica que la librería minishlink/web-push esté instalada y las claves VAPID configuradas.
     */
    public function isConfigured(): bool
    {
        return class_exists(\Minishlink\WebPush\WebPush::class)
            && !empty(config('webpush.public_key'))
            && !empty(config('webpush.private_key'))
            && Schema::hasTable('push_subscriptions');
    }

    /**
     * Envía una notificación Push a todos los dispositivos del dueño/POS de un local.
     */
    public function sendToLocalOwner(int $localId, array $payload): array
    {
        if (!$this->isConfigured()) {
            return ['sent' => 0, 'failed' => 0, 'skipped' => true];
        }

        $subs = PushSubscription::where('id_local', $localId)
            ->where('audience', 'owner')
            ->get();

        return $this->dispatchBatch($subs, $payload);
    }

    /**
     * Envía una notificación Push a un dispositivo puntual identificado por endpoint_hash
     * (por ejemplo, al cliente final que sacó un turno desde su navegador/app).
     */
    public function sendToEndpointHash(string $endpointHash, array $payload): array
    {
        if (!$this->isConfigured() || empty($endpointHash)) {
            return ['sent' => 0, 'failed' => 0, 'skipped' => true];
        }

        $subs = PushSubscription::where('endpoint_hash', $endpointHash)->get();

        return $this->dispatchBatch($subs, $payload);
    }

    /**
     * Envía una notificación Push a TODOS los usuarios suscriptos (guía y app instalada).
     * Ideal para anunciar un local nuevo en Qhatu.
     */
    public function broadcastToGuia(array $payload): array
    {
        if (!$this->isConfigured()) {
            return ['sent' => 0, 'failed' => 0, 'skipped' => true];
        }

        $subs = PushSubscription::all();

        return $this->dispatchBatch($subs, $payload);
    }

    /**
     * Envía el lote usando minishlink/web-push y limpia automáticamente suscripciones vencidas (404/410).
     */
    private function dispatchBatch(Collection $subscriptions, array $payload): array
    {
        if ($subscriptions->isEmpty()) {
            return ['sent' => 0, 'failed' => 0];
        }

        $sent = 0;
        $failed = 0;

        try {
            $auth = [
                'VAPID' => [
                    'subject'    => config('webpush.subject', 'mailto:soporte@qhatu.app'),
                    'publicKey'  => config('webpush.public_key'),
                    'privateKey' => config('webpush.private_key'),
                ],
            ];

            $webPush = new \Minishlink\WebPush\WebPush($auth);
            $webPush->setReuseVAPIDHeaders(true);

            $jsonPayload = json_encode([
                'title' => $payload['title'] ?? 'Qhatu',
                'body'  => $payload['body'] ?? '',
                'url'   => $payload['url'] ?? '/',
                'tag'   => $payload['tag'] ?? 'qhatu-notif',
                'icon'  => $payload['icon'] ?? '/icon-192.png',
            ], JSON_UNESCAPED_UNICODE);

            foreach ($subscriptions as $sub) {
                $subscription = \Minishlink\WebPush\Subscription::create([
                    'endpoint'        => $sub->endpoint,
                    'publicKey'       => $sub->p256dh,
                    'authToken'       => $sub->auth,
                    'contentEncoding' => 'aesgcm',
                ]);
                $webPush->queueNotification($subscription, $jsonPayload);
            }

            foreach ($webPush->flush() as $report) {
                if ($report->isSuccess()) {
                    $sent++;
                } else {
                    $failed++;
                    if ($report->isSubscriptionExpired()) {
                        $hash = hash('sha256', $report->getEndpoint());
                        PushSubscription::where('endpoint_hash', $hash)->delete();
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning('[WebPush] Error enviando notificación: ' . $e->getMessage());
        }

        return ['sent' => $sent, 'failed' => $failed];
    }
}
