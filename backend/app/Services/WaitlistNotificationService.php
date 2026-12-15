<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\Waitlist;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Automatización de Lista de Espera (Waitlist):
 * Cuando una cita futura se cancela, avisa automáticamente por WhatsApp
 * a las clientas en espera para esa fecha y servicio.
 */
class WaitlistNotificationService
{
    public const MAX_RECIPIENTS_PER_CANCELLATION = 5;

    public function __construct(
        protected WhatsAppNotificationService $whatsAppService
    ) {}

    /**
     * Busca clientas en lista de espera compatibles con el cupo liberado y las notifica por WhatsApp.
     *
     * @return int Cantidad de clientas notificadas exitosamente.
     */
    public function notifyForCancelledAppointment(Appointment $cancelledAppointment): int
    {
        $cancelledAppointment->loadMissing(['tenant', 'service']);

        $appointmentDate = $cancelledAppointment->appointment_date instanceof Carbon
            ? $cancelledAppointment->appointment_date->copy()
            : Carbon::parse($cancelledAppointment->appointment_date);

        $slotDateTime = Carbon::parse($appointmentDate->toDateString() . ' ' . $cancelledAppointment->start_time);

        // No notificar si la cita cancelada ya ocurrió o comienza en menos de 1 hora
        if ($slotDateTime->lte(now()->addHour())) {
            return 0;
        }

        $entries = Waitlist::withoutGlobalScopes()
            ->where('tenant_id', $cancelledAppointment->tenant_id)
            ->where('status', 'waiting')
            ->whereDate('requested_date', $appointmentDate->toDateString())
            ->where(function ($query) use ($cancelledAppointment) {
                $query->whereNull('service_id');
                if (! empty($cancelledAppointment->service_id)) {
                    $query->orWhere('service_id', $cancelledAppointment->service_id);
                }
            })
            ->whereNotNull('client_phone')
            ->where('client_phone', '!=', '')
            ->orderBy('created_at', 'asc')
            ->limit(self::MAX_RECIPIENTS_PER_CANCELLATION)
            ->get();

        if ($entries->isEmpty()) {
            return 0;
        }

        $notified = 0;
        $cancelledCleanPhone = $this->whatsAppService->sanitizePhoneNumber((string) $cancelledAppointment->client_phone);

        foreach ($entries as $entry) {
            $entryCleanPhone = $this->whatsAppService->sanitizePhoneNumber((string) $entry->client_phone);

            // Evitar notificar a la misma clienta que acaba de cancelar
            if (! empty($cancelledCleanPhone) && $entryCleanPhone === $cancelledCleanPhone) {
                continue;
            }

            try {
                $sent = $this->whatsAppService->sendWaitlistSlotAvailableNotification($entry, $cancelledAppointment);
                if ($sent) {
                    $entry->update([
                        'status' => 'notified',
                        'notified_at' => now(),
                    ]);
                    $notified++;
                }
            } catch (\Throwable $e) {
                Log::warning("[Waitlist] Error notificando entrada #{$entry->id}: " . $e->getMessage());
            }
        }

        if ($notified > 0) {
            Log::info("[Waitlist] Se notificaron {$notified} clientas en lista de espera por cancelación de cita #{$cancelledAppointment->appointment_number}.");
        }

        return $notified;
    }
}
