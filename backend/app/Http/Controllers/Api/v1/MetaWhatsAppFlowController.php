<?php

namespace App\Http\Controllers\Api\v1;

use App\Enums\AppointmentStatus;
use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Service;
use App\Models\Tenant;
use App\Services\BoldPaymentService;
use App\Services\BookingAvailabilityService;
use App\Services\WhatsAppFlowCryptoService;
use App\Services\WhatsAppNotificationService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Endpoint dinámico oficial de Meta WhatsApp Flows (Data API v3.0).
 *
 * POST /api/v1/webhooks/whatsapp/flow/{tenantSlug?}
 *
 * Maneja:
 * - ping (health-check cifrado de Meta)
 * - INIT (carga servicios y días con disponibilidad real)
 * - data_exchange (cambio de servicio, carga de horarios, resumen y creación atómica de cita)
 */
class MetaWhatsAppFlowController extends Controller
{
    public function __construct(
        protected WhatsAppFlowCryptoService $cryptoService,
        protected BookingAvailabilityService $availabilityService,
        protected WhatsAppNotificationService $whatsAppService
    ) {}

    public function handle(Request $request, ?string $tenantSlug = null): Response
    {
        if (! $this->hasValidSignature($request)) {
            Log::warning('[WhatsApp Flow] Firma X-Hub-Signature-256 inválida.');
            return response('Unauthorized', 401);
        }

        $payload = $request->json()->all();
        if (
            empty($payload['encrypted_flow_data'])
            || empty($payload['encrypted_aes_key'])
            || empty($payload['initial_vector'])
        ) {
            return response('Bad Request: missing encrypted flow fields', 400);
        }

        $resolved = $this->decryptForTenant($payload, $tenantSlug);
        if (! $resolved) {
            Log::warning('[WhatsApp Flow] No se pudo descifrar el payload con ninguna llave privada configurada.');
            // Meta exige HTTP 421 cuando falla el descifrado para refrescar/alertar llave
            return response('Failed to decrypt request', 421);
        }

        /** @var Tenant $tenant */
        $tenant = $resolved['tenant'];
        $decryptedBody = $resolved['decryptedBody'];
        $aesKey = $resolved['aesKey'];
        $initialVector = $resolved['initialVector'];

        // Vincular el tenant activo para scopes BelongsToTenant
        app()->instance('active_tenant', $tenant);

        $action = strtolower((string) ($decryptedBody['action'] ?? ''));

        try {
            $responseData = match ($action) {
                'ping' => [
                    'data' => [
                        'status' => 'active',
                    ],
                ],
                'init' => $this->handleInit($tenant, $decryptedBody),
                'data_exchange' => $this->handleDataExchange($tenant, $decryptedBody),
                default => [
                    'data' => [
                        'error_message' => 'Acción de flujo no soportada.',
                    ],
                ],
            };
        } catch (\Throwable $e) {
            Log::error("[WhatsApp Flow] Error procesando acción '{$action}' para tenant #{$tenant->id}: " . $e->getMessage());
            $responseData = [
                'screen' => (string) ($decryptedBody['screen'] ?? 'SELECT_SERVICE'),
                'data' => [
                    'error_message' => 'Ocurrió un inconveniente temporal. Intenta de nuevo en unos segundos.',
                ],
            ];
        }

        $encryptedResponse = $this->cryptoService->encryptResponse($responseData, $aesKey, $initialVector);

        return response($encryptedResponse, 200)->header('Content-Type', 'text/plain');
    }

    /**
     * Acción INIT: carga servicios activos, identifica clienta y calcula fechas disponibles.
     */
    protected function handleInit(Tenant $tenant, array $body): array
    {
        $tokenData = $this->cryptoService->parseFlowToken($body['flow_token'] ?? null);
        $clientPhone = $tokenData['client_phone'] ?? '';
        $customer = $this->findCustomerByPhone($tenant, $clientPhone);

        $services = $this->getActiveServicesOptions($tenant);
        $firstService = $this->getFirstActiveService($tenant);
        $dates = $firstService ? $this->getAvailableDateOptions($firstService) : [];

        $greetingName = $customer
            ? ($customer->nickname ?: explode(' ', trim((string) $customer->name))[0])
            : null;

        $welcomeCaption = $greetingName
            ? "Hola {$greetingName} ✨ Elige el servicio y la fecha que prefieras."
            : 'Elige tu servicio y la fecha disponible para ver horarios en vivo.';

        return [
            'screen' => 'SELECT_SERVICE',
            'data' => [
                'welcome_caption' => $welcomeCaption,
                'services' => $services,
                'dates' => $dates,
                'selected_service' => $firstService ? (string) $firstService->id : '',
                'error_message' => empty($services) ? 'No hay servicios disponibles actualmente.' : '',
            ],
        ];
    }

