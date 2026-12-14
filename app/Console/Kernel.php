<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        // Recordatorios Web Push 1 hora antes de cada turno fijo (cliente + dueño)
        $schedule->command('push:recordatorios-turnos')
            ->everyTenMinutes()
            ->withoutOverlapping();

        // Resumen matutino de entregas del día (08:30 hs Argentina)
        $schedule->command('push:resumen-entregas-hoy')
            ->dailyAt('08:30')
            ->timezone('America/Argentina/Buenos_Aires')
            ->withoutOverlapping();

        // Recordatorio de próximos controles / services de Fichas (09:00 hs Argentina)
        $schedule->command('push:proximos-controles')
            ->dailyAt('09:00')
            ->timezone('America/Argentina/Buenos_Aires')
            ->withoutOverlapping();
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
