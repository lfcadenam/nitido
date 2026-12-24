<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Hora dinámica configurada por el Super Administrador en la plataforma (por defecto 10:00 AM Colombia)
$reminderTime = '10:00';
$isReminderEnabled = true;

try {
    if (\Illuminate\Support\Facades\Schema::hasTable('system_settings')) {
        $reminderTime = \App\Models\SystemSetting::get('appointment_reminder_time', '10:00');
        $rawEnabled = \App\Models\SystemSetting::get('appointment_reminder_enabled', '1');
        $isReminderEnabled = filter_var($rawEnabled, FILTER_VALIDATE_BOOLEAN);
    }
} catch (\Throwable $e) {
    $reminderTime = '10:00';
    $isReminderEnabled = true;
}

// Programador de recordatorios inteligente CitaClave (ejecutado por el contenedor scheduler o cron)
if ($isReminderEnabled && !empty($reminderTime)) {
    // 1. Lunes a Viernes: Procesa citas del día siguiente inmediato (Martes a Sábado)
    Schedule::command('appointments:send-reminders --target=tomorrow')
        ->days([
            \Illuminate\Console\Scheduling\Schedule::MONDAY,
            \Illuminate\Console\Scheduling\Schedule::TUESDAY,
            \Illuminate\Console\Scheduling\Schedule::WEDNESDAY,
            \Illuminate\Console\Scheduling\Schedule::THURSDAY,
            \Illuminate\Console\Scheduling\Schedule::FRIDAY,
        ])
        ->dailyAt($reminderTime)
        ->timezone('America/Bogota')
        ->name('appointments-reminders-weekdays')
        ->withoutOverlapping();

    // 2. Sábados: Procesa citas del siguiente día hábil (Lunes o Martes si el lunes es festivo por Ley Emiliani)
    Schedule::command('appointments:send-reminders --target=next-business-day')
        ->saturdays()
        ->dailyAt($reminderTime)
        ->timezone('America/Bogota')
        ->name('appointments-reminders-saturdays')
        ->withoutOverlapping();
}


