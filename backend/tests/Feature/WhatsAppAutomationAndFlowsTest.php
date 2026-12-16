<?php

namespace Tests\Feature;

use App\Enums\AppointmentStatus;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Waitlist;
use App\Models\WorkingSchedule;
use App\Services\WhatsAppFlowCryptoService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class WhatsAppAutomationAndFlowsTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected Service $service;
    protected array $rsaKeys;
    protected WhatsAppFlowCryptoService $crypto;

    protected function setUp(): void
    {
        parent::setUp();

        $this->crypto = app(WhatsAppFlowCryptoService::class);
        $this->rsaKeys = $this->crypto->generateKeyPair();

        $this->tenant = Tenant::create([
            'name' => 'Estudio Paola Aguilera',
            'short_name' => 'Paola Aguilera',
            'slug' => 'paola-aguilera',
            'phone' => '3106080402',
            'whatsapp_number' => '3106080402',
            'whatsapp_driver' => 'meta',
            'meta_phone_number_id' => '998877665544',
            'meta_waba_id' => '112233445566',
            'meta_access_token' => 'EAAG_TEST_META_TOKEN',
            'meta_verify_token' => 'nuvex_meta_verify_2026',
            'meta_flow_id' => 'flow_test_12345',
            'meta_flow_status' => 'PUBLISHED',
            'meta_flow_enabled' => true,
            'meta_flow_public_key' => $this->rsaKeys['public_key'],
            'meta_flow_private_key' => $this->rsaKeys['private_key'],
            'meta_flow_key_uploaded_at' => now(),
            'nequi_phone' => '3103248385',
            'nequi_account_holder' => 'Paola Aguilera',
            'bold_api_key' => 'bold_live_api_key_123',
            'bold_secret_key' => 'bold_live_secret_key_456',
            'is_active' => true,
        ]);

        app()->instance('active_tenant', $this->tenant);

        // Horario laboral para todos los días de la semana (8:00 AM - 6:00 PM)
        $dayNames = ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado'];
        for ($day = 0; $day <= 6; $day++) {
            WorkingSchedule::create([
                'tenant_id' => $this->tenant->id,
                'day_of_week' => $day,
                'day_name' => $dayNames[$day],
                'is_working_day' => true,
                'open_time' => '08:00:00',
                'close_time' => '18:00:00',
            ]);
        }

        $this->service = Service::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Manicure Semipermanente',
            'slug' => 'manicure-semipermanente',
            'category' => 'MANICURA',
            'duration_minutes' => 60,
            'base_price' => 65000,
            'deposit_amount' => 25000,
            'is_active' => true,
        ]);
    }

    public function test_whatsapp_flow_endpoint_handles_encrypted_ping_healthcheck(): void
    {
        $encrypted = $this->crypto->encryptRequestForTest([
            'version' => '3.0',
            'action' => 'ping',
        ], $this->rsaKeys['public_key']);

        $response = $this->postJson("/api/v1/webhooks/whatsapp/flow/{$this->tenant->slug}", [
            'encrypted_flow_data' => $encrypted['encrypted_flow_data'],
            'encrypted_aes_key' => $encrypted['encrypted_aes_key'],
            'initial_vector' => $encrypted['initial_vector'],
        ]);

        $response->assertStatus(200);

        $decrypted = $this->crypto->decryptResponseForTest(
            $response->getContent(),
            $encrypted['aes_key'],
            $encrypted['iv']
        );

        $this->assertEquals('active', $decrypted['data']['status'] ?? null);
    }

    public function test_whatsapp_flow_creates_pending_confirmation_for_habitual_client(): void
    {
        Http::fake([
            'https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.habitual']]], 200),
        ]);

        // Clienta habitual (is_legacy = true)
        Customer::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Camila Torres',
            'nickname' => 'Cami',
            'phone' => '3001112233',
            'email' => 'cami@example.com',
            'is_legacy' => true,
            'is_active' => true,
        ]);

        $flowToken = $this->crypto->buildFlowToken($this->tenant->id, '573001112233');
        $targetDate = Carbon::today()->addDays(2)->toDateString();

        // 1. INIT
        $initReq = $this->crypto->encryptRequestForTest([
            'version' => '3.0',
            'action' => 'INIT',
            'flow_token' => $flowToken,
        ], $this->rsaKeys['public_key']);

        $initResp = $this->postJson("/api/v1/webhooks/whatsapp/flow/{$this->tenant->slug}", [
            'encrypted_flow_data' => $initReq['encrypted_flow_data'],
            'encrypted_aes_key' => $initReq['encrypted_aes_key'],
            'initial_vector' => $initReq['initial_vector'],
        ]);
        $initResp->assertStatus(200);
        $initData = $this->crypto->decryptResponseForTest($initResp->getContent(), $initReq['aes_key'], $initReq['iv']);
        $this->assertEquals('SELECT_SERVICE', $initData['screen']);
        $this->assertStringContainsString('Cami', $initData['data']['welcome_caption']);

        // 2. Confirm booking via SUMMARY
        $confirmReq = $this->crypto->encryptRequestForTest([
            'version' => '3.0',
            'action' => 'data_exchange',
            'screen' => 'SUMMARY',
            'flow_token' => $flowToken,
            'data' => [
                'trigger' => 'confirm_booking',
                'service_id' => (string) $this->service->id,
                'date' => $targetDate,
                'start_time' => '10:00',
                'client_name' => 'Camila Torres',
                'client_email' => 'cami@example.com',
                'client_notes' => 'Diseño francés',
            ],
        ], $this->rsaKeys['public_key']);

        $confirmResp = $this->postJson("/api/v1/webhooks/whatsapp/flow/{$this->tenant->slug}", [
            'encrypted_flow_data' => $confirmReq['encrypted_flow_data'],
            'encrypted_aes_key' => $confirmReq['encrypted_aes_key'],
            'initial_vector' => $confirmReq['initial_vector'],
        ]);
        $confirmResp->assertStatus(200);
        $confirmData = $this->crypto->decryptResponseForTest($confirmResp->getContent(), $confirmReq['aes_key'], $confirmReq['iv']);
        $this->assertEquals('SUCCESS', $confirmData['screen']);

        $appointment = Appointment::withoutGlobalScopes()->latest('id')->first();
        $this->assertNotNull($appointment);
        $this->assertEquals(AppointmentStatus::PENDING_CONFIRMATION, $appointment->status);
        $this->assertEquals(PaymentMethod::CASH_AT_LOCATION, $appointment->payment_method);
        $this->assertEquals(0.0, (float) $appointment->deposit_amount);

        // Verificar que el recordatorio del día antes SÍ incluye citas PENDING_CONFIRMATION
        $this->artisan('appointments:send-reminders', [
            '--date' => $targetDate,
            '--force' => true,
        ])->assertExitCode(0);

        $appointment->refresh();
        $this->assertNotNull($appointment->reminder_24h_sent_at);
    }

    public function test_whatsapp_flow_creates_pending_deposit_and_sends_nequi_and_bold_for_new_client(): void
    {
        $sentBodies = [];
        Http::fake([
            'https://graph.facebook.com/*' => function ($request) use (&$sentBodies) {
                $body = $request->data();
                if (($body['type'] ?? '') === 'text') {
                    $sentBodies[] = $body['text']['body'] ?? '';
                }
                return Http::response(['messages' => [['id' => 'wamid.newclient']]], 200);
            },
        ]);

        $flowToken = $this->crypto->buildFlowToken($this->tenant->id, '573159998877');
        $targetDate = Carbon::today()->addDays(3)->toDateString();

        $confirmReq = $this->crypto->encryptRequestForTest([
            'version' => '3.0',
            'action' => 'data_exchange',
            'screen' => 'SUMMARY',
            'flow_token' => $flowToken,
            'data' => [
                'trigger' => 'confirm_booking',
                'service_id' => (string) $this->service->id,
                'date' => $targetDate,
                'start_time' => '11:00',
                'client_name' => 'Valeria Nueva',
                'client_email' => 'valeria@example.com',
            ],
        ], $this->rsaKeys['public_key']);

        $resp = $this->postJson("/api/v1/webhooks/whatsapp/flow/{$this->tenant->slug}", [
            'encrypted_flow_data' => $confirmReq['encrypted_flow_data'],
            'encrypted_aes_key' => $confirmReq['encrypted_aes_key'],
            'initial_vector' => $confirmReq['initial_vector'],
        ]);
        $resp->assertStatus(200);

        $appointment = Appointment::withoutGlobalScopes()->latest('id')->first();
        $this->assertNotNull($appointment);
        $this->assertEquals(AppointmentStatus::PENDING_DEPOSIT, $appointment->status);
        $this->assertEquals(25000.0, (float) $appointment->deposit_amount);

        $combinedMessages = implode("\n", $sentBodies);
        $this->assertStringContainsString('3103248385', $combinedMessages); // Nequi del salón
        $this->assertStringContainsString('payments.bold.co', $combinedMessages); // Link Bold
        $this->assertStringContainsString('/reserva/confirmacion/' . $appointment->appointment_number, $combinedMessages);
    }

    public function test_inbound_greeting_dispatches_whatsapp_flow_cta(): void
    {
        $capturedPayloads = [];
        Http::fake([
            'https://graph.facebook.com/*' => function ($request) use (&$capturedPayloads) {
                $capturedPayloads[] = $request->data();
                return Http::response(['messages' => [['id' => 'wamid.flowcta']]], 200);
            },
        ]);

        $response = $this->postJson('/api/v1/webhooks/whatsapp', [
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => $this->tenant->meta_phone_number_id],
                        'messages' => [[
                            'from' => '573009876543',
                            'type' => 'text',
                            'text' => ['body' => 'Hola, quiero agendar una cita'],
                        ]],
                    ],
                ]],
            ]],
        ]);

        $response->assertStatus(200);
        $this->assertNotEmpty($capturedPayloads);
        $this->assertEquals('interactive', $capturedPayloads[0]['type'] ?? null);
        $this->assertEquals('flow', $capturedPayloads[0]['interactive']['type'] ?? null);
        $this->assertEquals('flow_test_12345', $capturedPayloads[0]['interactive']['action']['parameters']['flow_id'] ?? null);
    }

    public function test_inbound_confirm_button_confirms_attendance_and_cancel_notifies_waitlist(): void
    {
        Http::fake([
            'https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.ok']]], 200),
        ]);

        $futureDate = Carbon::today()->addDays(4)->toDateString();

        $appointment = Appointment::create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Sofía Méndez',
            'client_phone' => '3012223344',
            'appointment_date' => $futureDate,
            'start_time' => '14:00:00',
            'end_time' => '15:00:00',
            'total_amount' => 65000,
            'deposit_amount' => 0,
            'deposit_paid' => 0,
            'balance_due' => 65000,
            'payment_method' => PaymentMethod::CASH_AT_LOCATION,
            'status' => AppointmentStatus::PENDING_CONFIRMATION,
        ]);

        $waitlistEntry = Waitlist::create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Ana Lista',
            'client_phone' => '3125556677',
            'requested_date' => $futureDate,
            'status' => 'waiting',
        ]);

        // 1. Confirmar asistencia vía botón interactivo
        $this->postJson('/api/v1/webhooks/whatsapp', [
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => $this->tenant->meta_phone_number_id],
                        'messages' => [[
                            'from' => '573012223344',
                            'type' => 'interactive',
                            'interactive' => [
                                'type' => 'button_reply',
                                'button_reply' => [
                                    'id' => "confirm_appt:{$appointment->appointment_number}",
                                    'title' => 'Sí, confirmo',
                                ],
                            ],
                        ]],
                    ],
                ]],
            ]],
        ])->assertStatus(200);

        $appointment->refresh();
        $this->assertEquals(AppointmentStatus::CONFIRMED, $appointment->status);
        $this->assertNotNull($appointment->attendance_confirmed_at);

        // 2. Cancelar vía botón interactivo (>24h) -> dispara alerta automática a Waitlist
        $this->postJson('/api/v1/webhooks/whatsapp', [
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => $this->tenant->meta_phone_number_id],
                        'messages' => [[
                            'from' => '573012223344',
                            'type' => 'interactive',
                            'interactive' => [
                                'type' => 'button_reply',
                                'button_reply' => [
                                    'id' => "cancel_appt:{$appointment->appointment_number}",
                                    'title' => 'Cancelar cita',
                                ],
                            ],
                        ]],
                    ],
                ]],
            ]],
        ])->assertStatus(200);

        $appointment->refresh();
        $waitlistEntry->refresh();
        $this->assertEquals(AppointmentStatus::CANCELLED, $appointment->status);
        $this->assertEquals('notified', $waitlistEntry->status);
        $this->assertNotNull($waitlistEntry->notified_at);
    }

    public function test_inbound_nequi_receipt_image_attaches_proof_and_admin_can_approve_via_whatsapp(): void
    {
        Storage::fake('public');

        $adminButtonSent = false;
        Http::fake([
            'https://graph.facebook.com/v21.0/media_receipt_777' => Http::response([
                'url' => 'https://lookaside.fbsbx.com/whatsapp/media/receipt.jpg',
                'mime_type' => 'image/jpeg',
            ], 200),
            'https://lookaside.fbsbx.com/whatsapp/media/receipt.jpg' => Http::response('FAKE_JPEG_BYTES', 200, [
                'Content-Type' => 'image/jpeg',
            ]),
            'https://graph.facebook.com/*' => function ($request) use (&$adminButtonSent) {
                $data = $request->data();
                if (($data['type'] ?? '') === 'interactive' && ($data['interactive']['type'] ?? '') === 'button') {
                    $adminButtonSent = true;
                }
                return Http::response(['messages' => [['id' => 'wamid.receipt']]], 200);
            },
        ]);

        $appointment = Appointment::create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'María Comprobante',
            'client_phone' => '3204445566',
            'appointment_date' => Carbon::today()->addDays(2)->toDateString(),
            'start_time' => '15:00:00',
            'end_time' => '16:00:00',
            'total_amount' => 65000,
            'deposit_amount' => 25000,
            'deposit_paid' => 0,
            'balance_due' => 65000,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
            'status' => AppointmentStatus::PENDING_DEPOSIT,
        ]);

        // 1. Clienta envía foto del comprobante por chat
        $this->postJson('/api/v1/webhooks/whatsapp', [
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => $this->tenant->meta_phone_number_id],
                        'messages' => [[
                            'from' => '573204445566',
                            'type' => 'image',
                            'image' => ['id' => 'media_receipt_777', 'mime_type' => 'image/jpeg'],
                        ]],
                    ],
                ]],
            ]],
        ])->assertStatus(200);

        $appointment->refresh();
        $this->assertEquals(AppointmentStatus::PENDING_VERIFICATION, $appointment->status);
        $this->assertNotEmpty($appointment->deposit_proof_image);
        Storage::disk('public')->assertExists($appointment->deposit_proof_image);
        $this->assertTrue($adminButtonSent, 'Debe enviar botones de aprobación a la administradora.');

        // 2. Un número no autorizado NO puede aprobar el abono
        $this->postJson('/api/v1/webhooks/whatsapp', [
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => $this->tenant->meta_phone_number_id],
                        'messages' => [[
                            'from' => '573999999999',
                            'type' => 'interactive',
                            'interactive' => [
                                'type' => 'button_reply',
                                'button_reply' => [
                                    'id' => "admin_approve_nequi:{$appointment->appointment_number}",
                                    'title' => '✅ Aprobar Abono',
                                ],
                            ],
                        ]],
                    ],
                ]],
            ]],
        ])->assertStatus(200);

        $appointment->refresh();
        $this->assertEquals(AppointmentStatus::PENDING_VERIFICATION, $appointment->status);

        // 3. Administradora del salón toca "✅ Aprobar Abono"
        $this->postJson('/api/v1/webhooks/whatsapp', [
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => $this->tenant->meta_phone_number_id],
                        'messages' => [[
                            'from' => '573106080402',
                            'type' => 'interactive',
                            'interactive' => [
                                'type' => 'button_reply',
                                'button_reply' => [
                                    'id' => "admin_approve_nequi:{$appointment->appointment_number}",
                                    'title' => '✅ Aprobar Abono',
                                ],
                            ],
                        ]],
                    ],
                ]],
            ]],
        ])->assertStatus(200);

        $appointment->refresh();
        $this->assertEquals(AppointmentStatus::CONFIRMED, $appointment->status);
        $this->assertEquals(25000.0, (float) $appointment->deposit_paid);
        $this->assertEquals(40000.0, (float) $appointment->balance_due);
    }

    public function test_admin_can_provision_flow_and_evolution_driver_is_rejected(): void
    {
        Http::fake([
            'https://graph.facebook.com/*/whatsapp_business_encryption' => Http::response(['success' => true], 200),
            'https://graph.facebook.com/*/flows' => Http::response(['id' => '9876543210'], 200),
            'https://graph.facebook.com/*/assets' => Http::response(['success' => true, 'validation_errors' => []], 200),
            'https://graph.facebook.com/*/publish' => Http::response(['success' => true], 200),
        ]);

        $admin = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'role' => UserRole::ADMIN,
        ]);

        // Evolution ya no es aceptado
        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/admin/settings/whatsapp', [
                'whatsapp_driver' => 'evolution',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['whatsapp_driver']);

        // Provisionar y publicar WhatsApp Flow en 1 clic
        $this->tenant->update([
            'meta_flow_id' => null,
            'meta_flow_status' => null,
            'meta_flow_key_uploaded_at' => null,
        ]);

        $res = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/settings/whatsapp/flow/provision', [
                'publish' => true,
            ]);

        $res->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.meta_flow_id', '9876543210')
            ->assertJsonPath('data.meta_flow_status', 'PUBLISHED');

        $this->tenant->refresh();
        $this->assertEquals('9876543210', $this->tenant->meta_flow_id);
        $this->assertEquals('PUBLISHED', $this->tenant->meta_flow_status);
        $this->assertNotNull($this->tenant->meta_flow_key_uploaded_at);
    }

    public function test_admin_receipt_alert_falls_back_to_official_template_when_outside_24h_window(): void
    {
        $sentTemplatePayload = null;
        Http::fake([
            'https://graph.facebook.com/*' => function ($request) use (&$sentTemplatePayload) {
                $data = $request->data();
                if (($data['type'] ?? '') === 'interactive') {
                    // Simular error de Meta #131047 (fuera de ventana de 24h)
                    return Http::response([
                        'error' => [
                            'code' => 131047,
                            'message' => 'Re-engagement message: more than 24 hours have passed since the customer last replied.',
                        ],
                    ], 400);
                }

                if (($data['type'] ?? '') === 'template') {
                    $sentTemplatePayload = $data;
                    return Http::response(['messages' => [['id' => 'wamid.tpl_fallback']]], 200);
                }

                return Http::response(['messages' => [['id' => 'wamid.other']]], 200);
            },
        ]);

        $appointment = Appointment::create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Laura Fallback',
            'client_phone' => '3207778899',
            'appointment_date' => Carbon::today()->addDays(2)->toDateString(),
            'start_time' => '16:00:00',
            'end_time' => '17:00:00',
            'total_amount' => 65000,
            'deposit_amount' => 25000,
            'deposit_paid' => 0,
            'balance_due' => 65000,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
            'status' => AppointmentStatus::PENDING_VERIFICATION,
        ]);

        $service = app(\App\Services\WhatsAppNotificationService::class);
        $sent = $service->sendAdminDepositReceiptForApproval($appointment, 'https://labellenailsbog.com/storage/receipts/demo.jpg');

        $this->assertTrue($sent);
        $this->assertNotNull($sentTemplatePayload, 'Debe haber enviado la plantilla oficial como respaldo.');
        $this->assertEquals('alerta_nueva_cita_admin', $sentTemplatePayload['template']['name'] ?? null);
        $this->assertEquals('573106080402', $sentTemplatePayload['to'] ?? null);
    }
}
