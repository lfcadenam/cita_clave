<?php

namespace App\Console\Commands;

use App\Enums\AppointmentStatus;
use App\Models\Customer;
use App\Models\Tenant;
use App\Services\WhatsAppNotificationService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class SendInactiveCustomersReactivationCommand extends Command
{
    protected $signature = 'customers:send-reactivation
        {--tenant= : ID o slug de un salón específico (fuerza evaluación aunque reactivation_enabled esté desactivado)}
        {--days= : Días mínimos de inactividad (por defecto usa la configuración de cada salón, ej. 30)}
        {--limit=25 : Máximo de clientas a contactar por salón en una corrida}';

    protected $description = 'Envía automáticamente invitaciones de mantenimiento/retoque por WhatsApp a clientas inactivas sin citas futuras';

    public function __construct(
        protected WhatsAppNotificationService $whatsAppService
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $tz = config('app.timezone', 'America/Bogota');
        $now = Carbon::now($tz);
        $todayStr = $now->toDateString();
        $limit = max(1, min(100, (int) $this->option('limit')));
        $tenantFilter = trim((string) $this->option('tenant'));
        $daysOption = $this->option('days');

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
            $tenantsQuery->where('reactivation_enabled', true);
        }

        $tenants = $tenantsQuery->get();

        if ($tenants->isEmpty()) {
            $this->info('No hay salones activos con reactivación CRM habilitada.');
            return self::SUCCESS;
        }

        $totalSent = 0;

        foreach ($tenants as $tenant) {
            $days = is_numeric($daysOption) && (int) $daysOption > 0
                ? (int) $daysOption
                : max(7, (int) ($tenant->reactivation_days ?: 30));

            $cutoffDateStr = $now->copy()->subDays($days)->toDateString();
            $cooldownCutoff = $now->copy()->subDays($days);

            $candidates = Customer::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->where('is_active', true)
                ->whereNotNull('phone')
                ->where('phone', '!=', '')
                // Cooldown para no volver a contactar antes de cumplir el periodo configurado
                ->where(function ($q) use ($cooldownCutoff) {
                    $q->whereNull('last_reactivation_sent_at')
                        ->orWhere('last_reactivation_sent_at', '<=', $cooldownCutoff);
                })
                // Debe haber tenido al menos una visita completada o confirmada previa al umbral
                ->whereHas('appointments', function ($q) use ($cutoffDateStr) {
                    $q->withoutGlobalScopes()
                        ->whereIn('status', [AppointmentStatus::COMPLETED->value, AppointmentStatus::CONFIRMED->value])
                        ->whereDate('appointment_date', '<=', $cutoffDateStr);
                })
                // Sin visitas recientes dentro de los últimos $days días ni citas futuras activas
                ->whereDoesntHave('appointments', function ($q) use ($cutoffDateStr, $todayStr) {
                    $q->withoutGlobalScopes()
                        ->where(function ($sub) use ($cutoffDateStr, $todayStr) {
                            $sub->where(function ($recent) use ($cutoffDateStr) {
                                $recent->whereIn('status', [AppointmentStatus::COMPLETED->value, AppointmentStatus::CONFIRMED->value])
                                    ->whereDate('appointment_date', '>', $cutoffDateStr);
                            })->orWhere(function ($future) use ($todayStr) {
                                $future->whereIn('status', [
                                    AppointmentStatus::CONFIRMED->value,
                                    AppointmentStatus::PENDING_VERIFICATION->value,
                                    AppointmentStatus::PENDING_DEPOSIT->value,
                                ])->whereDate('appointment_date', '>=', $todayStr);
                            });
                        });
                })
                ->orderBy('id')
                ->limit($limit)
                ->get();

            $salonSent = 0;

            foreach ($candidates as $customer) {
                if ($this->whatsAppService->sendCustomerReactivation($customer, $tenant, $days)) {
                    $customer->last_reactivation_sent_at = Carbon::now($tz);
                    $customer->save();
                    $salonSent++;
                    $totalSent++;
                }
            }

            $this->info("-> [{$tenant->name}] Reactivaciones enviadas (>{$days} días): {$salonSent}/{$candidates->count()}.");
        }

        $this->info("Proceso de reactivación CRM finalizado. Total mensajes enviados: {$totalSent}.");

        return self::SUCCESS;
    }
}
