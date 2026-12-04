<?php

namespace App\Services;

use App\Models\Tenant;
use App\Models\Waitlist;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

class WaitlistAutomationService
{
    public function __construct(
        protected WhatsAppNotificationService $whatsAppService
    ) {}

    /**
     * Detecta clientas en lista de espera compatibles con un cupo recién liberado
     * y las notifica automáticamente por orden de llegada (FIFO).
     */
    public function notifyMatchingWaitlistForFreedSlot(
        int $tenantId,
        Carbon|string $freedDate,
        ?int $serviceId = null,
        ?string $freedStartTime = null,
        int $maxNotify = 3
    ): int {
        $tz = config('app.timezone', 'America/Bogota');
        $date = $freedDate instanceof Carbon
            ? $freedDate->copy()->setTimezone($tz)->startOfDay()
            : Carbon::parse($freedDate, $tz)->startOfDay();

        // Nunca notificar por fechas ya pasadas
        if ($date->lt(Carbon::today($tz))) {
            return 0;
        }

        $tenant = Tenant::where('is_active', true)->find($tenantId);
        if (!$tenant) {
            return 0;
        }

        $query = Waitlist::withoutGlobalScopes()
            ->with('service')
            ->where('tenant_id', $tenant->id)
            ->where('status', 'PENDING')
            ->whereDate('requested_date', $date->toDateString())
            ->whereNotNull('client_phone')
            ->where('client_phone', '!=', '');

        if ($serviceId) {
            $query->where(function ($q) use ($serviceId) {
                $q->where('service_id', $serviceId)
                    ->orWhereNull('service_id');
            });
        }

        $candidates = $query
            ->orderBy('created_at', 'asc')
            ->limit(max(1, $maxNotify))
            ->get();

        $notifiedCount = 0;

        foreach ($candidates as $entry) {
            if ($this->notifyEntryWithTenant($entry, $tenant, $freedStartTime)) {
                $notifiedCount++;
            }
        }

        return $notifiedCount;
    }

    /**
     * Notifica manualmente o de forma puntual a una entrada específica de la lista de espera.
     */
    public function notifySingleEntry(Waitlist $waitlist, ?string $freedStartTime = null): bool
    {
        $tenant = Tenant::where('is_active', true)->find($waitlist->tenant_id);
        if (!$tenant) {
            return false;
        }

        return $this->notifyEntryWithTenant($waitlist, $tenant, $freedStartTime);
    }

    protected function notifyEntryWithTenant(Waitlist $entry, Tenant $tenant, ?string $freedStartTime = null): bool
    {
        try {
            $sent = $this->whatsAppService->sendWaitlistSlotAvailable($entry, $tenant, $freedStartTime);

            if ($sent) {
                $entry->status = 'NOTIFIED';
                $entry->notified_at = Carbon::now(config('app.timezone', 'America/Bogota'));
                $entry->save();
                return true;
            }
        } catch (\Throwable $e) {
            Log::warning("[WaitlistAutomation] Error notificando entrada #{$entry->id}: " . $e->getMessage());
        }

        return false;
    }
}
