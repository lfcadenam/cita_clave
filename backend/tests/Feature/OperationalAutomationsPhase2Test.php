<?php

namespace Tests\Feature;

use App\Enums\AppointmentStatus;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Waitlist;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OperationalAutomationsPhase2Test extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected Service $service;
    protected User $salonAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\SuperAdminSeeder::class);
        $this->seed(\Database\Seeders\DemoDataSeeder::class);

        $this->tenant = Tenant::oldest('id')->firstOrFail();
        $this->tenant->update([
            'whatsapp_number' => '3107778899',
            'whatsapp_driver' => 'meta',
            'meta_phone_number_id' => '123456789',
            'meta_access_token' => 'fake-meta-token',
            'domain' => 'labellenailsbog.com',
        ]);

        $this->service = Service::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->firstOrFail();
        $this->salonAdmin = User::where('role', UserRole::ADMIN)->where('tenant_id', $this->tenant->id)->firstOrFail();

        config([
            'app.timezone' => 'America/Bogota',
            'whatsapp.enabled' => true,
            'whatsapp.driver' => 'meta',
            'mail.notifications_enabled' => false,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_expire_pending_holds_releases_only_expired_unpaid_holds(): void
    {
        Http::fake([
            'https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.hold']]], 200),
        ]);

        Carbon::setTestNow('2026-10-21 10:30:00');
        $targetDate = '2026-10-22';

        // 1. Hold vencido (creado hace 25 min, sin pago ni comprobante) -> DEBE liberarse
        $expiredHold = Appointment::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Clienta Hold Vencido',
            'client_phone' => '3151112233',
            'appointment_date' => $targetDate,
            'start_time' => '09:00:00',
            'end_time' => '10:00:00',
            'total_amount' => 70000,
            'deposit_amount' => 20000,
            'deposit_paid' => 0,
            'balance_due' => 70000,
            'status' => AppointmentStatus::PENDING_DEPOSIT,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
        ]);
        $expiredHold->timestamps = false;
        $expiredHold->created_at = Carbon::parse('2026-10-21 10:05:00');
        $expiredHold->save();

        // 2. Hold reciente (creado hace 5 min) -> NO debe liberarse
        $freshHold = Appointment::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Clienta Hold Reciente',
            'client_phone' => '3154445566',
            'appointment_date' => $targetDate,
            'start_time' => '10:30:00',
            'end_time' => '11:30:00',
            'total_amount' => 70000,
            'deposit_amount' => 20000,
            'deposit_paid' => 0,
            'balance_due' => 70000,
            'status' => AppointmentStatus::PENDING_DEPOSIT,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
        ]);
        $freshHold->timestamps = false;
        $freshHold->created_at = Carbon::parse('2026-10-21 10:25:00');
        $freshHold->save();

        $this->artisan('appointments:expire-holds --minutes=15 --notify')
            ->expectsOutputToContain('Cupos temporales liberados: 1')
            ->assertExitCode(0);

        $this->assertEquals(AppointmentStatus::CANCELLED, $expiredHold->fresh()->status);
        $this->assertEquals(AppointmentStatus::PENDING_DEPOSIT, $freshHold->fresh()->status);
    }

    public function test_waitlist_auto_notifies_when_confirmed_appointment_is_cancelled(): void
    {
        Http::fake([
            'https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.waitlist']]], 200),
        ]);

        Carbon::setTestNow('2026-10-21 09:00:00');
        $slotDate = '2026-10-24';

        $appointment = Appointment::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Clienta Que Cancela',
            'client_phone' => '3120000001',
            'appointment_date' => $slotDate,
            'start_time' => '15:00:00',
            'end_time' => '16:00:00',
            'total_amount' => 80000,
            'deposit_amount' => 20000,
            'deposit_paid' => 20000,
            'balance_due' => 60000,
            'status' => AppointmentStatus::CONFIRMED,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
        ]);

        $waitlistEntry = Waitlist::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Laura En Espera',
            'client_phone' => '3189998877',
            'requested_date' => $slotDate,
            'preferred_time_range' => 'Tarde',
            'status' => 'PENDING',
        ]);

        // Cancelar cita confirmada debe disparar auto-notificación de lista de espera
        $appointment->skipObserverCancelWhatsApp = true;
        $appointment->status = AppointmentStatus::CANCELLED;
        $appointment->cancellation_reason = 'Imprevisto personal';
        $appointment->save();

        $waitlistEntry->refresh();
        $this->assertEquals('NOTIFIED', $waitlistEntry->status);
        $this->assertNotNull($waitlistEntry->notified_at);

        Http::assertSent(function ($request) {
            $body = json_encode($request->data(), JSON_UNESCAPED_SLASHES);
            return str_contains($body, '573189998877')
                && str_contains($body, 'Laura En Espera')
                && str_contains($body, 'https://labellenailsbog.com/');
        });
    }

    public function test_manual_waitlist_notify_endpoint_works_for_salon_admin(): void
    {
        Http::fake([
            'https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.wlmanual']]], 200),
        ]);

        Sanctum::actingAs($this->salonAdmin);

        $waitlistEntry = Waitlist::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Camila Espera',
            'client_phone' => '3176665544',
            'requested_date' => now()->addDays(2)->toDateString(),
            'status' => 'PENDING',
        ]);

        $res = $this->postJson("/api/v1/admin/waitlist/{$waitlistEntry->id}/notify");
        $res->assertOk()->assertJsonPath('success', true);

        $this->assertEquals('NOTIFIED', $waitlistEntry->fresh()->status);
    }

    public function test_daily_salon_summary_sends_morning_digest_to_owner(): void
    {
        Http::fake([
            'https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.summary']]], 200),
        ]);

        Carbon::setTestNow('2026-10-21 07:30:00');
        $today = '2026-10-21';

        // 2 citas confirmadas hoy (1 con asistencia confirmada, 1 pendiente)
        Appointment::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Clienta Uno',
            'client_phone' => '3110001111',
            'appointment_date' => $today,
            'start_time' => '09:00:00',
            'end_time' => '10:00:00',
            'total_amount' => 100000,
            'deposit_amount' => 30000,
            'deposit_paid' => 30000,
            'balance_due' => 70000,
            'status' => AppointmentStatus::CONFIRMED,
            'attendance_confirmed_at' => Carbon::parse('2026-10-20 12:00:00'),
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
        ]);

        Appointment::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Clienta Dos',
            'client_phone' => '3110002222',
            'appointment_date' => $today,
            'start_time' => '14:00:00',
            'end_time' => '15:30:00',
            'total_amount' => 120000,
            'deposit_amount' => 40000,
            'deposit_paid' => 40000,
            'balance_due' => 80000,
            'status' => AppointmentStatus::CONFIRMED,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
        ]);

        $this->artisan('appointments:send-daily-summary')
            ->expectsOutputToContain('Salones notificados: 1/')
            ->assertExitCode(0);

        Http::assertSent(function ($request) {
            $body = json_encode($request->data(), JSON_UNESCAPED_SLASHES);
            return str_contains($body, '573107778899')
                && str_contains($body, 'Resumen Diario')
                && str_contains($body, '150.000');
        });
    }

    public function test_auto_complete_past_appointments_marks_only_finished_confirmed_appointments(): void
    {
        Carbon::setTestNow('2026-10-21 21:00:00');

        // 1. Cita de hoy ya terminada (15:00-16:00) -> DEBE completarse
        $pastConfirmed = Appointment::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Clienta Pasada',
            'client_phone' => '3101111111',
            'appointment_date' => '2026-10-21',
            'start_time' => '15:00:00',
            'end_time' => '16:00:00',
            'total_amount' => 80000,
            'deposit_amount' => 20000,
            'deposit_paid' => 20000,
            'balance_due' => 60000,
            'status' => AppointmentStatus::CONFIRMED,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
        ]);

        // 2. Cita marcada como NO_SHOW hoy -> NO debe tocarse
        $noShow = Appointment::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Clienta No Show',
            'client_phone' => '3102222222',
            'appointment_date' => '2026-10-21',
            'start_time' => '10:00:00',
            'end_time' => '11:00:00',
            'total_amount' => 80000,
            'deposit_amount' => 20000,
            'deposit_paid' => 20000,
            'balance_due' => 60000,
            'status' => AppointmentStatus::NO_SHOW,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
        ]);

        // 3. Cita futura de mañana -> NO debe tocarse
        $future = Appointment::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Clienta Futura',
            'client_phone' => '3103333333',
            'appointment_date' => '2026-10-22',
            'start_time' => '10:00:00',
            'end_time' => '11:00:00',
            'total_amount' => 80000,
            'deposit_amount' => 20000,
            'deposit_paid' => 20000,
            'balance_due' => 60000,
            'status' => AppointmentStatus::CONFIRMED,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
        ]);

        $this->artisan('appointments:auto-complete-past --grace-minutes=30')
            ->expectsOutputToContain('Citas marcadas como COMPLETED: 1')
            ->assertExitCode(0);

        $this->assertEquals(AppointmentStatus::COMPLETED, $pastConfirmed->fresh()->status);
        $this->assertEquals(AppointmentStatus::NO_SHOW, $noShow->fresh()->status);
        $this->assertEquals(AppointmentStatus::CONFIRMED, $future->fresh()->status);
    }

    public function test_unconfirmed_attendance_alert_notifies_owner_only_about_unconfirmed_clients(): void
    {
        Http::fake([
            'https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.unconf']]], 200),
        ]);

        Carbon::setTestNow('2026-10-21 18:00:00');
        $tomorrow = '2026-10-22';

        // Cita que recibió recordatorio y NO confirmó
        Appointment::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Mariana Pendiente',
            'client_phone' => '3195554433',
            'appointment_date' => $tomorrow,
            'start_time' => '11:00:00',
            'end_time' => '12:00:00',
            'total_amount' => 90000,
            'deposit_amount' => 25000,
            'deposit_paid' => 25000,
            'balance_due' => 65000,
            'status' => AppointmentStatus::CONFIRMED,
            'reminder_24h_sent_at' => Carbon::parse('2026-10-21 10:00:00'),
            'attendance_confirmed_at' => null,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
        ]);

        // Cita que SÍ confirmó (no debe salir en la alerta)
        Appointment::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Valentina Confirmada',
            'client_phone' => '3191112233',
            'appointment_date' => $tomorrow,
            'start_time' => '14:00:00',
            'end_time' => '15:00:00',
            'total_amount' => 90000,
            'deposit_amount' => 25000,
            'deposit_paid' => 25000,
            'balance_due' => 65000,
            'status' => AppointmentStatus::CONFIRMED,
            'reminder_24h_sent_at' => Carbon::parse('2026-10-21 10:00:00'),
            'attendance_confirmed_at' => Carbon::parse('2026-10-21 11:30:00'),
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
        ]);

        $this->artisan('appointments:alert-unconfirmed')
            ->expectsOutputToContain('Salones alertados: 1')
            ->assertExitCode(0);

        Http::assertSent(function ($request) {
            $body = json_encode($request->data(), JSON_UNESCAPED_SLASHES);
            return str_contains($body, '573107778899')
                && str_contains($body, 'Mariana Pendiente')
                && !str_contains($body, 'Valentina Confirmada');
        });
    }
}
