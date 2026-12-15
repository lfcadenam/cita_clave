<?php

namespace App\Services;

use App\Enums\AppointmentStatus;
use App\Enums\PaymentMethod;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Tenant;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Orquestador bidireccional de mensajes entrantes de Meta WhatsApp Cloud API.
 *
 * Automatiza:
 * 1. Botones de administradora (Aprobar / Rechazar comprobante Nequi sin abrir el panel).
 * 2. Botones rápidos y respuestas de clienta (Confirmar asistencia, Cancelar, Reagendar).
 * 3. Recepción directa de imágenes/PDF de comprobantes Nequi en el chat.
 * 4. Lanzamiento del WhatsApp Flow de agendamiento cuando la clienta solicita cita.
 */
class WhatsAppInboundAutomationService
{
    public function __construct(
        protected WhatsAppNotificationService $whatsAppService,
        protected WhatsAppFlowCryptoService $cryptoService
    ) {}

    /**
     * Procesa un mensaje entrante del webhook de Meta Cloud API.
     */
    public function handleIncomingMessage(array $message, array $metadata = []): void
    {
        $from = $this->whatsAppService->sanitizePhoneNumber((string) ($message['from'] ?? ''));
        if (empty($from)) {
            return;
        }

        $tenant = $this->resolveTenantFromMetadata($metadata);
        if (! $tenant) {
            Log::warning('[WhatsApp Inbound] No se pudo resolver Tenant para mensaje entrante.', ['metadata' => $metadata]);
            return;
        }

        // Enlazar tenant activo para scopes BelongsToTenant
        app()->instance('active_tenant', $tenant);

        $type = strtolower((string) ($message['type'] ?? 'text'));

        // 1. Respuestas de cierre de WhatsApp Flow (nfm_reply): la cita ya fue creada en data_exchange
        if ($type === 'interactive' && (($message['interactive']['type'] ?? '') === 'nfm_reply')) {
            Log::info("[WhatsApp Inbound] Flow completado por +{$from} en tenant #{$tenant->id}.");
            return;
        }

        // 2. Extraer ID de botón interactivo / quick reply si aplica
        $buttonId = $message['interactive']['button_reply']['id']
            ?? $message['interactive']['list_reply']['id']
            ?? $message['button']['payload']
            ?? null;

        $textBody = trim((string) (
            $message['text']['body']
            ?? $message['interactive']['button_reply']['title']
            ?? $message['interactive']['list_reply']['title']
            ?? $message['button']['text']
            ?? ''
        ));

        // 3. Acciones rápidas de la Administradora del Salón (Aprobar / Rechazar abono Nequi)
        if ($buttonId && (str_starts_with($buttonId, 'admin_approve_nequi:') || str_starts_with($buttonId, 'admin_reject_nequi:'))) {
            $this->handleAdminQuickAction($tenant, $from, $buttonId);
            return;
        }

        // 4. Recepción automática de comprobante Nequi por imagen o documento PDF
        if (in_array($type, ['image', 'document'], true)) {
            $this->handleIncomingMediaReceipt($tenant, $from, $message, $type);
            return;
        }

        // 5. Acciones rápidas de clienta vía botón (confirm_appt / cancel_appt / reschedule_appt / open_booking_flow)
        if ($buttonId) {
            if ($this->handleClientButtonAction($tenant, $from, $buttonId)) {
                return;
            }
        }

        // 6. Intenciones por texto libre (confirmar asistencia, cancelar, reagendar o agendar)
        $normalized = $this->normalizeText($textBody);
        if ($normalized === '') {
            return;
        }

        if ($this->matchesConfirmIntent($normalized)) {
            if ($this->confirmUpcomingAppointmentForPhone($tenant, $from)) {
                return;
            }
        }

        if ($this->matchesCancelIntent($normalized)) {
            if ($this->cancelUpcomingAppointmentForPhone($tenant, $from)) {
                return;
            }
        }

        if ($this->matchesRescheduleIntent($normalized)) {
            if ($this->sendRescheduleLinkForPhone($tenant, $from)) {
                return;
            }
        }

        if ($this->matchesBookingOrGreetingIntent($normalized)) {
            $this->sendBookingFlowOrFallback($tenant, $from);
        }
    }