    /**
     * Acción data_exchange: maneja interacciones entre pantallas hasta confirmar la reserva.
     */
    protected function handleDataExchange(Tenant $tenant, array $body): array
    {
        $screen = strtoupper((string) ($body['screen'] ?? 'SELECT_SERVICE'));
        $data = is_array($body['data'] ?? null) ? $body['data'] : [];
        $trigger = strtolower((string) ($data['trigger'] ?? ''));
        $flowToken = (string) ($body['flow_token'] ?? '');
        $tokenData = $this->cryptoService->parseFlowToken($flowToken);
        $clientPhone = $tokenData['client_phone'] ?? '';

        // 1. Cambio de servicio en SELECT_SERVICE -> recalcular fechas con disponibilidad real
        if ($screen === 'SELECT_SERVICE' && $trigger === 'service_selected') {
            $service = Service::where('tenant_id', $tenant->id)
                ->where('is_active', true)
                ->find((int) ($data['service_id'] ?? 0));

            $dates = $service ? $this->getAvailableDateOptions($service) : [];

            return [
                'screen' => 'SELECT_SERVICE',
                'data' => [
                    'welcome_caption' => $service
                        ? "Fechas disponibles para {$service->name}:"
                        : 'Elige tu servicio y la fecha disponible.',
                    'services' => $this->getActiveServicesOptions($tenant),
                    'dates' => $dates,
                    'selected_service' => $service ? (string) $service->id : '',
                    'error_message' => empty($dates) ? 'No encontramos fechas libres próximas para este servicio.' : '',
                ],
            ];
        }

        // 2. Continuar desde SELECT_SERVICE -> cargar horarios libres en SELECT_TIME
        if ($screen === 'SELECT_SERVICE' || $trigger === 'load_slots') {
            $service = Service::where('tenant_id', $tenant->id)
                ->where('is_active', true)
                ->find((int) ($data['service_id'] ?? 0));
            $dateStr = trim((string) ($data['date'] ?? ''));

            if (! $service || empty($dateStr)) {
                return [
                    'screen' => 'SELECT_SERVICE',
                    'data' => [
                        'welcome_caption' => 'Por favor selecciona servicio y fecha para continuar.',
                        'services' => $this->getActiveServicesOptions($tenant),
                        'dates' => $service ? $this->getAvailableDateOptions($service) : [],
                        'selected_service' => $service ? (string) $service->id : '',
                        'error_message' => 'Debes elegir un servicio y una fecha.',
                    ],
                ];
            }

            $slots = $this->availabilityService->getAvailableSlots($service, $dateStr);
            if (empty($slots)) {
                return [
                    'screen' => 'SELECT_SERVICE',
                    'data' => [
                        'welcome_caption' => 'Elige otra fecha disponible:',
                        'services' => $this->getActiveServicesOptions($tenant),
                        'dates' => $this->getAvailableDateOptions($service),
                        'selected_service' => (string) $service->id,
                        'error_message' => 'Ese día ya no tiene horarios libres. Por favor elige otra fecha.',
                    ],
                ];
            }

            $customer = $this->findCustomerByPhone($tenant, $clientPhone);
            $dateLabel = ucfirst(Carbon::parse($dateStr)->locale('es')->isoFormat('dddd D [de] MMMM'));
            $priceFormatted = number_format((float) $service->base_price, 0, ',', '.');

            return [
                'screen' => 'SELECT_TIME',
                'data' => [
                    'service_id' => (string) $service->id,
                    'service_label' => "{$service->name} ({$service->duration_minutes} min • \${$priceFormatted})",
                    'date' => $dateStr,
                    'date_label' => "📅 {$dateLabel}",
                    'slots' => array_map(fn (array $slot) => [
                        'id' => (string) $slot['start_time'],
                        'title' => (string) ($slot['label'] ?? $slot['start_time']),
                    ], array_slice($slots, 0, 20)),
                    'client_name' => (string) ($customer?->name ?? ''),
                    'client_email' => (string) ($customer?->email ?? ''),
                    'error_message' => '',
                ],
            ];
        }

        // 3. Revisión previa a confirmar (SELECT_TIME -> SUMMARY)
        if ($screen === 'SELECT_TIME' || $trigger === 'review_booking') {
            $service = Service::where('tenant_id', $tenant->id)
                ->where('is_active', true)
                ->find((int) ($data['service_id'] ?? 0));
            $dateStr = trim((string) ($data['date'] ?? ''));
            $startTime = substr(trim((string) ($data['start_time'] ?? '')), 0, 5);
            $clientName = trim((string) ($data['client_name'] ?? ''));
            $clientEmail = trim((string) ($data['client_email'] ?? ''));
            $clientNotes = trim((string) ($data['client_notes'] ?? ''));

            if (! $service || empty($dateStr) || empty($startTime) || empty($clientName)) {
                return [
                    'screen' => 'SELECT_TIME',
                    'data' => [
                        'service_id' => (string) ($data['service_id'] ?? ''),
                        'service_label' => $service?->name ?? 'Servicio',
                        'date' => $dateStr,
                        'date_label' => $dateStr,
                        'slots' => $service && $dateStr ? array_map(fn ($s) => ['id' => $s['start_time'], 'title' => $s['label'] ?? $s['start_time']], $this->availabilityService->getAvailableSlots($service, $dateStr)) : [],
                        'client_name' => $clientName,
                        'client_email' => $clientEmail,
                        'error_message' => 'Completa la hora y tu nombre para continuar.',
                    ],
                ];
            }

            if (! $this->availabilityService->isSlotAvailable($service, $dateStr, $startTime)) {
                return [
                    'screen' => 'SELECT_TIME',
                    'data' => [
                        'service_id' => (string) $service->id,
                        'service_label' => $service->name,
                        'date' => $dateStr,
                        'date_label' => ucfirst(Carbon::parse($dateStr)->locale('es')->isoFormat('dddd D [de] MMMM')),
                        'slots' => array_map(fn ($s) => ['id' => $s['start_time'], 'title' => $s['label'] ?? $s['start_time']], $this->availabilityService->getAvailableSlots($service, $dateStr)),
                        'client_name' => $clientName,
                        'client_email' => $clientEmail,
                        'error_message' => 'Ese horario acaba de ocuparse. Por favor selecciona otro.',
                    ],
                ];
            }

            $customer = $this->findCustomerByPhone($tenant, $clientPhone);
            $isRecurring = $customer ? $customer->isRecurring() : false;
            $depositAmount = (float) $service->deposit_amount;
            $needsDeposit = ! $isRecurring && $depositAmount > 0;

            $dateFormatted = ucfirst(Carbon::parse($dateStr)->locale('es')->isoFormat('dddd D [de] MMMM [de] YYYY'));
            $totalFormatted = number_format((float) $service->base_price, 0, ',', '.');
            $depositFormatted = number_format($depositAmount, 0, ',', '.');

            $summaryText = "👤 {$clientName}\n"
                . "💅 {$service->name}\n"
                . "📅 {$dateFormatted}\n"
                . "⏰ {$startTime}\n"
                . "💰 Total: \${$totalFormatted} COP";

            $paymentNote = $needsDeposit
                ? "💳 Como clienta nueva, te enviaremos al chat los datos de Nequi" . ($tenant->isBoldConfigured() ? ' y el link de Bold' : '') . " para el abono de \${$depositFormatted} COP. Podrás enviar la foto del comprobante ahí mismo."
                : '⭐ Como clienta habitual, tu cita quedará reservada en estado Pendiente de Confirmación (pago en el salón) y te recordaremos el día anterior.';

            return [
                'screen' => 'SUMMARY',
                'data' => [
                    'service_id' => (string) $service->id,
                    'date' => $dateStr,
                    'start_time' => $startTime,
                    'client_name' => $clientName,
                    'client_email' => $clientEmail,
                    'client_notes' => $clientNotes,
                    'summary_text' => $summaryText,
                    'payment_note' => $paymentNote,
                    'error_message' => '',
                ],
            ];
        }

        // 4. Confirmación definitiva (SUMMARY -> creación atómica de cita)
        if ($screen === 'SUMMARY' || $trigger === 'confirm_booking') {
            return $this->finalizeBooking($tenant, $data, $flowToken, $clientPhone);
        }

        return $this->handleInit($tenant, $body);
    }

