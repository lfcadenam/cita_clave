<?php

namespace App\Console\Commands;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\ReminderJobRun;
use App\Models\ReminderJobRunLog;
use App\Services\AppointmentMailNotificationService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class SendAppointmentRemindersCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'appointments:send-reminders
        {--date= : Fecha específica a recordar (Y-m-d)}
        {--target=auto : Modo de cálculo (auto, tomorrow, next-day, next-business-day)}
        {--force : Enviar incluso si ya se envió}
        {--source=cron : Origen de la ejecución (cron, manual, cli)}
        {--triggered-by= : ID del usuario que disparó la ejecución manual}';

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
        $startedMicrotime = microtime(true);
        $tz = config('app.timezone', 'America/Bogota');
        $now = Carbon::now($tz);
        $targetMode = strtolower((string) ($this->option('target') ?: 'auto'));
        $explicitDate = $this->option('date');
        $rawSource = strtolower((string) ($this->option('source') ?: 'cron'));
        $triggerSource = in_array($rawSource, ['cron', 'manual', 'cli'], true) ? $rawSource : 'cron';
        $rawTriggeredBy = $this->option('triggered-by');
        $triggeredByUserId = is_numeric($rawTriggeredBy) && (int) $rawTriggeredBy > 0 ? (int) $rawTriggeredBy : null;

        if (!empty($explicitDate)) {
            $targetDate = Carbon::parse($explicitDate, $tz);
            $effectiveMode = 'date';
            $reasonDesc = "Fecha explícita proporcionada por parámetro: {$explicitDate}";
        } elseif ($targetMode === 'next-business-day' || ($targetMode === 'auto' && $now->isSaturday())) {
            $targetDate = $this->holidayService->getNextBusinessDay($now);
            $effectiveMode = 'next-business-day';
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
            $effectiveMode = 'tomorrow';
            $reasonDesc = "Día siguiente inmediato (mañana)";
        }

        $targetDateStr = $targetDate->toDateString();
        $targetDayName = $targetDate->locale('es')->isoFormat('dddd D [de] MMMM [de] YYYY');
        $force = (bool) $this->option('force');

        $canPersistRuns = Schema::hasTable('reminder_job_runs');
        $canPersistLogs = $canPersistRuns && Schema::hasTable('reminder_job_run_logs');
        $jobRun = null;

        if ($canPersistRuns) {
            $jobRun = ReminderJobRun::create([
                'trigger_source' => $triggerSource,
                'target_mode' => $effectiveMode,
                'target_date' => $targetDateStr,
                'criterion' => mb_substr($reasonDesc, 0, 250),
                'forced' => $force,
                'status' => 'running',
                'total_found' => 0,
                'sent_count' => 0,
                'failed_count' => 0,
                'skipped_count' => 0,
                'triggered_by_user_id' => $triggeredByUserId,
                'started_at' => $now,
            ]);
        }

        $this->info("=== Enrutador de Recordatorios de Citas CitaClave ===");
        $this->info("Fecha de ejecución: {$now->toDateTimeString()} ({$now->locale('es')->isoFormat('dddd')})");
        $this->info("Origen: {$triggerSource} | Criterio: {$reasonDesc}");
        $this->info("Buscando citas confirmadas para: {$targetDateStr} ({$targetDayName})...");

        try {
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
                $emptyMessage = "No se encontraron citas pendientes de recordatorio para {$targetDateStr}.";
                $this->info($emptyMessage);

                if ($jobRun) {
                    $jobRun->update([
                        'status' => 'completed',
                        'total_found' => 0,
                        'sent_count' => 0,
                        'failed_count' => 0,
                        'skipped_count' => 0,
                        'output_summary' => $emptyMessage,
                        'finished_at' => Carbon::now($tz),
                        'duration_ms' => (int) round((microtime(true) - $startedMicrotime) * 1000),
                    ]);
                }

                return self::SUCCESS;
            }

            $this->info("Se encontraron {$appointments->count()} citas para procesar.");

            $sentCount = 0;
            $failedCount = 0;
            $skippedCount = 0;

            foreach ($appointments as $appointment) {
                $this->line("-> Enviando recordatorio para cita #{$appointment->appointment_number} ({$appointment->client_name} - Tel: {$appointment->client_phone})...");

                $mailSent = false;
                if (!empty($appointment->client_email)) {
                    $mailSent = $this->mailService->sendReminder24hEmail($appointment);
                }

                $waSent = false;
                $waStatus = 'missing_phone';
                $waError = null;
                $waWamid = null;

                if (!empty($appointment->client_phone)) {
                    try {
                        $waSent = $this->whatsAppService->sendReminder24h($appointment);
                        $waWamid = $this->whatsAppService->getLastMetaMessageId();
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

                $processedAt = Carbon::now($tz);
                $updatePayload = [
                    'reminder_whatsapp_status' => $waStatus,
                    'reminder_whatsapp_error' => $waError,
                ];
                if ($waWamid && Schema::hasColumn('appointments', 'reminder_whatsapp_wamid')) {
                    $updatePayload['reminder_whatsapp_wamid'] = $waWamid;
                }

                if ($mailSent || $waSent) {
                    $sentCount++;
                    $updatePayload['reminder_24h_sent_at'] = $processedAt;
                    $appointment->update($updatePayload);
                    $mailStatus = $this->mailService->isEnabled() ? ($mailSent ? 'Sí' : 'No') : 'Desactivado';
                    $this->info("   [OK] Recordatorio despachado (Email: {$mailStatus} | WhatsApp: " . ($waSent ? 'Sí' : 'No') . ").");
                } else {
                    if ($waStatus === 'missing_phone' && empty($appointment->client_email)) {
                        $skippedCount++;
                    } else {
                        $failedCount++;
                    }
                    $appointment->update($updatePayload);
                    $this->warn("   [ERROR] No se pudo enviar el recordatorio para #{$appointment->appointment_number}.");
                }

                if ($jobRun && $canPersistLogs) {
                    $aptDate = $appointment->appointment_date instanceof Carbon
                        ? $appointment->appointment_date->toDateString()
                        : ($appointment->appointment_date ? (string) $appointment->appointment_date : null);

                    $logPayload = [
                        'reminder_job_run_id' => $jobRun->id,
                        'appointment_id' => $appointment->id,
                        'tenant_id' => $appointment->tenant_id,
                        'appointment_number' => (string) $appointment->appointment_number,
                        'client_name' => (string) $appointment->client_name,
                        'client_phone' => $appointment->client_phone ?: null,
                        'client_email' => $appointment->client_email ?: null,
                        'service_name' => $appointment->service?->name,
                        'tenant_name' => $appointment->tenant?->name,
                        'appointment_date' => $aptDate,
                        'start_time' => $appointment->start_time ? mb_substr((string) $appointment->start_time, 0, 16) : null,
                        'whatsapp_status' => $waStatus,
                        'whatsapp_error' => $waError ? mb_substr($waError, 0, 250) : null,
                        'mail_sent' => $mailSent,
                        'notified_at' => $processedAt,
                    ];

                    if (Schema::hasColumn('reminder_job_run_logs', 'whatsapp_wamid')) {
                        $logPayload['whatsapp_wamid'] = $waWamid;
                        $logPayload['delivery_status'] = $waSent ? 'sent' : ($waStatus === 'failed' ? 'failed' : null);
                    }

                    ReminderJobRunLog::create($logPayload);
                }
            }

            $summary = "Proceso completado. Recordatorios enviados: {$sentCount}/{$appointments->count()}" . ($failedCount > 0 ? " (Fallidos: {$failedCount})" : '') . '.';
            $this->info($summary);

            if ($jobRun) {
                $jobRun->update([
                    'status' => 'completed',
                    'total_found' => $appointments->count(),
                    'sent_count' => $sentCount,
                    'failed_count' => $failedCount,
                    'skipped_count' => $skippedCount,
                    'output_summary' => $summary,
                    'finished_at' => Carbon::now($tz),
                    'duration_ms' => (int) round((microtime(true) - $startedMicrotime) * 1000),
                ]);
            }

            return self::SUCCESS;
        } catch (\Throwable $e) {
            if ($jobRun) {
                $jobRun->update([
                    'status' => 'failed',
                    'error_message' => mb_substr($e->getMessage(), 0, 1000),
                    'finished_at' => Carbon::now($tz),
                    'duration_ms' => (int) round((microtime(true) - $startedMicrotime) * 1000),
                ]);
            }

            $this->error('Error crítico al ejecutar recordatorios: ' . $e->getMessage());
            return self::FAILURE;
        }
    }
}
