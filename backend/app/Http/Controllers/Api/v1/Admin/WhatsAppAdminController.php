<?php

namespace App\Http\Controllers\Api\v1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Tenant;
use App\Services\WhatsAppNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WhatsAppAdminController extends Controller
{
    /**
     * Resuelve el Tenant activo para la sesión administrativa.
     */
    protected function getTenant(Request $request): ?Tenant
    {
        if (app()->has('active_tenant')) {
            return app('active_tenant');
        }

        if ($request->user() && $request->user()->tenant_id) {
            return Tenant::find($request->user()->tenant_id);
        }

        if ($request->user() && $request->user()->tenant) {
            return $request->user()->tenant;
        }

        return Tenant::where('is_active', true)->first();
    }

    /**
     * Evalúa el estado de conexión del canal según el driver activo.
     */
    protected function checkConnectionInternal(?Tenant $tenant, ?string $driver = null): array
    {
        $service = app(WhatsAppNotificationService::class);
        $resolvedDriver = $driver ?: ($tenant?->whatsapp_driver ?: 'meta');

        if ($resolvedDriver !== 'log') {
            return $service->getMetaAccountStatus($tenant);
        }

        return [
            'connected' => true,
            'state' => 'log',
            'message' => 'Modo Simulación (Log): los mensajes se escriben en storage/logs/laravel.log.',
            'display_phone_number' => 'Simulado',
            'verified_name' => 'Driver Log Local',
            'quality_rating' => 'TESTING',
        ];
    }

    /**
     * Obtener configuración actual del canal de WhatsApp y su estado en vivo.
     */
    public function getSettings(Request $request): JsonResponse
    {
        $tenant = $this->getTenant($request);
        $status = $this->checkConnectionInternal($tenant);
        $flowManager = app(\App\Services\WhatsAppFlowManagerService::class);

        return response()->json([
            'success' => true,
            'data' => [
                'whatsapp_driver' => ($tenant?->whatsapp_driver === 'log') ? 'log' : 'meta',
                'whatsapp_number' => $tenant?->whatsapp_number ?: '',
                'meta_phone_number_id' => $tenant?->meta_phone_number_id ?: '',
                'meta_waba_id' => $tenant?->meta_waba_id ?: '',
                'meta_access_token' => $tenant?->meta_access_token ?: '',
                'meta_verify_token' => $tenant?->meta_verify_token ?: 'nuvex_meta_verify_2026',
                'meta_flow_id' => $tenant?->meta_flow_id ?: '',
                'meta_flow_status' => $tenant?->meta_flow_status ?: '',
                'meta_flow_enabled' => (bool) ($tenant?->meta_flow_enabled ?? true),
                'meta_flow_key_uploaded_at' => $tenant?->meta_flow_key_uploaded_at?->toIso8601String(),
                'has_flow_keys' => ! empty($tenant?->meta_flow_private_key) && ! empty($tenant?->meta_flow_public_key),
                'flow_endpoint_url' => $tenant ? $flowManager->getFlowEndpointUrl($tenant) : url('/api/v1/webhooks/whatsapp/flow'),
                'whatsapp_welcome_message' => $tenant?->whatsapp_welcome_message ?: '',
                'webhook_url' => url('/api/v1/webhooks/whatsapp'),
                'salon_name' => $tenant?->name ?? 'Cita Clave',
                'is_configured' => ! empty($tenant?->meta_phone_number_id) && ! empty($tenant?->meta_access_token),
                'account_status' => $status,
            ],
        ]);
    }

    /**
     * Verifica en vivo la conectividad con Meta Graph API.
     */
    public function checkStatus(Request $request): JsonResponse
    {
        $tenant = $this->getTenant($request);
        $status = $this->checkConnectionInternal($tenant);

        return response()->json([
            'success' => true,
            'account_status' => $status,
        ]);
    }

    /**
     * Actualizar credenciales y configuración del canal de WhatsApp.
     */
    public function updateSettings(Request $request): JsonResponse
    {
        $tenant = $this->getTenant($request);

        if (! $tenant) {
            return response()->json([
                'success' => false,
                'message' => 'No se encontró un salón activo para guardar la configuración.',
            ], 404);
        }

        $validated = $request->validate([
            'whatsapp_driver' => 'required|in:meta,log',
            'whatsapp_number' => 'nullable|string|max:50',
            'meta_phone_number_id' => 'nullable|string|max:100',
            'meta_waba_id' => 'nullable|string|max:100',
            'meta_access_token' => 'nullable|string',
            'meta_verify_token' => 'nullable|string|max:100',
            'meta_flow_id' => 'nullable|string|max:100',
            'meta_flow_enabled' => 'nullable|boolean',
            'whatsapp_welcome_message' => 'nullable|string|max:1000',
        ]);

        $updateData = [
            'whatsapp_driver' => $validated['whatsapp_driver'],
            'whatsapp_number' => trim((string) ($validated['whatsapp_number'] ?? '')),
            'meta_phone_number_id' => trim((string) ($validated['meta_phone_number_id'] ?? '')),
            'meta_waba_id' => trim((string) ($validated['meta_waba_id'] ?? '')),
            'meta_access_token' => trim((string) ($validated['meta_access_token'] ?? '')),
            'meta_verify_token' => trim((string) ($validated['meta_verify_token'] ?? '')) ?: 'nuvex_meta_verify_2026',
        ];

        if (array_key_exists('meta_flow_id', $validated)) {
            $updateData['meta_flow_id'] = trim((string) ($validated['meta_flow_id'] ?? '')) ?: null;
        }
        if (array_key_exists('meta_flow_enabled', $validated)) {
            $updateData['meta_flow_enabled'] = (bool) $validated['meta_flow_enabled'];
        }
        if (array_key_exists('whatsapp_welcome_message', $validated)) {
            $updateData['whatsapp_welcome_message'] = trim((string) ($validated['whatsapp_welcome_message'] ?? '')) ?: null;
        }

        $tenant->update($updateData);

        $status = $this->checkConnectionInternal($tenant, $validated['whatsapp_driver']);
        $flowManager = app(\App\Services\WhatsAppFlowManagerService::class);

        return response()->json([
            'success' => true,
            'message' => 'Configuración de WhatsApp guardada exitosamente.',
            'data' => [
                'whatsapp_driver' => $tenant->whatsapp_driver,
                'whatsapp_number' => $tenant->whatsapp_number,
                'meta_phone_number_id' => $tenant->meta_phone_number_id,
                'meta_waba_id' => $tenant->meta_waba_id,
                'meta_access_token' => $tenant->meta_access_token,
                'meta_verify_token' => $tenant->meta_verify_token,
                'meta_flow_id' => $tenant->meta_flow_id ?: '',
                'meta_flow_status' => $tenant->meta_flow_status ?: '',
                'meta_flow_enabled' => (bool) $tenant->meta_flow_enabled,
                'meta_flow_key_uploaded_at' => $tenant->meta_flow_key_uploaded_at?->toIso8601String(),
                'has_flow_keys' => ! empty($tenant->meta_flow_private_key) && ! empty($tenant->meta_flow_public_key),
                'flow_endpoint_url' => $flowManager->getFlowEndpointUrl($tenant),
                'whatsapp_welcome_message' => $tenant->whatsapp_welcome_message ?: '',
                'webhook_url' => url('/api/v1/webhooks/whatsapp'),
                'is_configured' => ! empty($tenant->meta_phone_number_id) && ! empty($tenant->meta_access_token),
                'account_status' => $status,
            ],
        ]);
    }

    /**
     * Registra y activa el número en Meta WhatsApp Cloud API con un PIN de 6 dígitos.
     * Resuelve el error de Meta (#133010): Account not registered.
     */
    public function registerPin(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'meta_pin' => ['required', 'string', 'regex:/^\d{6}$/'],
            'meta_phone_number_id' => 'nullable|string',
            'meta_access_token' => 'nullable|string',
        ], [
            'meta_pin.required' => 'Ingresa un PIN de 6 dígitos numéricos.',
            'meta_pin.regex' => 'El PIN debe contener exactamente 6 dígitos numéricos (ej: 123456).',
        ]);

        $tenant = $this->getTenant($request);
        if ($tenant) {
            if (! empty($validated['meta_phone_number_id'])) {
                $tenant->meta_phone_number_id = trim($validated['meta_phone_number_id']);
            }
            if (! empty($validated['meta_access_token'])) {
                $tenant->meta_access_token = trim($validated['meta_access_token']);
            }
            $tenant->whatsapp_driver = 'meta';
            $tenant->save();
        }

        $service = app(WhatsAppNotificationService::class);
        $res = $service->registerMetaPhoneNumber(trim($validated['meta_pin']), $tenant);
        $status = $this->checkConnectionInternal($tenant, 'meta');

        return response()->json([
            'success' => (bool) ($res['success'] ?? false),
            'message' => $res['message'] ?? 'Respuesta de registro de Meta recibida.',
            'data' => $res,
            'account_status' => $status,
        ], ($res['success'] ?? false) ? 200 : 422);
    }

    /**
     * Consulta las plantillas registradas en la WABA de Meta.
     */
    public function syncTemplates(Request $request): JsonResponse
    {
        $tenant = $this->getTenant($request);
        $service = app(WhatsAppNotificationService::class);
        $res = $service->getMetaTemplates($tenant);

        return response()->json([
            'success' => (bool) ($res['success'] ?? false),
            'message' => $res['message'] ?? null,
            'templates' => $res['templates'] ?? [],
        ], ($res['success'] ?? false) ? 200 : 422);
    }

    /**
     * Consulta el catálogo de plantillas oficiales con su estado en vivo en Meta.
     */
    public function templatesCatalog(Request $request): JsonResponse
    {
        $tenant = $this->getTenant($request);
        $service = app(WhatsAppNotificationService::class);
        $res = $service->getOfficialTemplatesCatalog($tenant);

        return response()->json($res);
    }

    /**
     * Crea una o todas las plantillas oficiales en Meta Cloud API en 1 solo clic.
     */
    public function createTemplate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'template_key' => 'nullable|string|max:100',
            'create_all' => 'nullable|boolean',
        ]);

        $tenant = $this->getTenant($request);
        $service = app(WhatsAppNotificationService::class);

        if (! empty($validated['create_all'])) {
            $result = $service->createAllOfficialTemplates($tenant);
            $catalog = $service->getOfficialTemplatesCatalog($tenant);

            return response()->json([
                'success' => $result['success'],
                'message' => $result['message'],
                'data' => $result,
                'catalog' => $catalog['templates'] ?? [],
            ], $result['success'] ? 200 : 207);
        }

        $templateKey = $validated['template_key'] ?? '';
        if (empty($templateKey)) {
            return response()->json([
                'success' => false,
                'message' => 'Especifica el identificador de la plantilla (template_key) o activa create_all.',
            ], 422);
        }

        $result = $service->createOfficialTemplate($templateKey, $tenant);
        $catalog = $service->getOfficialTemplatesCatalog($tenant);

        return response()->json([
            'success' => $result['success'] ?? false,
            'message' => $result['message'] ?? 'Plantilla procesada en Meta.',
            'data' => $result,
            'catalog' => $catalog['templates'] ?? [],
        ], ($result['success'] ?? false) ? 200 : 422);
    }

    /**
     * Actualiza y personaliza el cuerpo y variables de una plantilla oficial para el Tenant.
     */
    public function updateTemplate(Request $request, string $key): JsonResponse
    {
        $validated = $request->validate([
            'body' => 'required|string|max:1024',
            'samples' => 'nullable|array',
            'samples.*' => 'nullable|string|max:100',
            'variable_keys' => 'nullable|array',
            'sync_to_meta' => 'nullable|boolean',
        ]);

        $tenant = $this->getTenant($request);
        $service = app(WhatsAppNotificationService::class);

        $result = $service->saveTenantCustomTemplate($key, $validated, $tenant);
        $catalog = $service->getOfficialTemplatesCatalog($tenant);

        return response()->json([
            'success' => $result['success'] ?? false,
            'message' => $result['message'] ?? 'Plantilla actualizada correctamente.',
            'data' => $result,
            'catalog' => $catalog['templates'] ?? [],
        ], ($result['success'] ?? false) ? 200 : 422);
    }

    /**
     * Restablece una plantilla oficial a su versión por defecto del sistema.
     */
    public function resetTemplate(Request $request, string $key): JsonResponse
    {
        $tenant = $this->getTenant($request);
        $service = app(WhatsAppNotificationService::class);

        $result = $service->resetTenantCustomTemplate($key, $tenant);
        $catalog = $service->getOfficialTemplatesCatalog($tenant);

        return response()->json([
            'success' => $result['success'] ?? false,
            'message' => $result['message'] ?? 'Plantilla restablecida a la oficial.',
            'data' => $result,
            'catalog' => $catalog['templates'] ?? [],
        ]);
    }

    /**
     * Enviar mensaje de prueba para verificar conectividad con WhatsApp.
     * Soporta modo plantilla (Meta) y texto libre (ventana 24h / Log).
     */
    public function sendTest(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'phone' => 'required|string|min:7|max:35',
            'test_mode' => 'nullable|string|in:template,text',
            'template_name' => 'nullable|string|max:100',
            'template_lang' => 'nullable|string|max:20',
            'message' => 'nullable|string|max:1000',
        ]);

        $tenant = $this->getTenant($request);
        $service = app(WhatsAppNotificationService::class);

        $destClean = $service->sanitizePhoneNumber($validated['phone']);
        $businessPhoneClean = $service->sanitizePhoneNumber((string) ($tenant?->whatsapp_number ?: config('whatsapp.admin_phone', '')));

        // Validación anti auto-envío (Meta Error #100)
        if (! empty($businessPhoneClean) && $destClean === $businessPhoneClean) {
            return response()->json([
                'success' => false,
                'error_code' => 100,
                'has_pin_error' => false,
                'message' => "Meta API Error (#100): El teléfono destinatario (+{$destClean}) es el mismo número registrado como WhatsApp Business de tu salón. Meta no permite que una cuenta comercial se envíe mensajes a sí misma. Por favor ingresa un número de celular diferente (por ejemplo, tu móvil personal).",
            ], 422);
        }

        $driver = $tenant?->whatsapp_driver ?: 'meta';
        $testMode = $validated['test_mode'] ?? 'template';

        if ($driver === 'meta' && $testMode === 'template') {
            $tpl = trim($validated['template_name'] ?? '') ?: 'reserva_confirmada';

            if ($tpl === 'hello_world') {
                return response()->json([
                    'success' => false,
                    'error_code' => 131058,
                    'has_pin_error' => false,
                    'message' => "Meta API Error (#131058): La plantilla 'hello_world' solo está permitida por Meta en números públicos de prueba (sandbox). Al estar usando un número real o Phone Number ID de producción, Meta bloquea 'hello_world'. Debes seleccionar una plantilla propia aprobada en tu WhatsApp Manager (ej: 'reserva_confirmada', 'cita_recibida', 'recordatorio_cita_24h') con idioma 'es_CO' o 'es'.",
                ], 422);
            }

            if (in_array($tpl, ['reserva_confirma', 'eserva_confirmada', 'reserva_confirmad']) || str_starts_with($tpl, 'reserva_confirm')) {
                $tpl = 'reserva_confirmada';
            }

            $lang = trim($validated['template_lang'] ?? '') ?: 'es_CO';
            if ($lang === 'es_ES') {
                $lang = 'es_CO';
            }

            $sampleAppt = Appointment::with('service')->latest()->first();
            $apptNum = $sampleAppt?->appointment_number ?? 'PA-261013-MSO7';
            $clientName = $sampleAppt?->client_name ?? 'Cliente Prueba';
            $serviceName = $sampleAppt?->service?->name ?? 'Servicio Belleza';
            $dateStr = now()->addDay()->format('d/m/Y') . ' a las 10:00 AM';
            $confirmUrl = url("/reserva/confirmacion/{$apptNum}");
            $salonName = $tenant?->name ?? 'Cita Clave';
            $tomorrowDate = now()->addDay()->format('d/m/Y');

            if ($tpl === 'jaspers_market_order_confirmation_v1') {
                $paramVariants = [
                    [
                        $clientName,
                        "#{$apptNum} ({$serviceName})",
                        "{$dateStr} - Confirma tu asistencia en: {$confirmUrl}",
                    ],
                ];
                $langsToTry = [$lang, 'en_US'];
            } elseif ($tpl === 'cita_pendiente_confirmacion') {
                $confirmationToken = $sampleAppt?->generateSecurityToken() ?? 'test-token';
                $confirmationUrl = url("/reserva/confirmar/{$apptNum}?token={$confirmationToken}");
                $dateOnly = now()->addDay()->locale('es')->isoFormat('dddd D [de] MMMM');
                $location = ($tenant?->name ?? 'Cita Clave') . ' (' . ($tenant?->city ?? 'Bogotá') . ')';
                $paramVariants = [[
                    $clientName,
                    $serviceName,
                    $dateOnly,
                    '10:00',
                    $location,
                    $confirmationUrl,
                ]];
                $langsToTry = array_values(array_unique([$lang, 'es_CO', 'es']));
            } elseif (in_array($tpl, ['confirmacion_cita', 'reserva_confirmada', 'confirmacion_cita_salon', 'recordatorio_cita_24h', 'cita_recibida', 'cita_confirmada_abono'])) {
                if ($lang === 'en_US') {
                    $lang = 'es_CO';
                }
                $paramVariants = [
                    [$clientName, $apptNum, $serviceName, $dateStr, $confirmUrl],
                    [$clientName, $salonName, $tomorrowDate, '10:00 AM'],
                    [$clientName, $serviceName, $dateStr, $confirmUrl],
                    [$clientName, $serviceName, $dateStr],
                    [$clientName, $dateStr],
                    [$clientName],
                    [],
                ];
                $langsToTry = array_values(array_unique([$lang, 'es_CO', 'es']));
            } else {
                $paramVariants = [
                    [$clientName, $apptNum, $serviceName, $dateStr, $confirmUrl],
                    [$clientName, $salonName, $tomorrowDate, '10:00 AM'],
                    [],
                ];
                $langsToTry = [$lang];
            }

            $result = ['success' => false, 'message' => ''];
            $firstLangResult = null;

            foreach ($langsToTry as $tryLang) {
                foreach ($paramVariants as $variant) {
                    $attempt = $service->sendTemplateViaMetaWithDetails(
                        phone: $validated['phone'],
                        templateName: $tpl,
                        bodyParameters: $variant,
                        languageCode: $tryLang,
                        tenant: $tenant,
                        buttonParameters: $tpl === 'cita_pendiente_confirmacion' ? [] : [$apptNum]
                    );

                    if ($firstLangResult === null) {
                        $firstLangResult = $attempt;
                    }

                    if ($attempt['success'] ?? false) {
                        $varCount = count($variant);
                        $attempt['message'] .= " (Variables adaptadas automáticamente: {$varCount}).";
                        $result = $attempt;
                        break 2;
                    }

                    $result = $attempt;

                    if ((int) ($attempt['error_code'] ?? 0) !== 100) {
                        break;
                    }
                }
            }

            if (! ($result['success'] ?? false) && $lang === 'es_CO' && $firstLangResult) {
                $result = $firstLangResult;
            }

            // Respaldo jaspers si la plantilla sigue en revisión
            if (! ($result['success'] ?? false) && in_array((int) ($result['error_code'] ?? 0), [132000, 132001]) && $tpl !== 'jaspers_market_order_confirmation_v1') {
                $fallbackRes = $service->sendTemplateViaMetaWithDetails(
                    phone: $validated['phone'],
                    templateName: 'jaspers_market_order_confirmation_v1',
                    bodyParameters: [
                        $clientName,
                        "#{$apptNum} ({$serviceName})",
                        "{$dateStr} - Confirma tu asistencia en: {$confirmUrl}",
                    ],
                    languageCode: 'en_US',
                    tenant: $tenant
                );

                if ($fallbackRes['success'] ?? false) {
                    $result = [
                        'success' => true,
                        'message' => "Aviso: La plantilla '{$tpl}' (es_CO) sigue «En revisión» en Meta. Te enviamos el mensaje de respaldo con el link de confirmación usando la plantilla preaprobada (ID: {$fallbackRes['wamid']}).",
                    ];
                }
            }
        } else {
            $msg = trim($validated['message'] ?? '') ?: (
                "Prueba de conexión exitosa desde Cita Clave.\n"
                . 'Salón: ' . ($tenant?->name ?? 'Cita Clave') . "\n"
                . 'Proveedor: ' . strtoupper($driver) . "\n"
                . 'Fecha y hora: ' . now()->format('d/m/Y H:i:s')
            );

            $result = $service->sendTextMessageWithDetails(
                phone: $validated['phone'],
                message: $msg,
                tenant: $tenant
            );
        }

        $isSuccess = (bool) ($result['success'] ?? false);
        $rawMsg = $result['message'] ?? 'Sin respuesta del servicio';
        $hasPinError = str_contains($rawMsg, '133010');
        $status = $this->checkConnectionInternal($tenant, $driver);

        return response()->json([
            'success' => $isSuccess,
            'message' => $rawMsg,
            'error_code' => $result['error_code'] ?? null,
            'has_pin_error' => $hasPinError,
            'account_status' => $status,
        ], $isSuccess ? 200 : 422);
    }

    /**
     * Consulta los registros recientes de eventos y errores de WhatsApp en el sistema.
     */
    public function getLogs(Request $request): JsonResponse
    {
        $logPath = storage_path('logs/laravel.log');
        if (! file_exists($logPath)) {
            return response()->json([
                'success' => true,
                'data' => [],
                'message' => 'No hay registros de log generados aún.',
            ]);
        }

        $lines = @file($logPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $lines = array_slice($lines, -1500);
        $matched = [];

        foreach ($lines as $line) {
            if (stripos($line, 'whatsapp') !== false || stripos($line, 'meta') !== false) {
                $matched[] = $line;
            }
        }

        $recent = array_slice($matched, -100);

        return response()->json([
            'success' => true,
            'total' => count($recent),
            'data' => array_reverse($recent),
        ]);
    }

    /**
     * Genera llaves RSA-2048, sube la llave pública a Meta y crea/publica el WhatsApp Flow de agendamiento.
     */
    public function provisionFlow(Request $request): JsonResponse
    {
        $tenant = $this->getTenant($request);
        if (! $tenant) {
            return response()->json([
                'success' => false,
                'message' => 'No se encontró un salón activo.',
            ], 404);
        }

        $tenant->refresh();

        $validated = $request->validate([
            'publish' => 'nullable|boolean',
            'force_new' => 'nullable|boolean',
        ]);

        $flowManager = app(\App\Services\WhatsAppFlowManagerService::class);
        $res = $flowManager->provisionAndPublishFlow(
            tenant: $tenant,
            publish: (bool) ($validated['publish'] ?? true),
            forceNewFlow: (bool) ($validated['force_new'] ?? false)
        );

        $tenant->refresh();

        return response()->json([
            'success' => (bool) ($res['success'] ?? false),
            'message' => $res['message'] ?? 'Operación completada.',
            'data' => [
                'meta_flow_id' => $tenant->meta_flow_id ?: '',
                'meta_flow_status' => $tenant->meta_flow_status ?: '',
                'meta_flow_enabled' => (bool) $tenant->meta_flow_enabled,
                'meta_flow_key_uploaded_at' => $tenant->meta_flow_key_uploaded_at?->toIso8601String(),
                'has_flow_keys' => ! empty($tenant->meta_flow_private_key) && ! empty($tenant->meta_flow_public_key),
                'flow_endpoint_url' => $flowManager->getFlowEndpointUrl($tenant),
            ],
        ], ($res['success'] ?? false) ? 200 : 422);
    }

    /**
     * Envía un mensaje de prueba con el botón del WhatsApp Flow al celular especificado.
     */
    public function sendTestFlow(Request $request): JsonResponse
    {
        $tenant = $this->getTenant($request);
        if (! $tenant) {
            return response()->json([
                'success' => false,
                'message' => 'No se encontró un salón activo.',
            ], 404);
        }

        $tenant->refresh();

        $validated = $request->validate([
            'phone' => 'required|string|max:30',
        ]);

        if (empty($tenant->meta_flow_id)) {
            return response()->json([
                'success' => false,
                'message' => 'Primero debes configurar y publicar el WhatsApp Flow en Meta.',
            ], 422);
        }

        $service = app(WhatsAppNotificationService::class);
        $crypto = app(\App\Services\WhatsAppFlowCryptoService::class);
        $sanitizedPhone = $service->sanitizePhoneNumber($validated['phone']);
        $flowToken = $crypto->buildFlowToken($tenant->id, $sanitizedPhone, ['test' => true]);

        $res = $service->sendFlowMessageViaMeta(
            phone: $sanitizedPhone,
            flowId: $tenant->meta_flow_id,
            flowToken: $flowToken,
            ctaText: (string) config('whatsapp.meta.flows.cta_label', 'Agendar Cita'),
            body: "🧪 *Prueba de WhatsApp Flow — {$tenant->name}*\n\nToca el botón para probar el formulario nativo de agendamiento en vivo:",
            tenant: $tenant,
            header: $tenant->name ?: 'Cita Clave',
            footer: 'Modo prueba interactivo',
            mode: strtolower((string) $tenant->meta_flow_status) === 'published' ? 'published' : 'draft'
        );

        return response()->json([
            'success' => (bool) ($res['success'] ?? false),
            'message' => $res['message'] ?? 'Sin respuesta del servicio.',
            'error_code' => $res['error_code'] ?? null,
        ], ($res['success'] ?? false) ? 200 : 422);
    }
}
