<?php

namespace App\Console\Commands;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Services\AppointmentMailNotificationService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class SendAppointmentRemindersCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'appointments:send-reminders {--date= : Fecha específica a recordar (Y-m-d)} {--target=auto : Modo de cálculo (auto, tomorrow, next-day, next-business-day)} {--force : Enviar incluso si ya se envió}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Envía recordatorios (WhatsApp y Email) a clientas con citas confirmadas (Lunes a Viernes para día siguiente, Sábados para siguiente día hábil)';

    public function __construct(
        protected AppointmentMailNotificationService $mailService,
        protected \App\Services\WhatsAppNotificationService $whatsAppService,
        protected \App\Services\ColombianHolidayService $holidayService
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $tz = config('app.timezone', 'America/Bogota');
        $now = Carbon::now($tz);
        $targetMode = strtolower((string) ($this->option('target') ?: 'auto'));
        $explicitDate = $this->option('date');

        if (!empty($explicitDate)) {
            $targetDate = Carbon::parse($explicitDate, $tz);
            $reasonDesc = "Fecha explícita proporcionada por parámetro: {$explicitDate}";
        } elseif ($targetMode === 'next-business-day' || ($targetMode === 'auto' && $now->isSaturday())) {
            $targetDate = $this->holidayService->getNextBusinessDay($now);
            $holidayNote = '';
            $nextMonday = $now->copy()->next(Carbon::MONDAY);
            if ($this->holidayService->isHoliday($nextMonday)) {
                $hName = $this->holidayService->getHolidayName($nextMonday);
                $holidayNote = " (El lunes {$nextMonday->toDateString()} es festivo: '{$hName}', por lo que se salta al siguiente día hábil)";
            }
            $reasonDesc = "Siguiente día hábil tras fin de semana{$holidayNote}";
        } else {
            // tomorrow / next-day / auto (Lunes a Viernes)
            $targetDate = Carbon::tomorrow($tz);
            $reasonDesc = "Día siguiente inmediato (mañana)";
        }

        $targetDateStr = $targetDate->toDateString();
        $targetDayName = $targetDate->locale('es')->isoFormat('dddd D [de] MMMM [de] YYYY');
        $force = (bool) $this->option('force');

        $this->info("=== Enrutador de Recordatorios de Citas CitaClave ===");
        $this->info("Fecha de ejecución: {$now->toDateTimeString()} ({$now->locale('es')->isoFormat('dddd')})");
        $this->info("Criterio: {$reasonDesc}");
        $this->info("Buscando citas confirmadas para: {$targetDateStr} ({$targetDayName})...");

        $query = Appointment::withoutGlobalScopes()
            ->with(['tenant', 'service'])
            ->where('status', AppointmentStatus::CONFIRMED)
            ->whereDate('appointment_date', $targetDateStr)
            ->where(function ($q) {
                $q->where(function ($sub) {
                    $sub->whereNotNull('client_email')->where('client_email', '!=', '');
                })->orWhere(function ($sub) {
                    $sub->whereNotNull('client_phone')->where('client_phone', '!=', '');
                });
            });

        if (!$force) {
            $query->whereNull('reminder_24h_sent_at');
        }

        $appointments = $query->get();

        if ($appointments->isEmpty()) {
            $this->info("No se encontraron citas pendientes de recordatorio para {$targetDateStr}.");
            return self::SUCCESS;
        }

        $this->info("Se encontraron {$appointments->count()} citas para procesar.");

        $sentCount = 0;
        foreach ($appointments as $appointment) {
            $this->line("-> Enviando recordatorio para cita #{$appointment->appointment_number} ({$appointment->client_name} - Tel: {$appointment->client_phone})...");
            
            $mailSent = false;
            if (!empty($appointment->client_email)) {
                $mailSent = $this->mailService->sendReminder24hEmail($appointment);
            }

            $waSent = false;
            $waStatus = 'missing_phone';
            $waError = null;

            if (!empty($appointment->client_phone)) {
                try {
                    $waSent = $this->whatsAppService->sendReminder24h($appointment);
                    $waStatus = $waSent ? 'sent' : 'failed';
                    if (!$waSent) {
                        $waError = 'Fallo al entregar mensaje vía WhatsApp';
                    }
                } catch (\Throwable $e) {
                    $waSent = false;
                    $waStatus = 'failed';
                    $waError = mb_substr($e->getMessage(), 0, 250);
                }
            } else {
                $waError = 'Sin teléfono registrado';
            }

            $updatePayload = [
                'reminder_whatsapp_status' => $waStatus,
                'reminder_whatsapp_error' => $waError,
            ];

            if ($mailSent || $waSent) {
                $sentCount++;
                $updatePayload['reminder_24h_sent_at'] = now();
                $appointment->update($updatePayload);
                $mailStatus = $this->mailService->isEnabled() ? ($mailSent ? 'Sí' : 'No') : 'Desactivado';
                $this->info("   [OK] Recordatorio despachado (Email: {$mailStatus} | WhatsApp: " . ($waSent ? 'Sí' : 'No') . ").");
            } else {
                $appointment->update($updatePayload);
                $this->warn("   [ERROR] No se pudo enviar el recordatorio para #{$appointment->appointment_number}.");
            }
        }

        $this->info("Proceso completado. Recordatorios enviados: {$sentCount}/{$appointments->count()}.");

        return self::SUCCESS;
    }
}
