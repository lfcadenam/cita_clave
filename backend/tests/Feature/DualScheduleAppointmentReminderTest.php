<?php

namespace Tests\Feature;

use App\Enums\AppointmentStatus;
use App\Enums\PaymentMethod;
use App\Models\Appointment;
use App\Models\Category;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class DualScheduleAppointmentReminderTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected Service $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\SuperAdminSeeder::class);
        $this->seed(\Database\Seeders\DemoDataSeeder::class);

        $this->tenant = Tenant::first();
        $this->service = Service::first();

        config([
            'app.timezone' => 'America/Bogota',
            'mail.notifications_enabled' => true,
        ]);
    }

    public function test_weekday_schedule_processes_tomorrow_appointments(): void
    {
        Mail::fake();

        // Simulamos un miércoles (ej. 2026-10-21)
        Carbon::setTestNow('2026-10-21 10:00:00');

        $tomorrow = '2026-10-22'; // Jueves

        $appointment = Appointment::create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Valentina Gomez',
            'client_phone' => '3120001122',
            'client_email' => 'valentina@example.com',
            'appointment_date' => $tomorrow,
            'start_time' => '10:00:00',
            'end_time' => '11:00:00',
            'total_amount' => 70000,
            'deposit_amount' => 20000,
            'deposit_paid' => 20000,
            'balance_due' => 50000,
            'status' => AppointmentStatus::CONFIRMED,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
            'reminder_24h_sent_at' => null,
        ]);

        // Ejecutar comando con target=tomorrow (o auto en miércoles)
        $this->artisan('appointments:send-reminders --target=tomorrow')
            ->expectsOutputToContain('Día siguiente inmediato (mañana)')
            ->expectsOutputToContain("Buscando citas confirmadas para: {$tomorrow}")
            ->expectsOutputToContain('Recordatorios enviados: 1/1')
            ->assertExitCode(0);

        $this->assertNotNull($appointment->fresh()->reminder_24h_sent_at);
    }

    public function test_saturday_schedule_processes_monday_when_monday_is_not_holiday(): void
    {
        Mail::fake();

        // Simulamos el Sábado 24 de Octubre de 2026 (El lunes 26 de Octubre NO es festivo)
        Carbon::setTestNow('2026-10-24 10:00:00');

        $monday = '2026-10-26';

        $appointment = Appointment::create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Catalina Restrepo',
            'client_phone' => '3157778899',
            'client_email' => 'catalina@example.com',
            'appointment_date' => $monday,
            'start_time' => '14:00:00',
            'end_time' => '15:00:00',
            'total_amount' => 70000,
            'deposit_amount' => 20000,
            'deposit_paid' => 20000,
            'balance_due' => 50000,
            'status' => AppointmentStatus::CONFIRMED,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
            'reminder_24h_sent_at' => null,
        ]);

        // Ejecutar comando con target=next-business-day (o auto en sábado)
        $this->artisan('appointments:send-reminders --target=next-business-day')
            ->expectsOutputToContain('Siguiente día hábil tras fin de semana')
            ->expectsOutputToContain("Buscando citas confirmadas para: {$monday}")
            ->expectsOutputToContain('Recordatorios enviados: 1/1')
            ->assertExitCode(0);

        $this->assertNotNull($appointment->fresh()->reminder_24h_sent_at);
    }

    public function test_saturday_schedule_processes_tuesday_when_monday_is_holiday(): void
    {
        Mail::fake();

        // Simulamos el Sábado 31 de Octubre de 2026:
        // Domingo 1 de Nov: Fin de semana
        // Lunes 2 de Nov: Festivo oficial en Colombia (Todos los Santos)
        // -> Siguiente día hábil: Martes 3 de Noviembre de 2026
        Carbon::setTestNow('2026-10-31 10:00:00');

        $tuesday = '2026-11-03';

        // Cita para el Martes 3 de Noviembre
        $appointment = Appointment::create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Daniela Morales',
            'client_phone' => '3189991122',
            'client_email' => 'daniela@example.com',
            'appointment_date' => $tuesday,
            'start_time' => '11:00:00',
            'end_time' => '12:00:00',
            'total_amount' => 70000,
            'deposit_amount' => 20000,
            'deposit_paid' => 20000,
            'balance_due' => 50000,
            'status' => AppointmentStatus::CONFIRMED,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
            'reminder_24h_sent_at' => null,
        ]);

        // Ejecutar comando en auto (al ser sábado, salta al martes por el puente festivo)
        $this->artisan('appointments:send-reminders')
            ->expectsOutputToContain('Todos los Santos')
            ->expectsOutputToContain("Buscando citas confirmadas para: {$tuesday}")
            ->expectsOutputToContain('Recordatorios enviados: 1/1')
            ->assertExitCode(0);

        $this->assertNotNull($appointment->fresh()->reminder_24h_sent_at);
    }
}
