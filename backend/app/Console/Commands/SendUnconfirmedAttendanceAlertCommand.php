<?php

namespace App\Console\Commands;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Tenant;
use App\Services\ColombianHolidayService;
use App\Services\WhatsAppNotificationService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class SendUnconfirmedAttendanceAlertCommand extends Command
{
    protected $signature = 'appointments:alert-unconfirmed
        {--date= : Fecha específica a evaluar (Y-m-d), por defecto mañana o siguiente día hábil en sábado}
        {--tenant= : ID o slug de un salón específico}';

    protected $description = 'Alerta a la administradora de cada salón sobre citas confirmadas que recibieron recordatorio pero aún no han confirmado asistencia';

    public function __construct(
        protected WhatsAppNotificationService $whatsAppService,
        protected ColombianHolidayService $holidayService
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $tz = config('app.timezone', 'America/Bogota');
        $now = Carbon::now($tz);
        $dateOption = trim((string) $this->option('date'));

        if ($dateOption !== '') {
            $targetDate = Carbon::parse($dateOption, $tz)->startOfDay();
        } elseif ($now->isSaturday()) {
            $targetDate = $this->holidayService->getNextBusinessDay($now)->startOfDay();
        } else {
            $targetDate = Carbon::tomorrow($tz)->startOfDay();
        }

        $targetDateStr = $targetDate->toDateString();
        $targetDateHuman = $targetDate->locale('es')->isoFormat('dddd D [de] MMMM');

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
        $alertedTenants = 0;

        foreach ($tenants as $tenant) {
            $unconfirmed = Appointment::withoutGlobalScopes()
                ->with(['service', 'customer'])
                ->where('tenant_id', $tenant->id)
                ->where('status', AppointmentStatus::CONFIRMED)
                ->whereDate('appointment_date', $targetDateStr)
                ->whereNotNull('reminder_24h_sent_at')
                ->whereNull('attendance_confirmed_at')
                ->orderBy('start_time')
                ->get();

            if ($unconfirmed->isEmpty()) {
                $this->line("-> [{$tenant->name}] Todas las citas del {$targetDateStr} están confirmadas o sin pendientes.");
                continue;
            }

            if ($this->whatsAppService->sendAdminUnconfirmedAttendanceAlert($tenant, $targetDateHuman, $unconfirmed)) {
                $alertedTenants++;
                $this->info("-> [{$tenant->name}] Alerta enviada por {$unconfirmed->count()} citas sin confirmar asistencia para {$targetDateStr}.");
            } else {
                $this->warn("-> [{$tenant->name}] No se pudo enviar la alerta de citas sin confirmar.");
            }
        }

        $this->info("Seguimiento de asistencia completado. Salones alertados: {$alertedTenants}.");

        return self::SUCCESS;
    }
}
