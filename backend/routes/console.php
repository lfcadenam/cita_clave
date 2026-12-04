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
$isHoldExpiryEnabled = true;
$isDailySummaryEnabled = true;
$isUnconfirmedAlertEnabled = true;
$isAutoCompleteEnabled = true;
$isReactivationEnabled = true;
$isPostServiceEnabled = true;

try {
    if (\Illuminate\Support\Facades\Schema::hasTable('system_settings')) {
        $reminderTime = \App\Models\SystemSetting::get('appointment_reminder_time', '10:00');
        $rawEnabled = \App\Models\SystemSetting::get('appointment_reminder_enabled', '1');
        $isReminderEnabled = filter_var($rawEnabled, FILTER_VALIDATE_BOOLEAN);

        $isHoldExpiryEnabled = filter_var(\App\Models\SystemSetting::get('hold_expiry_enabled', '1'), FILTER_VALIDATE_BOOLEAN);
        $isDailySummaryEnabled = filter_var(\App\Models\SystemSetting::get('daily_summary_enabled', '1'), FILTER_VALIDATE_BOOLEAN);
        $isUnconfirmedAlertEnabled = filter_var(\App\Models\SystemSetting::get('unconfirmed_alert_enabled', '1'), FILTER_VALIDATE_BOOLEAN);
        $isAutoCompleteEnabled = filter_var(\App\Models\SystemSetting::get('auto_complete_past_enabled', '1'), FILTER_VALIDATE_BOOLEAN);
        $isReactivationEnabled = filter_var(\App\Models\SystemSetting::get('customer_reactivation_enabled', '1'), FILTER_VALIDATE_BOOLEAN);
        $isPostServiceEnabled = filter_var(\App\Models\SystemSetting::get('post_service_followup_enabled', '1'), FILTER_VALIDATE_BOOLEAN);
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

// 3. Expiración automática de apartados temporales (holds > 15 min sin comprobante)
if ($isHoldExpiryEnabled) {
    Schedule::command('appointments:expire-holds --minutes=15')
        ->everyFiveMinutes()
        ->timezone('America/Bogota')
        ->name('appointments-expire-holds')
        ->withoutOverlapping();
}

// 4. Resumen diario matutino por WhatsApp a cada salón activo (Lunes a Sábado 07:30 AM Colombia)
if ($isDailySummaryEnabled) {
    Schedule::command('appointments:send-daily-summary')
        ->days([
            \Illuminate\Console\Scheduling\Schedule::MONDAY,
            \Illuminate\Console\Scheduling\Schedule::TUESDAY,
            \Illuminate\Console\Scheduling\Schedule::WEDNESDAY,
            \Illuminate\Console\Scheduling\Schedule::THURSDAY,
            \Illuminate\Console\Scheduling\Schedule::FRIDAY,
            \Illuminate\Console\Scheduling\Schedule::SATURDAY,
        ])
        ->dailyAt('07:30')
        ->timezone('America/Bogota')
        ->name('appointments-daily-summary')
        ->withoutOverlapping();
}

// 5. Alerta de citas confirmadas del día siguiente sin confirmación de asistencia (Lunes a Sábado 18:00 Colombia)
if ($isUnconfirmedAlertEnabled) {
    Schedule::command('appointments:alert-unconfirmed')
        ->days([
            \Illuminate\Console\Scheduling\Schedule::MONDAY,
            \Illuminate\Console\Scheduling\Schedule::TUESDAY,
            \Illuminate\Console\Scheduling\Schedule::WEDNESDAY,
            \Illuminate\Console\Scheduling\Schedule::THURSDAY,
            \Illuminate\Console\Scheduling\Schedule::FRIDAY,
            \Illuminate\Console\Scheduling\Schedule::SATURDAY,
        ])
        ->dailyAt('18:00')
        ->timezone('America/Bogota')
        ->name('appointments-alert-unconfirmed')
        ->withoutOverlapping();
}

// 6. Cierre nocturno automático de citas pasadas (CONFIRMED / IN_PROGRESS -> COMPLETED a las 21:00 Colombia)
if ($isAutoCompleteEnabled) {
    Schedule::command('appointments:auto-complete-past --grace-minutes=30')
        ->dailyAt('21:00')
        ->timezone('America/Bogota')
        ->name('appointments-auto-complete-past')
        ->withoutOverlapping();
}

// 7. Reactivación CRM semanal de clientas inactivas (solo salones con reactivation_enabled = true)
if ($isReactivationEnabled) {
    Schedule::command('customers:send-reactivation --limit=25')
        ->wednesdays()
        ->at('11:00')
        ->timezone('America/Bogota')
        ->name('customers-crm-reactivation')
        ->withoutOverlapping();
}

// 8. Seguimiento post-servicio + solicitud de reseña Google Maps (solo salones con post_service_followup_enabled = true)
if ($isPostServiceEnabled) {
    Schedule::command('appointments:send-post-service')
        ->hourly()
        ->between('10:00', '22:00')
        ->timezone('America/Bogota')
        ->name('appointments-post-service-followup')
        ->withoutOverlapping();
}


