<?php

namespace App\Console\Commands;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use Carbon\Carbon;
use Illuminate\Console\Command;

class AutoCompletePastAppointmentsCommand extends Command
{
    protected $signature = 'appointments:auto-complete-past
        {--date= : Fecha de corte opcional (Y-m-d), por defecto hoy}
        {--grace-minutes=30 : Minutos de margen tras la hora de fin antes de completar}';

    protected $description = 'Marca automáticamente como COMPLETED las citas confirmadas cuya fecha y hora de finalización ya pasaron';

    public function handle(): int
    {
        $tz = config('app.timezone', 'America/Bogota');
        $graceMinutes = max(0, (int) $this->option('grace-minutes'));
        $now = Carbon::now($tz);
        $dateOption = trim((string) $this->option('date'));

        if ($dateOption !== '') {
            $cutoffDateStr = Carbon::parse($dateOption, $tz)->toDateString();
            $candidates = Appointment::withoutGlobalScopes()
                ->whereIn('status', [AppointmentStatus::CONFIRMED, AppointmentStatus::IN_PROGRESS])
                ->whereDate('appointment_date', '<=', $cutoffDateStr)
                ->get();
        } else {
            $todayStr = $now->toDateString();
            $cutoffTime = $now->copy()->subMinutes($graceMinutes)->format('H:i:s');

            $candidates = Appointment::withoutGlobalScopes()
                ->whereIn('status', [AppointmentStatus::CONFIRMED, AppointmentStatus::IN_PROGRESS])
                ->where(function ($q) use ($todayStr, $cutoffTime) {
                    $q->whereDate('appointment_date', '<', $todayStr)
                        ->orWhere(function ($sub) use ($todayStr, $cutoffTime) {
                            $sub->whereDate('appointment_date', $todayStr)
                                ->where('end_time', '<=', $cutoffTime);
                        });
                })
                ->get();
        }

        if ($candidates->isEmpty()) {
            $this->info('No hay citas pasadas pendientes de cierre automático.');
            return self::SUCCESS;
        }

        $completedCount = 0;

        foreach ($candidates as $appointment) {
            $appointment->status = AppointmentStatus::COMPLETED;
            $appointment->save();
            $completedCount++;
        }

        $this->info("Cierre automático completado. Citas marcadas como COMPLETED: {$completedCount}.");

        return self::SUCCESS;
    }
}
