<?php

namespace App\Http\Controllers\Api\v1;

use App\Enums\AppointmentStatus;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\BroadcastRecipient;
use App\Models\ReminderJobRunLog;
use App\Models\Tenant;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Webhook oficial de Meta WhatsApp Cloud API (Bidireccional).
 *
 * GET  /api/v1/webhooks/whatsapp -> Verificación (hub.challenge) al registrar el webhook en Meta.
 * POST /api/v1/webhooks/whatsapp -> Recepción y persistencia en BD de estados (sent/delivered/read/failed)
 *                                   y confirmación automática de asistencia ante respuestas afirmativas.
 */
class MetaWhatsAppWebhookController extends Controller
{
    /**
     * Verificación del webhook solicitada por Meta.
     */
    public function verify(Request $request): Response
    {
        $mode = $request->query('hub_mode', $request->query('hub.mode'));
        $token = $request->query('hub_verify_token', $request->query('hub.verify_token'));
        $challenge = $request->query('hub_challenge', $request->query('hub.challenge'));

        $validTokens = array_filter(array_merge(
            [config('whatsapp.meta.verify_token')],
            Tenant::query()->whereNotNull('meta_verify_token')->pluck('meta_verify_token')->all()
        ));

        if ($mode === 'subscribe' && $token && in_array($token, $validTokens, true)) {
            Log::info('[WhatsApp Meta Webhook] Verificación exitosa del webhook.');
            return response((string) $challenge, 200)->header('Content-Type', 'text/plain');
        }

        Log::warning('[WhatsApp Meta Webhook] Verificación rechazada: token inválido.');
        return response('Forbidden', 403);
    }

    /**
     * Recepción y procesamiento inteligente de eventos enviados por Meta.
     */
    public function handle(Request $request): JsonResponse
    {
        if (! $this->hasValidSignature($request)) {
            Log::warning('[WhatsApp Meta Webhook] Firma X-Hub-Signature-256 inválida.');
            return response()->json(['success' => false], 401);
        }

        $payload = $request->json()->all();
        $tz = config('app.timezone', 'America/Bogota');

        try {
            foreach ($payload['entry'] ?? [] as $entry) {
                foreach ($entry['changes'] ?? [] as $change) {
                    $value = $change['value'] ?? [];
                    $metadataPhoneNumberId = trim((string) ($value['metadata']['phone_number_id'] ?? ''));

                    // 1. Estados de entrega en tiempo real (sent, delivered, read, failed)
                    foreach ($value['statuses'] ?? [] as $status) {
                        $this->processStatusUpdate($status, $tz);
                    }

                    // 2. Mensajes entrantes (confirmación directa en chat)
                    foreach ($value['messages'] ?? [] as $message) {
                        $this->processIncomingMessage($message, $metadataPhoneNumberId, $tz);
                    }
                }
            }
        } catch (\Throwable $e) {
            // Nunca devolver error 5xx a Meta para evitar reintentos masivos
            Log::error('[WhatsApp Meta Webhook] Error procesando payload: ' . $e->getMessage());
        }

        return response()->json(['success' => true]);
    }

    /**
     * Actualiza en BD el estado real de entrega de un mensaje por su WAMID.
     */
    protected function processStatusUpdate(array $status, string $tz): void
    {
        $state = strtolower(trim((string) ($status['status'] ?? 'unknown')));
        $recipient = trim((string) ($status['recipient_id'] ?? ''));
        $wamid = trim((string) ($status['id'] ?? ''));

        $errorDetail = null;
        if ($state === 'failed') {
            $error = $status['errors'][0] ?? [];
            $errorDetail = '(#' . ($error['code'] ?? '?') . ') ' . ($error['title'] ?? $error['message'] ?? 'Error de entrega Meta');
            Log::warning("[WhatsApp Meta Webhook] Mensaje {$wamid} a +{$recipient} FALLÓ: {$errorDetail}");
        } else {
            Log::info("[WhatsApp Meta Webhook] Mensaje {$wamid} a +{$recipient}: {$state}");
        }

        if ($wamid === '' || !in_array($state, ['sent', 'delivered', 'read', 'failed'], true)) {
            return;
        }

        $now = Carbon::now($tz);

        // A. Actualizar ReminderJobRunLog (Historial de ejecuciones del job)
        if (Schema::hasTable('reminder_job_run_logs') && Schema::hasColumn('reminder_job_run_logs', 'whatsapp_wamid')) {
            $logEntry = ReminderJobRunLog::where('whatsapp_wamid', $wamid)->first();
            if ($logEntry) {
                $updates = ['delivery_status' => $state];

                if ($state === 'delivered' && !$logEntry->delivered_at) {
                    $updates['delivered_at'] = $now;
                } elseif ($state === 'read') {
                    if (!$logEntry->delivered_at) {
                        $updates['delivered_at'] = $now;
                    }
                    $updates['read_at'] = $now;
                } elseif ($state === 'failed') {
                    $updates['whatsapp_status'] = 'failed';
                    $updates['whatsapp_error'] = mb_substr((string) $errorDetail, 0, 250);
                }

                $logEntry->update($updates);
            }
        }

        // B. Actualizar Appointment si coincide con el wamid del recordatorio 24h
        if (Schema::hasColumn('appointments', 'reminder_whatsapp_wamid')) {
            $appointment = Appointment::withoutGlobalScopes()
                ->where('reminder_whatsapp_wamid', $wamid)
                ->first();

            if ($appointment && $state === 'failed' && !$appointment->attendance_confirmed_at) {
                $appointment->update([
                    'reminder_whatsapp_status' => 'failed',
                    'reminder_whatsapp_error' => mb_substr((string) $errorDetail, 0, 250),
                ]);
            }
        }

        // C. Actualizar BroadcastRecipient si corresponde a una campaña de difusión
        if (Schema::hasTable('broadcast_recipients') && Schema::hasColumn('broadcast_recipients', 'whatsapp_wamid')) {
            $broadcastRec = BroadcastRecipient::where('whatsapp_wamid', $wamid)->first();
            if ($broadcastRec) {
                $updates = [];
                if ($state === 'delivered') {
                    $updates['status'] = $broadcastRec->status === 'read' ? 'read' : 'delivered';
                    if (!$broadcastRec->delivered_at) {
                        $updates['delivered_at'] = $now;
                    }
                } elseif ($state === 'read') {
                    $updates['status'] = 'read';
                    if (!$broadcastRec->delivered_at) {
                        $updates['delivered_at'] = $now;
                    }
                    $updates['read_at'] = $now;
                } elseif ($state === 'failed') {
                    $updates['status'] = 'failed';
                    $updates['error_message'] = mb_substr((string) $errorDetail, 0, 500);
                }

                if (!empty($updates)) {
                    $broadcastRec->update($updates);
                }
            }
        }
    }

