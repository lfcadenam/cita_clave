<?php

namespace App\Console\Commands;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Tenant;
use App\Services\WhatsAppNotificationService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class SendDailySalonSummaryCommand extends Command
{
    protected $signature = 'appointments:send-daily-summary
        {--date= : Fecha específica a resumir (Y-m-d), por defecto hoy}
        {--tenant= : ID o slug de un salón específico}';

    protected $description = 'Envía por WhatsApp el resumen operativo diario de citas y recaudo proyectado a la administradora de cada salón activo';

    public function __construct(
        protected WhatsAppNotificationService $whatsAppService
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $tz = config('app.timezone', 'America/Bogota');
        $dateOption = trim((string) $this->option('date'));
        $targetDate = $dateOption !== '' ? Carbon::parse($dateOption, $tz)->startOfDay() : Carbon::today($tz);
        $targetDateStr = $targetDate->toDateString();
        $dateHuman = $targetDate->locale('es')->isoFormat('dddd D [de] MMMM [de] YYYY');

        $tenantsQuery = Tenant::query()->where('is_active', true);
        $tenantFilter = trim((string) $this->option('tenant'));
        if ($tenantFilter !== '') {
            $tenantsQuery->where(function ($q) use ($tenantFilter) {
                if (is_numeric($tenantFilter)) {
                    $q->where('id', (int) $tenantFilter);
                } else {
                    $q->where('slug', $tenantFilter);
                }
            });
        }

        $tenants = $tenantsQuery->get();
        $sentCount = 0;

        foreach ($tenants as $tenant) {
            $todayConfirmed = Appointment::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->whereDate('appointment_date', $targetDateStr)
                ->whereIn('status', [AppointmentStatus::CONFIRMED, AppointmentStatus::IN_PROGRESS])
                ->orderBy('start_time')
                ->get();

            $pendingVerificationCount = Appointment::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->where('status', AppointmentStatus::PENDING_VERIFICATION)
                ->whereDate('appointment_date', '>=', $targetDateStr)
                ->count();

            if ($todayConfirmed->isEmpty() && $pendingVerificationCount === 0) {
                $this->line("-> [{$tenant->name}] Sin citas ni comprobantes pendientes para {$targetDateStr}. Omitido.");
                continue;
            }

            $attendanceConfirmedCount = $todayConfirmed->whereNotNull('attendance_confirmed_at')->count();
            $attendancePendingCount = max(0, $todayConfirmed->count() - $attendanceConfirmedCount);

            $metrics = [
                'date' => $targetDateStr,
                'date_human' => $dateHuman,
                'confirmed_count' => $todayConfirmed->count(),
                'attendance_confirmed_count' => $attendanceConfirmedCount,
                'attendance_pending_count' => $attendancePendingCount,
                'pending_verification_count' => $pendingVerificationCount,
                'total_deposits_today' => (float) $todayConfirmed->sum('deposit_paid'),
                'projected_balance_due' => (float) $todayConfirmed->sum('balance_due'),
                'first_time' => $todayConfirmed->first() ? substr((string) $todayConfirmed->first()->start_time, 0, 5) : null,
                'last_time' => $todayConfirmed->last() ? substr((string) $todayConfirmed->last()->end_time, 0, 5) : null,
            ];

            if ($this->whatsAppService->sendAdminDailySummary($tenant, $metrics)) {
                $sentCount++;
                $this->info("-> [{$tenant->name}] Resumen diario enviado ({$metrics['confirmed_count']} citas, {$pendingVerificationCount} Nequi por validar).");
            } else {
                $this->warn("-> [{$tenant->name}] No se pudo entregar el resumen diario.");
            }
        }

        $this->info("Resumen diario completado. Salones notificados: {$sentCount}/{$tenants->count()}.");

        return self::SUCCESS;
    }
}