    /**
     * Crea la cita de forma atómica con bloqueo de solapamiento y envía el mensaje post-reserva.
     *
     * Reglas de negocio:
     * - Clientas habituales (o servicio con abono 0): estado PENDING_CONFIRMATION (para notificar día antes).
     * - Clientas nuevas con abono > 0: estado PENDING_DEPOSIT + envío de datos Nequi / link Bold + link web.
     */
    protected function finalizeBooking(Tenant $tenant, array $data, string $flowToken, string $clientPhone): array
    {
        $service = Service::where('tenant_id', $tenant->id)
            ->where('is_active', true)
            ->find((int) ($data['service_id'] ?? 0));

        $dateStr = trim((string) ($data['date'] ?? ''));
        $startTime = substr(trim((string) ($data['start_time'] ?? '')), 0, 5);
        $clientName = trim((string) ($data['client_name'] ?? 'Clienta'));
        $clientEmail = trim((string) ($data['client_email'] ?? '')) ?: null;
        $clientNotes = trim((string) ($data['client_notes'] ?? '')) ?: null;
        $cleanPhone = $this->normalizeClientPhone($clientPhone);

        if (! $service || empty($dateStr) || empty($startTime) || empty($cleanPhone)) {
            return [
                'screen' => 'SUMMARY',
                'data' => array_merge($data, [
                    'error_message' => 'Faltan datos para completar la reserva. Intenta nuevamente.',
                ]),
            ];
        }

        $date = Carbon::parse($dateStr);
        $endTime = Carbon::parse($date->toDateString() . ' ' . $startTime)
            ->addMinutes((int) $service->duration_minutes)
            ->format('H:i:s');

        $customer = $this->findCustomerByPhone($tenant, $cleanPhone);
        $isRecurring = $customer ? $customer->isRecurring() : false;
        $serviceDeposit = (float) $service->deposit_amount;
        $needsDeposit = ! $isRecurring && $serviceDeposit > 0;

        $appointment = DB::transaction(function () use (
            $tenant,
            $service,
            $date,
            $startTime,
            $endTime,
            $clientName,
            $cleanPhone,
            $clientEmail,
            $clientNotes,
            $customer,
            $needsDeposit,
            $serviceDeposit
        ) {
            if (! $this->availabilityService->isSlotAvailable($service, $date, $startTime)) {
                return null;
            }

            if (Appointment::hasConflict($date, $startTime, $endTime, null, $tenant->id, lockForUpdate: true)) {
                return null;
            }

            $appointment = new Appointment([
                'tenant_id' => $tenant->id,
                'customer_id' => $customer?->id,
                'service_id' => $service->id,
                'client_name' => $clientName,
                'client_phone' => $cleanPhone,
                'client_email' => $clientEmail,
                'client_notes' => $clientNotes,
                'appointment_date' => $date->toDateString(),
                'start_time' => $startTime . ':00',
                'end_time' => $endTime,
                'total_amount' => $service->base_price,
                'deposit_amount' => $needsDeposit ? $serviceDeposit : 0,
                'deposit_paid' => 0,
                'balance_due' => $service->base_price,
                'payment_method' => $needsDeposit ? PaymentMethod::NEQUI_TRANSFER : PaymentMethod::CASH_AT_LOCATION,
                'status' => $needsDeposit
                    ? AppointmentStatus::PENDING_DEPOSIT
                    : AppointmentStatus::PENDING_CONFIRMATION,
            ]);

            // El Observer enviará la alerta al admin y ajustará almuerzo; nosotros enviamos el mensaje enriquecido a la clienta
            $appointment->skipObserverClientWhatsApp = true;
            $appointment->save();

            return $appointment;
        });

        if (! $appointment) {
            return [
                'screen' => 'SUMMARY',
                'data' => array_merge($data, [
                    'error_message' => 'Lo sentimos, ese horario acaba de ocuparse. Cierra y elige otro horario.',
                ]),
            ];
        }

        // Enviar mensaje post-Flow al chat (ya estamos dentro de la ventana gratuita de 24h)
        try {
            $this->sendPostFlowBookingMessage($tenant, $appointment, $needsDeposit);
        } catch (\Throwable $e) {
            Log::warning("[WhatsApp Flow] Error enviando mensaje post-reserva para cita #{$appointment->appointment_number}: " . $e->getMessage());
        }

        return [
            'screen' => 'SUCCESS',
            'data' => [
                'extension_message_response' => [
                    'params' => [
                        'flow_token' => $flowToken,
                        'appointment_number' => $appointment->appointment_number,
                        'status' => $appointment->status->value,
                    ],
                ],
            ],
        ];
    }

