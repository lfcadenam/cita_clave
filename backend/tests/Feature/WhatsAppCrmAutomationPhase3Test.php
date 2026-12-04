<?php

namespace Tests\Feature;

use App\Enums\AppointmentStatus;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\BroadcastCampaign;
use App\Models\BroadcastRecipient;
use App\Models\Customer;
use App\Models\ReminderJobRun;
use App\Models\ReminderJobRunLog;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WhatsAppCrmAutomationPhase3Test extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected Service $service;
    protected User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\SuperAdminSeeder::class);
        $this->seed(\Database\Seeders\DemoDataSeeder::class);

        $this->tenant = Tenant::oldest('id')->firstOrFail();
        $this->tenant->update([
            'whatsapp_number' => '3107778899',
            'whatsapp_driver' => 'meta',
            'meta_phone_number_id' => '9876543210',
            'meta_access_token' => 'fake-meta-token-p3',
            'domain' => 'labellenailsbog.com',
            'google_review_url' => 'https://g.page/r/labelle-nails/review',
            'reactivation_enabled' => false,
            'reactivation_days' => 30,
            'post_service_followup_enabled' => false,
            'post_service_delay_hours' => 2,
        ]);

        $this->service = Service::withoutGlobalScopes()
            ->where('tenant_id', $this->tenant->id)
            ->firstOrFail();

        $this->superAdmin = User::where('role', UserRole::SUPER_ADMIN)->firstOrFail();

        config([
            'app.timezone' => 'America/Bogota',
            'whatsapp.enabled' => true,
            'whatsapp.driver' => 'meta',
            'whatsapp.meta.app_secret' => '',
            'mail.notifications_enabled' => false,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function createFixtureAppointment(array $attributes): Appointment
    {
        $prevEnabled = config('whatsapp.enabled');
        config(['whatsapp.enabled' => false]);
        try {
            return Appointment::withoutGlobalScopes()->create($attributes);
        } finally {
            config(['whatsapp.enabled' => $prevEnabled]);
        }
    }

    public function test_reminder_persists_wamid_and_meta_webhook_updates_delivery_read_and_failed_statuses(): void
    {
        Carbon::setTestNow('2026-11-10 10:00:00');
        $targetDate = '2026-11-11';

        $aptOk = $this->createFixtureAppointment([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Valentina Rojas',
            'client_phone' => '3151002001',
            'appointment_date' => $targetDate,
            'start_time' => '09:00:00',
            'end_time' => '10:00:00',
            'total_amount' => 80000,
            'deposit_amount' => 20000,
            'deposit_paid' => 20000,
            'balance_due' => 60000,
            'status' => AppointmentStatus::CONFIRMED,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
        ]);

        $aptFail = $this->createFixtureAppointment([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Camila Torres',
            'client_phone' => '3151002002',
            'appointment_date' => $targetDate,
            'start_time' => '10:30:00',
            'end_time' => '11:30:00',
            'total_amount' => 80000,
            'deposit_amount' => 20000,
            'deposit_paid' => 20000,
            'balance_due' => 60000,
            'status' => AppointmentStatus::CONFIRMED,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
        ]);

        Http::fake([
            'https://graph.facebook.com/*' => Http::sequence()
                ->push(['messages' => [['id' => 'wamid.REMINDER_OK_001']]], 200)
                ->push(['messages' => [['id' => 'wamid.REMINDER_FAIL_002']]], 200),
        ]);

        $this->artisan('appointments:send-reminders', [
            '--date' => $targetDate,
            '--force' => true,
        ])->assertSuccessful();

        $aptOk->refresh();
        $aptFail->refresh();

        $this->assertSame('wamid.REMINDER_OK_001', $aptOk->reminder_whatsapp_wamid);
        $this->assertSame('wamid.REMINDER_FAIL_002', $aptFail->reminder_whatsapp_wamid);

        $logOk = ReminderJobRunLog::where('whatsapp_wamid', 'wamid.REMINDER_OK_001')->first();
        $logFail = ReminderJobRunLog::where('whatsapp_wamid', 'wamid.REMINDER_FAIL_002')->first();
        $this->assertNotNull($logOk);
        $this->assertNotNull($logFail);
        $this->assertSame('sent', $logOk->delivery_status);

        // Creamos también un destinatario de campaña Broadcast con wamid para validar sincronización
        $campaign = BroadcastCampaign::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Promo Noviembre',
            'message_body' => 'Aprovecha nuestra promoción de noviembre en tu salón favorito.',
            'template_name' => 'promo_noviembre',
            'audience_type' => 'all',
            'status' => 'completed',
            'total_recipients' => 1,
            'sent_count' => 1,
            'failed_count' => 0,
        ]);

        $broadcastRecipient = BroadcastRecipient::create([
            'broadcast_campaign_id' => $campaign->id,
            'client_name' => 'Sofía Méndez',
            'phone' => '573159998877',
            'status' => 'sent',
            'whatsapp_wamid' => 'wamid.BROADCAST_001',
            'sent_at' => now(),
        ]);

        // Webhook Meta: delivered + read para recordatorio 1, failed para recordatorio 2, read para broadcast
        $webhookPayload = [
            'object' => 'whatsapp_business_account',
            'entry' => [
                [
                    'changes' => [
                        [
                            'value' => [
                                'metadata' => ['phone_number_id' => '9876543210'],
                                'statuses' => [
                                    [
                                        'id' => 'wamid.REMINDER_OK_001',
                                        'status' => 'delivered',
                                        'recipient_id' => '573151002001',
                                    ],
                                    [
                                        'id' => 'wamid.REMINDER_OK_001',
                                        'status' => 'read',
                                        'recipient_id' => '573151002001',
                                    ],
                                    [
                                        'id' => 'wamid.REMINDER_FAIL_002',
                                        'status' => 'failed',
                                        'recipient_id' => '573151002002',
                                        'errors' => [
                                            ['code' => 131026, 'title' => 'Message undeliverable'],
                                        ],
                                    ],
                                    [
                                        'id' => 'wamid.BROADCAST_001',
                                        'status' => 'read',
                                        'recipient_id' => '573159998877',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->postJson('/api/v1/webhooks/whatsapp', $webhookPayload)
            ->assertOk()
            ->assertJson(['success' => true]);

        $logOk->refresh();
        $this->assertSame('read', $logOk->delivery_status);
        $this->assertNotNull($logOk->delivered_at);
        $this->assertNotNull($logOk->read_at);

        $logFail->refresh();
        $aptFail->refresh();
        $this->assertSame('failed', $logFail->delivery_status);
        $this->assertSame('failed', $logFail->whatsapp_status);
        $this->assertStringContainsString('131026', (string) $logFail->whatsapp_error);
        $this->assertSame('failed', $aptFail->reminder_whatsapp_status);
        $this->assertStringContainsString('Message undeliverable', (string) $aptFail->reminder_whatsapp_error);

        $broadcastRecipient->refresh();
        $this->assertSame('read', $broadcastRecipient->status);
        $this->assertNotNull($broadcastRecipient->delivered_at);
        $this->assertNotNull($broadcastRecipient->read_at);
    }

    public function test_webhook_incoming_affirmative_message_confirms_attendance_and_rejects_negative_intent(): void
    {
        Carbon::setTestNow('2026-11-12 11:00:00');
        $targetDate = '2026-11-13';

        $aptConfirm = $this->createFixtureAppointment([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Laura Gómez',
            'client_phone' => '3182223344',
            'appointment_date' => $targetDate,
            'start_time' => '14:00:00',
            'end_time' => '15:00:00',
            'total_amount' => 75000,
            'deposit_amount' => 20000,
            'deposit_paid' => 20000,
            'balance_due' => 55000,
            'status' => AppointmentStatus::CONFIRMED,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
            'reminder_24h_sent_at' => Carbon::now(),
            'reminder_whatsapp_status' => 'sent',
        ]);

        $aptCancelIntent = $this->createFixtureAppointment([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Andrea Silva',
            'client_phone' => '3185556677',
            'appointment_date' => $targetDate,
            'start_time' => '15:30:00',
            'end_time' => '16:30:00',
            'total_amount' => 75000,
            'deposit_amount' => 20000,
            'deposit_paid' => 20000,
            'balance_due' => 55000,
            'status' => AppointmentStatus::CONFIRMED,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
            'reminder_24h_sent_at' => Carbon::now(),
            'reminder_whatsapp_status' => 'sent',
        ]);

        // 1. Mensaje negativo / solicitud de cancelación -> NO debe marcar confirmada
        $this->postJson('/api/v1/webhooks/whatsapp', [
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => '9876543210'],
                        'messages' => [[
                            'from' => '573185556677',
                            'type' => 'text',
                            'text' => ['body' => 'Hola, no puedo asistir mañana, quiero cancelar o reagendar'],
                        ]],
                    ],
                ]],
            ]],
        ])->assertOk();

        $aptCancelIntent->refresh();
        $this->assertNull($aptCancelIntent->attendance_confirmed_at);
        $this->assertSame('sent', $aptCancelIntent->reminder_whatsapp_status);

        // 2. Mensaje afirmativo claro -> SÍ debe marcar asistencia confirmada
        $this->postJson('/api/v1/webhooks/whatsapp', [
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => '9876543210'],
                        'messages' => [[
                            'from' => '573182223344',
                            'type' => 'text',
                            'text' => ['body' => 'Sí, confirmo mi asistencia! Allí estaré'],
                        ]],
                    ],
                ]],
            ]],
        ])->assertOk();

        $aptConfirm->refresh();
        $this->assertNotNull($aptConfirm->attendance_confirmed_at);
        $this->assertSame('confirmed', $aptConfirm->reminder_whatsapp_status);
    }

    public function test_reactivation_command_contacts_only_inactive_customers_respecting_opt_in_and_cooldown(): void
    {
        Carbon::setTestNow('2026-11-18 11:00:00');

        // Clienta A: inactiva hace 45 días, sin citas futuras -> DEBE recibir reactivación
        $inactiveCustomer = Customer::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'María Inactiva',
            'phone' => '3111111111',
            'is_active' => true,
        ]);

        // Clienta B: visitó hace 45 días PERO ya tiene cita futura confirmada -> NO debe recibir
        $withFutureBooking = Customer::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Diana Con Cita',
            'phone' => '3122222222',
            'is_active' => true,
        ]);

        // Clienta C: visitó hace apenas 10 días -> NO debe recibir
        $recentCustomer = Customer::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Paula Reciente',
            'phone' => '3133333333',
            'is_active' => true,
        ]);

        $this->createFixtureAppointment([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $inactiveCustomer->id,
            'service_id' => $this->service->id,
            'client_name' => 'María Inactiva',
            'client_phone' => '3111111111',
            'appointment_date' => '2026-10-01',
            'start_time' => '10:00:00',
            'end_time' => '11:00:00',
            'total_amount' => 70000,
            'deposit_amount' => 20000,
            'deposit_paid' => 20000,
            'balance_due' => 0,
            'status' => AppointmentStatus::COMPLETED,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
        ]);

        $this->createFixtureAppointment([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $withFutureBooking->id,
            'service_id' => $this->service->id,
            'client_name' => 'Diana Con Cita',
            'client_phone' => '3122222222',
            'appointment_date' => '2026-10-01',
            'start_time' => '11:00:00',
            'end_time' => '12:00:00',
            'total_amount' => 70000,
            'deposit_amount' => 20000,
            'deposit_paid' => 20000,
            'balance_due' => 0,
            'status' => AppointmentStatus::COMPLETED,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
        ]);

        $this->createFixtureAppointment([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $withFutureBooking->id,
            'service_id' => $this->service->id,
            'client_name' => 'Diana Con Cita',
            'client_phone' => '3122222222',
            'appointment_date' => '2026-11-25',
            'start_time' => '11:00:00',
            'end_time' => '12:00:00',
            'total_amount' => 70000,
            'deposit_amount' => 20000,
            'deposit_paid' => 20000,
            'balance_due' => 50000,
            'status' => AppointmentStatus::CONFIRMED,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
        ]);

        $this->createFixtureAppointment([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $recentCustomer->id,
            'service_id' => $this->service->id,
            'client_name' => 'Paula Reciente',
            'client_phone' => '3133333333',
            'appointment_date' => '2026-11-08',
            'start_time' => '10:00:00',
            'end_time' => '11:00:00',
            'total_amount' => 70000,
            'deposit_amount' => 20000,
            'deposit_paid' => 20000,
            'balance_due' => 0,
            'status' => AppointmentStatus::COMPLETED,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
        ]);

        Http::fake([
            'https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.REACT_001']]], 200),
        ]);

        // 1. Con reactivation_enabled = false, no debe enviar nada
        $this->artisan('customers:send-reactivation')->assertSuccessful();
        Http::assertNothingSent();

        // 2. Habilitamos opt-in en el salón -> solo Clienta A debe ser contactada
        $this->tenant->update(['reactivation_enabled' => true, 'reactivation_days' => 30]);

        $this->artisan('customers:send-reactivation')->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(function ($request) {
            $body = json_encode($request->data(), JSON_UNESCAPED_SLASHES);
            return str_contains((string) $body, '573111111111')
                && str_contains((string) $body, 'labellenailsbog.com');
        });

        $inactiveCustomer->refresh();
        $withFutureBooking->refresh();
        $recentCustomer->refresh();

        $this->assertNotNull($inactiveCustomer->last_reactivation_sent_at);
        $this->assertNull($withFutureBooking->last_reactivation_sent_at);
        $this->assertNull($recentCustomer->last_reactivation_sent_at);

        // 3. Re-ejecutar inmediatamente respeta cooldown y no reenvía
        $this->artisan('customers:send-reactivation')->assertSuccessful();
        Http::assertSentCount(1);
    }

    public function test_post_service_followup_sends_review_url_only_for_recent_completed_appointments_past_delay(): void
    {
        Carbon::setTestNow('2026-11-18 16:00:00');

        // Cita 1: completada hoy a las 12:00 (hace 4 horas >= delay 2h) -> DEBE enviarse
        $eligibleApt = $this->createFixtureAppointment([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Juliana Elegible',
            'client_phone' => '3144444441',
            'appointment_date' => '2026-11-18',
            'start_time' => '11:00:00',
            'end_time' => '12:00:00',
            'total_amount' => 85000,
            'deposit_amount' => 20000,
            'deposit_paid' => 20000,
            'balance_due' => 0,
            'status' => AppointmentStatus::COMPLETED,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
        ]);

        // Cita 2: completada hoy a las 15:30 (hace 30 min < delay 2h) -> NO debe enviarse aún
        $tooRecentApt = $this->createFixtureAppointment([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Sofía Muy Reciente',
            'client_phone' => '3144444442',
            'appointment_date' => '2026-11-18',
            'start_time' => '14:30:00',
            'end_time' => '15:30:00',
            'total_amount' => 85000,
            'deposit_amount' => 20000,
            'deposit_paid' => 20000,
            'balance_due' => 0,
            'status' => AppointmentStatus::COMPLETED,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
        ]);

        // Cita 3: completada hace 15 días (historial antiguo) -> NUNCA debe disparar
        $oldApt = $this->createFixtureAppointment([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Carolina Histórica',
            'client_phone' => '3144444443',
            'appointment_date' => '2026-11-03',
            'start_time' => '11:00:00',
            'end_time' => '12:00:00',
            'total_amount' => 85000,
            'deposit_amount' => 20000,
            'deposit_paid' => 20000,
            'balance_due' => 0,
            'status' => AppointmentStatus::COMPLETED,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
        ]);

        Http::fake([
            'https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.POST_001']]], 200),
        ]);

        // 1. Con post_service_followup_enabled = false no envía nada
        $this->artisan('appointments:send-post-service')->assertSuccessful();
        Http::assertNothingSent();

        // 2. Habilitamos seguimiento post-servicio -> solo Cita 1 recibe el mensaje con enlace Google Maps
        $this->tenant->update([
            'post_service_followup_enabled' => true,
            'post_service_delay_hours' => 2,
        ]);

        $this->artisan('appointments:send-post-service')->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(function ($request) {
            $body = json_encode($request->data(), JSON_UNESCAPED_SLASHES);
            return str_contains((string) $body, '573144444441')
                && str_contains((string) $body, 'https://g.page/r/labelle-nails/review');
        });

        $eligibleApt->refresh();
        $tooRecentApt->refresh();
        $oldApt->refresh();

        $this->assertNotNull($eligibleApt->post_service_sent_at);
        $this->assertNull($tooRecentApt->post_service_sent_at);
        $this->assertNull($oldApt->post_service_sent_at);

        // 3. Re-ejecutar no duplica el envío
        $this->artisan('appointments:send-post-service')->assertSuccessful();
        Http::assertSentCount(1);
    }

    public function test_super_admin_can_update_crm_settings_and_see_delivery_receipts_in_run_notifications(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $updateResponse = $this->putJson("/api/v1/super-admin/tenants/{$this->tenant->id}", [
            'google_review_url' => 'https://g.page/r/salon-estrella/review',
            'reactivation_enabled' => true,
            'reactivation_days' => 45,
            'post_service_followup_enabled' => true,
            'post_service_delay_hours' => 3,
        ]);

        $updateResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.google_review_url', 'https://g.page/r/salon-estrella/review')
            ->assertJsonPath('data.reactivation_enabled', true)
            ->assertJsonPath('data.reactivation_days', 45)
            ->assertJsonPath('data.post_service_followup_enabled', true)
            ->assertJsonPath('data.post_service_delay_hours', 3);

        // Crear un run + log con delivery_status = 'read' y verificar API de notificaciones
        $run = ReminderJobRun::create([
            'trigger_source' => 'cron',
            'target_mode' => 'tomorrow',
            'target_date' => '2026-11-19',
            'status' => 'completed',
            'total_found' => 1,
            'sent_count' => 1,
            'failed_count' => 0,
            'skipped_count' => 0,
            'started_at' => now(),
            'finished_at' => now(),
        ]);

        ReminderJobRunLog::create([
            'reminder_job_run_id' => $run->id,
            'tenant_id' => $this->tenant->id,
            'appointment_number' => 'CC-P3-999',
            'client_name' => 'Natalia Lectura',
            'client_phone' => '3190001122',
            'tenant_name' => $this->tenant->name,
            'service_name' => $this->service->name,
            'appointment_date' => '2026-11-19',
            'start_time' => '10:00:00',
            'whatsapp_status' => 'sent',
            'whatsapp_wamid' => 'wamid.READ_TEST_999',
            'delivery_status' => 'read',
            'delivered_at' => now()->subMinutes(5),
            'read_at' => now()->subMinutes(2),
            'mail_sent' => false,
            'notified_at' => now()->subMinutes(6),
        ]);

        $notifResponse = $this->getJson("/api/v1/super-admin/reminder-runs/{$run->id}/notifications");

        $notifResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.0.whatsapp_wamid', 'wamid.READ_TEST_999')
            ->assertJsonPath('data.0.delivery_status', 'read');

        $this->assertNotNull($notifResponse->json('data.0.delivered_at'));
        $this->assertNotNull($notifResponse->json('data.0.read_at'));
    }
}