    /**
     * Detecta respuestas afirmativas entrantes para confirmar asistencia automáticamente.
     */
    protected function processIncomingMessage(array $message, string $phoneNumberId, string $tz): void
    {
        $from = preg_replace('/\D/', '', (string) ($message['from'] ?? ''));
        $type = (string) ($message['type'] ?? 'text');
        $text = trim((string) (
            $message['text']['body']
            ?? $message['button']['text']
            ?? $message['interactive']['button_reply']['title']
            ?? "[{$type}]"
        ));

        Log::info("[WhatsApp Meta Webhook] Mensaje entrante de +{$from}: {$text}");

        if ($from === '' || !$this->isAffirmativeConfirmationMessage($text)) {
            return;
        }

        // Construir variantes de búsqueda del teléfono (+57XXXXXXXXXX / XXXXXXXXXX)
        $local10 = strlen($from) > 10 ? substr($from, -10) : $from;
        $phoneCandidates = array_values(array_unique(array_filter([
            $from,
            $local10,
            '57' . $local10,
            '+' . $from,
            '+57' . $local10,
        ])));

        $todayStr = Carbon::today($tz)->toDateString();

        $query = Appointment::withoutGlobalScopes()
            ->where('status', AppointmentStatus::CONFIRMED)
            ->whereDate('appointment_date', '>=', $todayStr)
            ->whereNotNull('reminder_24h_sent_at')
            ->whereNull('attendance_confirmed_at')
            ->whereIn('client_phone', $phoneCandidates);

        // Si el webhook llegó a un Phone Number ID exclusivo de un tenant, restringir a ese tenant
        if ($phoneNumberId !== '') {
            $matchingTenant = Tenant::where('meta_phone_number_id', $phoneNumberId)->first();
            if ($matchingTenant) {
                $query->where('tenant_id', $matchingTenant->id);
            }
        }

        $appointment = $query
            ->orderBy('appointment_date', 'asc')
            ->orderBy('start_time', 'asc')
            ->first();

        if (!$appointment) {
            return;
        }

        $appointment->update([
            'attendance_confirmed_at' => Carbon::now($tz),
            'reminder_whatsapp_status' => 'confirmed',
        ]);

        Log::info("[WhatsApp Meta Webhook] Asistencia confirmada automáticamente por chat para cita #{$appointment->appointment_number} (+{$from}).");
    }

    /**
     * Evalúa con seguridad si un mensaje entrante expresa confirmación clara de asistencia.
     */
    protected function isAffirmativeConfirmationMessage(string $rawText): bool
    {
        $normalized = mb_strtolower(trim($rawText));
        if ($normalized === '' || mb_strlen($normalized) > 120) {
            return false;
        }

        // Nunca confirmar si el mensaje incluye intención negativa, de cancelación o reagendamiento
        if (preg_match('/\b(no|cancelar|cancelo|cancela|reagendar|reagendo|cambiar|cambio|mover|puedo\s+ir\s+no|no\s+puedo)\b/u', $normalized)) {
            return false;
        }

        return (bool) preg_match(
            '/\b(s[ií]|confirmo|confirmado|confirmada|confirmaci[oó]n|asistir[eé]|asisto|all[ií]\s+estar[eé]|ah[ií]\s+estar[eé]|claro\s+que\s+s[ií]|por\s+supuesto|nos\s+vemos)\b/u',
            $normalized
        );
    }

    /**
     * Valida la firma HMAC SHA-256 enviada por Meta (solo si WHATSAPP_APP_SECRET está configurado).
     */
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
