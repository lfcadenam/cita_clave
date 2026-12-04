<?php

namespace App\Console\Commands;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Tenant;
use App\Services\WhatsAppNotificationService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class SendPostServiceFollowUpCommand extends Command
{
    protected $signature = 'appointments:send-post-service
        {--tenant= : ID o slug de un salón específico (fuerza evaluación aunque post_service_followup_enabled esté desactivado)}
        {--delay-hours= : Horas tras la finalización de la cita antes de enviar el mensaje (por defecto usa la configuración del salón)}';

    protected $description = 'Envía mensaje automático de agradecimiento y solicitud de reseña en Google Maps tras completarse una cita';

    public function __construct(
        protected WhatsAppNotificationService $whatsAppService
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $tz = config('app.timezone', 'America/Bogota');
        $now = Carbon::now($tz);
        $minDateStr = $now->copy()->subDay()->toDateString();
        $todayStr = $now->toDateString();
        $tenantFilter = trim((string) $this->option('tenant'));
        $delayOption = $this->option('delay-hours');

        $tenantsQuery = Tenant::query()->where('is_active', true);

        if ($tenantFilter !== '') {
            $tenantsQuery->where(function ($q) use ($tenantFilter) {
                if (is_numeric($tenantFilter)) {
                    $q->where('id', (int) $tenantFilter);
                } else {
                    $q->where('slug', $tenantFilter);
                }
            });
        } else {
            $tenantsQuery->where('post_service_followup_enabled', true);
        }

        $tenants = $tenantsQuery->get();

        if ($tenants->isEmpty()) {
            $this->info('No hay salones activos con seguimiento post-servicio habilitado.');
            return self::SUCCESS;
        }

        $totalSent = 0;

        foreach ($tenants as $tenant) {
            $delayHours = is_numeric($delayOption)
                ? max(0, (int) $delayOption)
                : max(1, (int) ($tenant->post_service_delay_hours ?: 2));

            $eligibleCutoff = $now->copy()->subHours($delayHours);

            $candidates = Appointment::withoutGlobalScopes()
                ->with(['tenant', 'service', 'customer'])
                ->where('tenant_id', $tenant->id)
                ->where('status', AppointmentStatus::COMPLETED)
                ->whereNull('post_service_sent_at')
                ->whereNotNull('client_phone')
                ->where('client_phone', '!=', '')
                // Solo citas recientes (hoy o ayer) para nunca disparar sobre historial antiguo
                ->whereDate('appointment_date', '>=', $minDateStr)
                ->whereDate('appointment_date', '<=', $todayStr)
                ->get()
                ->filter(function (Appointment $apt) use ($eligibleCutoff, $tz) {
                    $dateStr = $apt->appointment_date instanceof Carbon
                        ? $apt->appointment_date->toDateString()
                        : (string) $apt->appointment_date;
                    $endTime = substr((string) ($apt->end_time ?: $apt->start_time ?: '00:00:00'), 0, 8);
                    $finishedAt = Carbon::parse("{$dateStr} {$endTime}", $tz);
                    return $finishedAt->lte($eligibleCutoff);
                });

            $salonSent = 0;

            foreach ($candidates as $appointment) {
                if ($this->whatsAppService->sendPostServiceFollowUp($appointment)) {
                    $appointment->post_service_sent_at = Carbon::now($tz);
                    $appointment->saveQuietly();
                    $salonSent++;
                    $totalSent++;
                }
            }

            $this->info("-> [{$tenant->name}] Mensajes post-servicio enviados: {$salonSent}/{$candidates->count()}.");
        }

        $this->info("Seguimiento post-servicio finalizado. Total mensajes enviados: {$totalSent}.");

        return self::SUCCESS;
    }
}
