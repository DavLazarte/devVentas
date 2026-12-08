<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class GenerateVapidKeys extends Command
{
    protected $signature = 'push:generar-vapid';
    protected $description = 'Genera un par de claves VAPID gratuitas (pública y privada) para Web Push';

    public function handle()
    {
        if (!class_exists(\Minishlink\WebPush\VAPID::class)) {
            $this->error('Primero instalá la librería con: composer require minishlink/web-push');
            return 1;
        }

        $keys = \Minishlink\WebPush\VAPID::createVapidKeys();

        $this->info('Claves VAPID generadas con éxito. Copiá estas líneas en tu .env de Laravel:');
        $this->line('');
        $this->line('VAPID_PUBLIC_KEY=' . $keys['publicKey']);
        $this->line('VAPID_PRIVATE_KEY=' . $keys['privateKey']);
        $this->line('VAPID_SUBJECT=mailto:soporte@qhatu.app');
        $this->line('');
        $this->comment('Tip: El frontend lee la clave pública automáticamente desde /api/push/public-key (no hace falta duplicarla en Vercel, aunque podés definir NEXT_PUBLIC_VAPID_PUBLIC_KEY si querés).');

        return 0;
    }
}
