<?php

namespace App\Console\Commands;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Services\WhatsAppNotificationService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class ExpirePendingHoldsCommand extends Command
{
    protected $signature = 'appointments:expire-holds
        {--minutes=15 : Minutos máximos de retención temporal antes de liberar el cupo}
        {--notify : Enviar mensaje de rescate por WhatsApp a la clienta}';

    protected $description = 'Libera automáticamente cupos temporales (PENDING_DEPOSIT) vencidos sin abono para evitar bloqueos fantasma en la agenda';

    public function __construct(
        protected WhatsAppNotificationService $whatsAppService
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $tz = config('app.timezone', 'America/Bogota');
        $minutes = max(5, (int) $this->option('minutes'));
        $shouldNotify = (bool) $this->option('notify');
        $cutoff = Carbon::now($tz)->subMinutes($minutes);

        $expiredHolds = Appointment::withoutGlobalScopes()
            ->with(['tenant', 'service'])
            ->where('status', AppointmentStatus::PENDING_DEPOSIT)
            ->where(function ($q) {
                $q->whereNull('deposit_paid')->orWhere('deposit_paid', '<=', 0);
            })
            ->where(function ($q) {
                $q->whereNull('deposit_proof_image')->orWhere('deposit_proof_image', '');
            })
            ->where('created_at', '<=', $cutoff)
            ->get();

        if ($expiredHolds->isEmpty()) {
            $this->info("No hay cupos temporales vencidos (> {$minutes} min).");
            return self::SUCCESS;
        }

        $releasedCount = 0;
        $notifiedCount = 0;

        foreach ($expiredHolds as $appointment) {
            $appointment->skipObserverCancelWhatsApp = true;
            $appointment->skipObserverWaitlistNotify = true;
            $appointment->status = AppointmentStatus::CANCELLED;
            $appointment->cancelled_at = Carbon::now($tz);
            $appointment->cancellation_reason = "Cupo temporal expirado automáticamente ({$minutes} min sin completar abono)";
            $appointment->save();

            $releasedCount++;

            if ($shouldNotify && !empty($appointment->client_phone)) {
                if ($this->whatsAppService->sendAbandonedHoldRecovery($appointment)) {
                    $notifiedCount++;
                }
            }
        }

        $this->info("Cupos temporales liberados: {$releasedCount}" . ($shouldNotify ? " | Avisos de rescate enviados: {$notifiedCount}" : '') . '.');

        return self::SUCCESS;
    }
}