    /**
     * Procesa botones rápidos de la administradora (Aprobar / Rechazar comprobante Nequi).
     */
    protected function handleAdminQuickAction(Tenant $tenant, string $fromPhone, string $buttonId): void
    {
        $adminPhone = $this->whatsAppService->sanitizePhoneNumber((string) ($tenant->whatsapp_number ?: $tenant->phone ?: config('whatsapp.admin_phone', '')));

        // Validar que el remitente sea realmente la administradora del salón
        $isAdmin = ! empty($adminPhone) && $fromPhone === $adminPhone;
        if (! $isAdmin) {
            $adminUserPhones = $tenant->users()
                ->where('role', \App\Enums\UserRole::ADMIN)
                ->whereNotNull('phone')
                ->pluck('phone')
                ->map(fn ($p) => $this->whatsAppService->sanitizePhoneNumber((string) $p))
                ->all();
            $isAdmin = in_array($fromPhone, $adminUserPhones, true);
        }

        if (! $isAdmin) {
            Log::warning("[WhatsApp Inbound] Intento no autorizado de acción admin '{$buttonId}' desde +{$fromPhone}.");
            return;
        }

        [$action, $appointmentNumber] = explode(':', $buttonId, 2);
        $appointment = Appointment::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('appointment_number', trim($appointmentNumber))
            ->first();

        if (! $appointment) {
            $this->whatsAppService->sendTextMessageSafe($fromPhone, "⚠️ No encontré la cita #{$appointmentNumber}.", $tenant);
            return;
        }

        if ($action === 'admin_approve_nequi') {
            if ($appointment->status === AppointmentStatus::CONFIRMED) {
                $this->whatsAppService->sendTextMessageSafe($fromPhone, "ℹ️ La cita #{$appointment->appointment_number} ya se encontraba confirmada.", $tenant);
                return;
            }

            $depositPaid = (float) $appointment->deposit_amount;
            $appointment->update([
                'status' => AppointmentStatus::CONFIRMED,
                'deposit_paid' => $depositPaid,
                'balance_due' => max(0, (float) $appointment->total_amount - $depositPaid),
                'verified_at' => now(),
                'verification_notes' => 'Abono Nequi aprobado por administradora vía WhatsApp.',
            ]);

            $this->whatsAppService->sendTextMessageSafe(
                $fromPhone,
                "✅ *Abono aprobado:* La cita #{$appointment->appointment_number} de *{$appointment->client_name}* quedó confirmada y la clienta ya fue notificada.",
                $tenant
            );
            return;
        }

        if ($action === 'admin_reject_nequi') {
            $appointment->update([
                'status' => AppointmentStatus::PENDING_DEPOSIT,
                'deposit_proof_image' => null,
                'verification_notes' => 'Comprobante rechazado por administradora vía WhatsApp.',
            ]);

            $this->whatsAppService->sendDepositRejected(
                $appointment,
                'No pudimos validar el comprobante enviado. Por favor envíanos una foto más clara o verifica la transferencia.'
            );

            $this->whatsAppService->sendTextMessageSafe(
                $fromPhone,
                "❌ *Comprobante rechazado:* Notificamos a *{$appointment->client_name}* (cita #{$appointment->appointment_number}) para que vuelva a enviar su comprobante.",
                $tenant
            );
        }
    }

    /**
     * Descarga y asocia automáticamente una imagen/PDF de comprobante Nequi a la cita pendiente de la clienta.
     */
    protected function handleIncomingMediaReceipt(Tenant $tenant, string $fromPhone, array $message, string $type): void
    {
        $appointment = $this->findLatestAppointmentForPhone($tenant, $fromPhone, [
            AppointmentStatus::PENDING_DEPOSIT->value,
            AppointmentStatus::PENDING_VERIFICATION->value,
        ]);

        if (! $appointment) {
            return;
        }

        $mediaId = $type === 'image'
            ? (string) ($message['image']['id'] ?? '')
            : (string) ($message['document']['id'] ?? '');

        if (empty($mediaId)) {
            return;
        }

        $downloaded = $this->whatsAppService->downloadMetaMedia($mediaId, $tenant);
        if (! $downloaded) {
            $voucherUrl = url("/reserva/confirmacion/{$appointment->appointment_number}");
            $this->whatsAppService->sendTextMessageSafe(
                $fromPhone,
                "⚠️ Recibimos tu mensaje, pero no pudimos descargar la imagen del comprobante. Por favor súbela aquí para asegurar tu cupo:\n{$voucherUrl}",
                $tenant
            );
            return;
        }

        $safeApptNum = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $appointment->appointment_number);
        $fileName = "receipts/wa_{$safeApptNum}_" . now()->format('YmdHis') . ".{$downloaded['extension']}";