    /**
     * Envía al chat el resumen de la reserva creada desde el Flow:
     * - Habitual: estado Pendiente de Confirmación + recordatorio día antes.
     * - Nueva: datos Nequi + link Bold (si configurado) + link web + instrucción para enviar foto aquí.
     */
    protected function sendPostFlowBookingMessage(Tenant $tenant, Appointment $appointment, bool $needsDeposit): void
    {
        $appointment->loadMissing(['service', 'tenant', 'customer']);
        $clientName = $appointment->getNotificationClientName();
        $serviceName = $appointment->service?->name ?? 'Servicio';
        $salonName = $tenant->name ?: 'Cita Clave';
        $dateFormatted = ucfirst(Carbon::parse($appointment->appointment_date)->locale('es')->isoFormat('dddd D [de] MMMM [de] YYYY'));
        $startTime = substr((string) $appointment->start_time, 0, 5);
        $totalFormatted = number_format((float) $appointment->total_amount, 0, ',', '.');
        $voucherUrl = url("/reserva/confirmacion/{$appointment->appointment_number}");

        if (! $needsDeposit) {
            $message = "🌸 *¡Espacio reservado, {$clientName}!*\n\n"
                . "Tu cita quedó agendada en *{$salonName}* en estado *Pendiente de Confirmación*:\n\n"
                . "🔖 *Código:* #{$appointment->appointment_number}\n"
                . "💅 *Servicio:* {$serviceName}\n"
                . "📅 *Fecha:* {$dateFormatted}\n"
                . "⏰ *Hora:* {$startTime}\n"
                . "💰 *Pago en salón:* \${$totalFormatted} COP\n\n"
                . "📲 *El día anterior te enviaremos un recordatorio por aquí* para que confirmes tu asistencia en un toque.\n\n"
                . "🎟️ *Ver detalle de tu reserva:*\n{$voucherUrl}";

            $this->whatsAppService->sendTextMessageSafe($appointment->client_phone, $message, $tenant);
            return;
        }

        $depositFormatted = number_format((float) $appointment->deposit_amount, 0, ',', '.');
        $balanceFormatted = number_format(max(0, (float) $appointment->total_amount - (float) $appointment->deposit_amount), 0, ',', '.');

        $nequiPhone = $tenant->nequi_phone ?: config('payment.nequi.phone', '');
        $nequiHolder = $tenant->nequi_account_holder ?: ($tenant->name ?: 'Salón');

        $paymentLines = [];
        if (! empty($nequiPhone)) {
            $paymentLines[] = "💜 *Opción 1 — Transferencia Nequi:*\n"
                . "   • Número: *{$nequiPhone}*\n"
                . "   • Titular: {$nequiHolder}\n"
                . "   • Valor abono: *\${$depositFormatted} COP*\n"
                . "   📸 *Envía la foto del comprobante directamente aquí en este chat* y lo registraremos al instante.";
        }

        if ($tenant->isBoldConfigured()) {
            try {
                $boldService = app(BoldPaymentService::class);
                $checkout = $boldService->generateCheckoutSession($appointment);
                if (! empty($checkout['checkout_url'])) {
                    $paymentLines[] = "💳 *Opción 2 — Pago en línea (PSE / Tarjeta vía Bold):*\n{$checkout['checkout_url']}";
                }
            } catch (\Throwable $e) {
                Log::warning("[WhatsApp Flow] No se pudo generar link Bold para #{$appointment->appointment_number}: " . $e->getMessage());
            }
        }

        $paymentSection = ! empty($paymentLines)
            ? "\n\n" . implode("\n\n", $paymentLines)
            : '';

        $message = "🌸 *¡Tu horario está apartado, {$clientName}!*\n\n"
            . "Para confirmar tu cita en *{$salonName}*, realiza el abono de *\${$depositFormatted} COP* (saldo en salón: \${$balanceFormatted} COP):\n\n"
            . "🔖 *Código:* #{$appointment->appointment_number}\n"
            . "💅 *Servicio:* {$serviceName}\n"
            . "📅 *Fecha:* {$dateFormatted}\n"
            . "⏰ *Hora:* {$startTime}\n"
            . "💰 *Total:* \${$totalFormatted} COP"
            . $paymentSection
            . "\n\n🌐 *También puedes subir tu comprobante o consultar tu cita aquí:*\n{$voucherUrl}";

        $this->whatsAppService->sendTextMessageSafe($appointment->client_phone, $message, $tenant);
    }

