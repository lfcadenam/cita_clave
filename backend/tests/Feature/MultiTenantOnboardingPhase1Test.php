<?php

namespace Tests\Feature;

use App\Enums\AppointmentStatus;
use App\Enums\PaymentMethod;
use App\Enums\ServiceCategory;
use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\BlockedSlot;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkingSchedule;
use App\Services\WhatsAppNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MultiTenantOnboardingPhase1Test extends TestCase
{
    use RefreshDatabase;

    protected Tenant $primaryTenant;
    protected User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\SuperAdminSeeder::class);
        $this->seed(\Database\Seeders\DemoDataSeeder::class);

        $this->primaryTenant = Tenant::oldest('id')->firstOrFail();
        $this->superAdmin = User::where('role', UserRole::SUPER_ADMIN)->firstOrFail();

        config([
            'app.url' => 'https://labellenailsbog.com',
            'app.api_key' => 'test-api-key',
        ]);
    }

    public function test_tenant_dynamic_url_helpers_support_custom_domain_and_slug_fallback(): void
    {
        $tenantWithDomain = new Tenant([
            'name' => 'Glam Studio Bogotá',
            'slug' => 'glam-studio',
            'domain' => 'glamstudiobog.com',
        ]);

        $this->assertEquals('https://glamstudiobog.com', $tenantWithDomain->getBaseUrl());
        $this->assertEquals('https://glamstudiobog.com/', $tenantWithDomain->buildBookingUrl());
        $this->assertEquals(
            'https://glamstudiobog.com/reserva/confirmacion/GS-001',
            $tenantWithDomain->buildUrl('/reserva/confirmacion/GS-001')
        );

        $tenantWithoutDomain = new Tenant([
            'name' => 'Aura Barber',
            'slug' => 'aura-barber',
            'domain' => null,
        ]);

        $this->assertEquals('https://labellenailsbog.com', $tenantWithoutDomain->getBaseUrl());
        $this->assertEquals('https://labellenailsbog.com/s/aura-barber', $tenantWithoutDomain->buildBookingUrl());
        $this->assertEquals(
            'https://labellenailsbog.com/reserva/confirmacion/AB-001',
            $tenantWithoutDomain->buildUrl('/reserva/confirmacion/AB-001')
        );
    }

    public function test_create_tenant_provisions_default_schedules_lunch_and_optional_admin(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $response = $this->postJson('/api/v1/super-admin/tenants', [
            'name' => 'Glam Studio Norte',
            'short_name' => 'Glam Studio',
            'slug' => 'glam-studio-norte',
            'domain' => 'glamstudionorte.com',
            'whatsapp_number' => '3109998877',
            'city' => 'Medellín',
            'provision_default_schedule' => true,
            'admin_name' => 'Laura Gómez',
            'admin_email' => 'laura@glamstudionorte.com',
            'admin_password' => 'ClaveSegura2026!',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.slug', 'glam-studio-norte')
            ->assertJsonPath('data.booking_url', 'https://glamstudionorte.com/')
            ->assertJsonPath('provisioned.schedules_created', true)
            ->assertJsonPath('provisioned.admin_user.email', 'laura@glamstudionorte.com');

        $newTenantId = $response->json('data.id');

        // 7 días semanales creados automáticamente (6 laborales L-S, Domingo cerrado)
        $schedules = WorkingSchedule::withoutGlobalScopes()->where('tenant_id', $newTenantId)->get();
        $this->assertCount(7, $schedules);
        $this->assertEquals(6, $schedules->where('is_working_day', true)->count());
        $this->assertFalse((bool) $schedules->firstWhere('day_of_week', 0)->is_working_day);

        // Bloqueo recurrente de almuerzo creado automáticamente
        $this->assertDatabaseHas('blocked_slots', [
            'tenant_id' => $newTenantId,
            'title' => 'Hora de Almuerzo & Descanso',
            'is_recurring' => true,
        ]);

        // Usuario ADMIN creado y vinculado al nuevo salón
        $adminUser = User::where('email', 'laura@glamstudionorte.com')->first();
        $this->assertNotNull($adminUser);
        $this->assertEquals(UserRole::ADMIN, $adminUser->role);
        $this->assertEquals($newTenantId, $adminUser->tenant_id);
    }

    public function test_identify_tenant_middleware_resolves_slug_header_and_protects_primary_fallback(): void
    {
        $secondTenant = Tenant::create([
            'name' => 'Barbería Elite',
            'short_name' => 'Barbería Elite',
            'slug' => 'barberia-elite',
            'domain' => null,
            'city' => 'Cali',
            'is_active' => true,
        ]);

        // 1. Petición con cabecera X-Tenant-Slug resuelve al Salón #2
        $resSalon2 = $this->withHeaders([
            'X-API-Key' => 'test-api-key',
            'X-Tenant-Slug' => 'barberia-elite',
        ])->getJson('/api/v1/tenant/profile');

        $resSalon2->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.slug', 'barberia-elite')
            ->assertJsonPath('data.name', 'Barbería Elite');

        // 2. Petición sin dominio ni slug mantiene el salón principal (oldest id), nunca secuestrado por el nuevo
        $this->flushHeaders();
        app()->forgetInstance('active_tenant');
        app()->forgetInstance('active_tenant_id');

        $resDefault = $this->withHeaders([
            'X-API-Key' => 'test-api-key',
        ])->getJson('/api/v1/tenant/profile');

        $resDefault->assertOk()
            ->assertJsonPath('data.slug', $this->primaryTenant->slug);
    }

    public function test_whatsapp_reminder_uses_tenant_custom_domain_instead_of_global_app_url(): void
    {
        Http::fake([
            'https://graph.facebook.com/*' => Http::response([
                'messaging_product' => 'whatsapp',
                'messages' => [['id' => 'wamid.test.tenant2']],
            ], 200),
        ]);

        $secondTenant = Tenant::create([
            'name' => 'Glam Studio Bogotá',
            'short_name' => 'Glam Studio',
            'slug' => 'glam-studio',
            'domain' => 'glamstudiobog.com',
            'whatsapp_number' => '3101112233',
            'whatsapp_driver' => 'meta',
            'meta_phone_number_id' => '999888777',
            'meta_access_token' => 'fake-token',
            'city' => 'Bogotá',
            'is_active' => true,
        ]);

        $service = Service::withoutGlobalScopes()->create([
            'tenant_id' => $secondTenant->id,
            'name' => 'Lifting de Pestañas',
            'slug' => 'lifting-pestanas-glam',
            'category' => ServiceCategory::PESTANAS_CEJAS,
            'duration_minutes' => 60,
            'base_price' => 95000,
            'deposit_amount' => 30000,
            'is_active' => true,
        ]);

        $appointment = Appointment::withoutGlobalScopes()->create([
            'tenant_id' => $secondTenant->id,
            'service_id' => $service->id,
            'client_name' => 'Sofía Herrera',
            'client_phone' => '3159990001',
            'appointment_date' => now()->addDay()->toDateString(),
            'start_time' => '10:00:00',
            'end_time' => '11:00:00',
            'total_amount' => 95000,
            'deposit_amount' => 30000,
            'deposit_paid' => 30000,
            'balance_due' => 65000,
            'status' => AppointmentStatus::CONFIRMED,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
        ]);

        config([
            'whatsapp.enabled' => true,
            'whatsapp.driver' => 'meta',
            'whatsapp.meta.use_templates' => true,
        ]);

        $waService = new WhatsAppNotificationService();
        $sent = $waService->sendReminder24h($appointment);

        $this->assertTrue($sent);

        Http::assertSent(function ($request) use ($appointment) {
            $body = json_encode($request->data(), JSON_UNESCAPED_SLASHES);
            return str_contains($body, "https://glamstudiobog.com/reserva/confirmar/{$appointment->appointment_number}")
                && !str_contains($body, 'https://labellenailsbog.com');
        });
    }
}