        Storage::disk('public')->put($fileName, $downloaded['contents']);

        $appointment->update([
            'deposit_proof_image' => $fileName,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
            'status' => AppointmentStatus::PENDING_VERIFICATION,
            'verification_notes' => 'Comprobante recibido automáticamente vía WhatsApp.',
        ]);

        $clientName = $appointment->getNotificationClientName();
        $this->whatsAppService->sendTextMessageSafe(
            $fromPhone,
            "✅ *¡Comprobante recibido, {$clientName}!*\n\n"
            . "Asociamos tu comprobante a la cita *#{$appointment->appointment_number}*. "
            . "Lo estamos validando y te confirmaremos por este mismo chat en breve. 🌸",
            $tenant
        );

        $proofPublicUrl = url('/storage/' . $fileName);
        $this->whatsAppService->sendAdminDepositReceiptForApproval($appointment, $proofPublicUrl);

        Log::info("[WhatsApp Inbound] Comprobante Nequi guardado ({$fileName}) para cita #{$appointment->appointment_number}.");
    }

    /**
     * Maneja acciones de botones rápidos enviados a la clienta.
     */
    protected function handleClientButtonAction(Tenant $tenant, string $fromPhone, string $buttonId): bool
    {
        if ($buttonId === 'open_booking_flow') {
            $this->sendBookingFlowOrFallback($tenant, $fromPhone);
            return true;
        }

        if (str_starts_with($buttonId, 'confirm_appt:')) {
            $apptNumber = trim(substr($buttonId, strlen('confirm_appt:')));
            return $this->confirmUpcomingAppointmentForPhone($tenant, $fromPhone, $apptNumber);
        }

        if (str_starts_with($buttonId, 'cancel_appt:')) {
            $apptNumber = trim(substr($buttonId, strlen('cancel_appt:')));
            return $this->cancelUpcomingAppointmentForPhone($tenant, $fromPhone, $apptNumber);
        }

        if (str_starts_with($buttonId, 'reschedule_appt:')) {
            $apptNumber = trim(substr($buttonId, strlen('reschedule_appt:')));
            return $this->sendRescheduleLinkForPhone($tenant, $fromPhone, $apptNumber);
        }

        return false;
    }

    /**
     * Confirma asistencia de la cita próxima de la clienta.
     */
    protected function confirmUpcomingAppointmentForPhone(Tenant $tenant, string $fromPhone, ?string $appointmentNumber = null): bool
    {
        $appointment = $this->findLatestAppointmentForPhone(
            $tenant,
            $fromPhone,
            [
                AppointmentStatus::PENDING_CONFIRMATION->value,
                AppointmentStatus::CONFIRMED->value,
            ],
            $appointmentNumber
        );

        if (! $appointment) {
            return false;
        }

        $appointment->confirmAttendance();

        $clientName = $appointment->getNotificationClientName();
        $serviceName = $appointment->service?->name ?? 'Servicio';
        $dateFormatted = ucfirst(Carbon::parse($appointment->appointment_date)->locale('es')->isoFormat('dddd D [de] MMMM'));
        $startTime = substr((string) $appointment->start_time, 0, 5);
        $voucherUrl = url("/reserva/confirmacion/{$appointment->appointment_number}");

        $this->whatsAppService->sendTextMessageSafe(
            $fromPhone,
            "✅ *¡Asistencia confirmada, {$clientName}!*\n\n"
            . "Te esperamos para tu cita:\n"
            . "💅 *Servicio:* {$serviceName}\n"
            . "📅 *Fecha:* {$dateFormatted}\n"
            . "⏰ *Hora:* {$startTime}\n\n"
            . "🎟️ *Comprobante digital:* {$voucherUrl}\n\n"
            . "🤍 Gracias por confirmar, ¡nos vemos pronto!",
            $tenant
        );

        Log::info("[WhatsApp Inbound] Asistencia confirmada por WhatsApp para cita #{$appointment->appointment_number}.");
        return true;
    }

    /**
     * Cancela la cita próxima si cumple política de >24 horas.
     */
    protected function cancelUpcomingAppointmentForPhone(Tenant $tenant, string $fromPhone, ?string $appointmentNumber = null): bool
    {
        $appointment = $this->findLatestAppointmentForPhone(
            $tenant,
            $fromPhone,
            [
                AppointmentStatus::PENDING_CONFIRMATION->value,
                AppointmentStatus::PENDING_DEPOSIT->value,
                AppointmentStatus::PENDING_VERIFICATION->value,
                AppointmentStatus::CONFIRMED->value,
            ],
            $appointmentNumber
        );

        if (! $appointment) {
            return false;
        }

        if (! $appointment->canBeCancelledByClient()) {
            $hours = max(0, $appointment->hoursUntilStart());
            $this->whatsAppService->sendTextMessageSafe(
                $fromPhone,
                "⚠️ Tu cita *#{$appointment->appointment_number}* inicia en menos de 24 horas ({$hours}h). "
                . "Por política del salón, las cancelaciones con menos de 24h requieren atención directa. Por favor escríbenos para ayudarte.",
                $tenant
            );
            return true;
        }

        $appointment->skipObserverCancelWhatsApp = true;
        $appointment->update([
            'status' => AppointmentStatus::CANCELLED,
            'cancelled_at' => now(),
            'cancellation_reason' => 'Cancelada por la clienta vía WhatsApp.',
        ]);

        $body = "🚫 Tu cita *#{$appointment->appointment_number}* ha sido cancelada exitosamente.\n\n"
            . "Cuando quieras volver a agendar, solo toca el botón o escríbenos *Agendar*. 🌸";

        if ($tenant->isMetaFlowConfigured()) {
            $flowToken = $this->cryptoService->buildFlowToken($tenant->id, $fromPhone);
            $this->whatsAppService->sendFlowMessageViaMeta(
                phone: $fromPhone,
                flowId: $tenant->meta_flow_id,
                flowToken: $flowToken,
                ctaText: 'Agendar Nueva Cita',
                body: $body,
                tenant: $tenant,
                header: 'Cita Cancelada',
                mode: strtolower((string) $tenant->meta_flow_status) === 'published' ? 'published' : 'draft'
            );
        } else {
            $this->whatsAppService->sendTextMessageSafe($fromPhone, $body . "\n👉 " . url('/'), $tenant);
        }

        Log::info("[WhatsApp Inbound] Cita #{$appointment->appointment_number} cancelada vía WhatsApp.");
        return true;
    }

    /**
     * Envía enlace directo y seguro de reagendamiento.
     */
    protected function sendRescheduleLinkForPhone(Tenant $tenant, string $fromPhone, ?string $appointmentNumber = null): bool
    {
        $appointment = $this->findLatestAppointmentForPhone(
            $tenant,
            $fromPhone,
            [
                AppointmentStatus::PENDING_CONFIRMATION->value,
                AppointmentStatus::PENDING_DEPOSIT->value,
                AppointmentStatus::PENDING_VERIFICATION->value,
                AppointmentStatus::CONFIRMED->value,
            ],
            $appointmentNumber
        );

        if (! $appointment) {
            return false;
        }

        if (! $appointment->canBeRescheduledByClient()) {
            $this->whatsAppService->sendTextMessageSafe(
                $fromPhone,
                "⚠️ Tu cita *#{$appointment->appointment_number}* está a menos de 24 horas de iniciar y no puede reagendarse automáticamente. Escríbenos para revisar opciones contigo.",
                $tenant
            );
            return true;
        }

        $token = $appointment->generateSecurityToken();
        $rescheduleUrl = url("/reserva/reagendar/{$appointment->appointment_number}?token={$token}");

        $this->whatsAppService->sendTextMessageSafe(
            $fromPhone,
            "🔄 *Reagendar tu cita #{$appointment->appointment_number}*\n\n"
            . "Elige tu nueva fecha y horario aquí:\n{$rescheduleUrl}",
            $tenant
        );

        return true;
    }

    /**
     * Envía el botón del WhatsApp Flow de agendamiento (o link web si el Flow no está publicado).
     */
    public function sendBookingFlowOrFallback(Tenant $tenant, string $fromPhone): void
    {
        $salonName = $tenant->name ?: 'Cita Clave';
        $customer = $this->findCustomerByPhone($tenant, $fromPhone);
        $clientGreeting = $customer
            ? '¡Hola ' . ($customer->nickname ?: explode(' ', trim((string) $customer->name))[0]) . '! 🌸'
            : "¡Hola! Bienvenida a *{$salonName}* 🌸";

        $customWelcome = trim((string) ($tenant->whatsapp_welcome_message ?? ''));
        $body = $customWelcome !== ''
            ? "{$clientGreeting}\n\n{$customWelcome}"
            : "{$clientGreeting}\n\nPuedes agendar tu cita en segundos eligiendo tu servicio, fecha y horario disponible directamente desde aquí:";

        if ($tenant->isMetaFlowConfigured()) {
            $flowToken = $this->cryptoService->buildFlowToken($tenant->id, $fromPhone);
            $ctaLabel = (string) config('whatsapp.meta.flows.cta_label', 'Agendar Cita');

            $res = $this->whatsAppService->sendFlowMessageViaMeta(
                phone: $fromPhone,
                flowId: $tenant->meta_flow_id,
                flowToken: $flowToken,
                ctaText: $ctaLabel,
                body: $body,
                tenant: $tenant,
                header: $salonName,
                footer: 'Agenda rápida y en tiempo real',
                mode: strtolower((string) $tenant->meta_flow_status) === 'published' ? 'published' : 'draft'
            );

            if ($res['success'] ?? false) {
                return;
            }
        }

        $bookingUrl = url('/');
        $this->whatsAppService->sendTextMessageSafe(
            $fromPhone,
            "{$body}\n\n👉 *Reserva aquí:* {$bookingUrl}",
            $tenant
        );
    }

    protected function resolveTenantFromMetadata(array $metadata): ?Tenant
    {
        $phoneNumberId = trim((string) ($metadata['phone_number_id'] ?? ''));
        if ($phoneNumberId !== '') {
            $tenant = Tenant::where('meta_phone_number_id', $phoneNumberId)
                ->where('is_active', true)
                ->first();
            if ($tenant) {
                return $tenant;
            }
        }

        return Tenant::where('is_active', true)->first();
    }

    protected function findLatestAppointmentForPhone(
        Tenant $tenant,
        string $rawPhone,
        array $statuses,
        ?string $appointmentNumber = null
    ): ?Appointment {
        $query = Appointment::withoutGlobalScopes()
            ->with(['service', 'tenant', 'customer'])
            ->where('tenant_id', $tenant->id)
            ->whereIn('status', $statuses);

        if (! empty($appointmentNumber)) {
            return $query->where('appointment_number', trim($appointmentNumber))->first();
        }

        $clean = preg_replace('/\D/', '', $rawPhone);
        $phone10 = preg_replace('/^57(\d{10})$/', '$1', $clean);

        return $query
            ->whereDate('appointment_date', '>=', Carbon::today()->toDateString())
            ->where(function ($q) use ($clean, $phone10) {
                $q->where('client_phone', 'LIKE', "%{$phone10}%")
                    ->orWhere('client_phone', 'LIKE', "%{$clean}%");
            })
            ->orderBy('appointment_date', 'asc')
            ->orderBy('start_time', 'asc')
            ->first();
    }

    protected function findCustomerByPhone(Tenant $tenant, string $rawPhone): ?Customer
    {
        $clean = preg_replace('/\D/', '', $rawPhone);
        if (strlen($clean) < 7) {
            return null;
        }

        $phone10 = preg_replace('/^57(\d{10})$/', '$1', $clean);

        return Customer::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where(function ($q) use ($clean, $phone10) {
                $q->where('phone', 'LIKE', "%{$phone10}%")
                    ->orWhere('phone', 'LIKE', "%{$clean}%");
            })
            ->first();
    }

    protected function normalizeText(string $text): string
    {
        $lower = mb_strtolower(trim($text), 'UTF-8');
        $ascii = strtr($lower, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u',
        ]);
        return preg_replace('/\s+/', ' ', $ascii);
    }

    protected function matchesConfirmIntent(string $text): bool
    {
        return (bool) preg_match('/^(si\b.*confirm|confirmo\b|confirmar\b|asistire\b|si asistire\b|confirmado\b)/', $text);
    }

    protected function matchesCancelIntent(string $text): bool
    {
        return (bool) preg_match('/^(cancelar\b|cancelar cita\b|quiero cancelar\b|no puedo asistir\b)/', $text);
    }

    protected function matchesRescheduleIntent(string $text): bool
    {
        return (bool) preg_match('/^(reagendar\b|cambiar cita\b|cambiar fecha\b|cambiar hora\b|reprogramar\b)/', $text);
    }

    protected function matchesBookingOrGreetingIntent(string $text): bool
    {
        return (bool) preg_match(
            '/\b(hola|buenos dias|buenas tardes|buenas noches|agendar|agenda|cita|reservar|reserva|disponibilidad|horarios|horario|turno|menu|precio|precios|servicios)\b/',
            $text
        );
    }
}