    /**
     * Descifra el payload buscando la llave privada del Tenant correspondiente.
     *
     * @return array{tenant: Tenant, decryptedBody: array, aesKey: string, initialVector: string}|null
     */
    protected function decryptForTenant(array $payload, ?string $tenantSlug = null): ?array
    {
        $candidates = Tenant::query()
            ->where('is_active', true)
            ->whereNotNull('meta_flow_private_key')
            ->when(! empty($tenantSlug), fn ($q) => $q->where('slug', $tenantSlug))
            ->get();

        if ($candidates->isEmpty() && ! empty($tenantSlug)) {
            $candidates = Tenant::query()
                ->where('is_active', true)
                ->whereNotNull('meta_flow_private_key')
                ->get();
        }

        foreach ($candidates as $tenant) {
            try {
                $privateKey = (string) $tenant->meta_flow_private_key;
                if (empty($privateKey)) {
                    continue;
                }

                $decrypted = $this->cryptoService->decryptRequest($payload, $privateKey);
                return array_merge($decrypted, ['tenant' => $tenant]);
            } catch (\Throwable $e) {
                // Probar siguiente tenant si la llave no corresponde
            }
        }

        return null;
    }

    protected function getActiveServicesOptions(Tenant $tenant): array
    {
        return Service::where('tenant_id', $tenant->id)
            ->where('is_active', true)
            ->orderByDesc('is_favorite')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->limit(25)
            ->get()
            ->map(function (Service $service) {
                $price = number_format((float) $service->base_price, 0, ',', '.');
                return [
                    'id' => (string) $service->id,
                    'title' => mb_substr($service->name, 0, 30),
                    'description' => "{$service->duration_minutes} min • \${$price}",
                ];
            })
            ->values()
            ->all();
    }

    protected function getFirstActiveService(Tenant $tenant): ?Service
    {
        return Service::where('tenant_id', $tenant->id)
            ->where('is_active', true)
            ->orderByDesc('is_favorite')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->first();
    }

    protected function getAvailableDateOptions(Service $service): array
    {
        $lookaheadDays = max(7, (int) config('whatsapp.meta.flows.lookahead_days', 14));
        $maxDates = max(5, (int) config('whatsapp.meta.flows.max_dates_shown', 10));
        $today = Carbon::today();
        $dates = [];

        for ($i = 0; $i < $lookaheadDays && count($dates) < $maxDates; $i++) {
            $candidate = $today->copy()->addDays($i);
            $slots = $this->availabilityService->getAvailableSlots($service, $candidate);

            if (! empty($slots)) {
                $label = ucfirst($candidate->locale('es')->isoFormat('ddd D MMM')) . ' (' . count($slots) . ' disp.)';
                $dates[] = [
                    'id' => $candidate->toDateString(),
                    'title' => mb_substr($label, 0, 30),
                ];
            }
        }

        return $dates;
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

    protected function normalizeClientPhone(string $rawPhone): string
    {
        $clean = preg_replace('/\D/', '', $rawPhone);
        if (strlen($clean) === 12 && str_starts_with($clean, '57')) {
            return substr($clean, 2);
        }

        return $clean;
    }

    protected function hasValidSignature(Request $request): bool
    {
        $appSecret = (string) config('whatsapp.meta.app_secret');
        if ($appSecret === '') {
            return true;
        }

        $signature = (string) $request->header('X-Hub-Signature-256', '');
        $expected = 'sha256=' . hash_hmac('sha256', $request->getContent(), $appSecret);

        return $signature !== '' && hash_equals($expected, $signature);
    }
}
