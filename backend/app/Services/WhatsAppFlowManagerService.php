<?php

namespace App\Services;

use App\Models\Tenant;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Gestiona la definición JSON, registro de llave RSA pública y publicación
 * del WhatsApp Flow de agendamiento en Meta Graph API por cada salón (Tenant).
 */
class WhatsAppFlowManagerService
{
    public function __construct(
        protected WhatsAppFlowCryptoService $cryptoService,
        protected WhatsAppNotificationService $whatsAppService
    ) {}

    /**
     * Retorna la URL pública del endpoint dinámico del Flow para el salón.
     */
    public function getFlowEndpointUrl(Tenant $tenant): string
    {
        $slug = $tenant->slug ?: 'default';
        return url("/api/v1/webhooks/whatsapp/flow/{$slug}");
    }

    /**
     * Genera la definición oficial del WhatsApp Flow de Agendamiento (JSON v5.0 / Data API v3.0).
     */
    public function buildBookingFlowDefinition(Tenant $tenant): array
    {
        $flowVersion = (string) config('whatsapp.meta.flows.flow_version', '5.0');
        $dataApiVersion = (string) config('whatsapp.meta.flows.data_api_version', '3.0');
        $salonName = $tenant->display_name ?: $tenant->name ?: 'Cita Clave';

        return [
            'version' => $flowVersion,
            'data_api_version' => $dataApiVersion,
            'routing_model' => [
                'SELECT_SERVICE' => ['SELECT_TIME'],
                'SELECT_TIME' => ['SUMMARY'],
                'SUMMARY' => [],
            ],
            'screens' => [
                [
                    'id' => 'SELECT_SERVICE',
                    'title' => "Agendar en {$salonName}",
                    'data' => [
                        'welcome_caption' => [
                            'type' => 'string',
                            '__example__' => 'Elige tu servicio y la fecha que prefieras.',
                        ],
                        'services' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'id' => ['type' => 'string'],
                                    'title' => ['type' => 'string'],
                                    'description' => ['type' => 'string'],
                                ],
                            ],
                            '__example__' => [
                                ['id' => '1', 'title' => 'Manicure Semipermanente', 'description' => '60 min • $60.000'],
                            ],
                        ],
                        'dates' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'id' => ['type' => 'string'],
                                    'title' => ['type' => 'string'],
                                ],
                            ],
                            '__example__' => [
                                ['id' => '2026-12-16', 'title' => 'Miércoles 16 Dic'],
                            ],
                        ],
                        'selected_service' => [
                            'type' => 'string',
                            '__example__' => '',
                        ],
                        'error_message' => [
                            'type' => 'string',
                            '__example__' => '',
                        ],
                    ],
                    'layout' => [
                        'type' => 'SingleColumnLayout',
                        'children' => [
                            [
                                'type' => 'TextBody',
                                'text' => '${data.welcome_caption}',
                            ],
                            [
                                'type' => 'Dropdown',
                                'name' => 'service_id',
                                'label' => 'Servicio',
                                'required' => true,
                                'data-source' => '${data.services}',
                                'on-select-action' => [
                                    'name' => 'data_exchange',
                                    'payload' => [
                                        'trigger' => 'service_selected',
                                        'service_id' => '${form.service_id}',
                                    ],
                                ],
                            ],
                            [
                                'type' => 'Dropdown',
                                'name' => 'date',
                                'label' => 'Fecha disponible',
                                'required' => true,
                                'data-source' => '${data.dates}',
                            ],
                            [
                                'type' => 'TextCaption',
                                'text' => '${data.error_message}',
                            ],
                            [
                                'type' => 'Footer',
                                'label' => 'Ver Horarios',
                                'on-click-action' => [
                                    'name' => 'data_exchange',
                                    'payload' => [
                                        'trigger' => 'load_slots',
                                        'service_id' => '${form.service_id}',
                                        'date' => '${form.date}',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
                [
                    'id' => 'SELECT_TIME',
                    'title' => 'Elige Horario y Datos',
                    'data' => [
                        'service_id' => ['type' => 'string', '__example__' => '1'],
                        'service_label' => ['type' => 'string', '__example__' => 'Manicure Semipermanente'],
                        'date' => ['type' => 'string', '__example__' => '2026-12-16'],
                        'date_label' => ['type' => 'string', '__example__' => 'Miércoles 16 de diciembre'],
                        'slots' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'id' => ['type' => 'string'],
                                    'title' => ['type' => 'string'],
                                ],
                            ],
                            '__example__' => [
                                ['id' => '09:00', 'title' => '09:00 AM'],
                            ],
                        ],
                        'client_name' => ['type' => 'string', '__example__' => ''],
                        'client_email' => ['type' => 'string', '__example__' => ''],
                        'error_message' => ['type' => 'string', '__example__' => ''],
                    ],
                    'layout' => [
                        'type' => 'SingleColumnLayout',
                        'children' => [
                            [
                                'type' => 'TextSubheading',
                                'text' => '${data.service_label}',
                            ],
                            [
                                'type' => 'TextCaption',
                                'text' => '${data.date_label}',
                            ],
                            [
                                'type' => 'Dropdown',
                                'name' => 'start_time',
                                'label' => 'Hora disponible',
                                'required' => true,
                                'data-source' => '${data.slots}',
                            ],
                            [
                                'type' => 'TextInput',
                                'name' => 'client_name',
                                'label' => 'Tu nombre completo',
                                'input-type' => 'text',
                                'required' => true,
                                'init-value' => '${data.client_name}',
                            ],
                            [
                                'type' => 'TextInput',
                                'name' => 'client_email',
                                'label' => 'Correo electrónico (opcional)',
                                'input-type' => 'email',
                                'required' => false,
                                'init-value' => '${data.client_email}',
                            ],
                            [
                                'type' => 'TextArea',
                                'name' => 'client_notes',
                                'label' => 'Notas o diseño deseado (opcional)',
                                'required' => false,
                            ],
                            [
                                'type' => 'TextCaption',
                                'text' => '${data.error_message}',
                            ],
                            [
                                'type' => 'Footer',
                                'label' => 'Revisar Reserva',
                                'on-click-action' => [
                                    'name' => 'data_exchange',
                                    'payload' => [
                                        'trigger' => 'review_booking',
                                        'service_id' => '${data.service_id}',
                                        'date' => '${data.date}',
                                        'start_time' => '${form.start_time}',
                                        'client_name' => '${form.client_name}',
                                        'client_email' => '${form.client_email}',
                                        'client_notes' => '${form.client_notes}',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
                [
                    'id' => 'SUMMARY',
                    'title' => 'Confirma tu Reserva',
                    'terminal' => true,
                    'data' => [
                        'service_id' => ['type' => 'string', '__example__' => '1'],
                        'date' => ['type' => 'string', '__example__' => '2026-12-16'],
                        'start_time' => ['type' => 'string', '__example__' => '09:00'],
                        'client_name' => ['type' => 'string', '__example__' => 'Laura Gómez'],
                        'client_email' => ['type' => 'string', '__example__' => ''],
                        'client_notes' => ['type' => 'string', '__example__' => ''],
                        'summary_text' => ['type' => 'string', '__example__' => 'Resumen de cita'],
                        'payment_note' => ['type' => 'string', '__example__' => 'Pago en salón'],
                        'error_message' => ['type' => 'string', '__example__' => ''],
                    ],
                    'layout' => [
                        'type' => 'SingleColumnLayout',
                        'children' => [
                            [
                                'type' => 'TextBody',
                                'text' => '${data.summary_text}',
                            ],
                            [
                                'type' => 'TextCaption',
                                'text' => '${data.payment_note}',
                            ],
                            [
                                'type' => 'TextCaption',
                                'text' => '${data.error_message}',
                            ],
                            [
                                'type' => 'Footer',
                                'label' => 'Confirmar Reserva',
                                'on-click-action' => [
                                    'name' => 'data_exchange',
                                    'payload' => [
                                        'trigger' => 'confirm_booking',
                                        'service_id' => '${data.service_id}',
                                        'date' => '${data.date}',
                                        'start_time' => '${data.start_time}',
                                        'client_name' => '${data.client_name}',
                                        'client_email' => '${data.client_email}',
                                        'client_notes' => '${data.client_notes}',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * Genera (si no existe) el par RSA-2048 del salón y sube la llave pública a Meta Cloud API.
     */
    public function uploadPublicKeyToMeta(Tenant $tenant, bool $regenerate = false): array
    {
        if ($regenerate || empty($tenant->meta_flow_private_key) || empty($tenant->meta_flow_public_key)) {
            $pair = $this->cryptoService->generateKeyPair();
            $tenant->meta_flow_private_key = $pair['private_key'];
            $tenant->meta_flow_public_key = $pair['public_key'];
            $tenant->save();
        }

        $creds = $this->whatsAppService->resolveMetaCredentials(null, $tenant);
        if (empty($creds['phone_number_id']) || empty($creds['access_token'])) {
            return [
                'success' => false,
                'message' => 'Faltan Phone Number ID o Access Token de Meta Cloud API.',
            ];
        }

        $endpoint = "{$creds['api_url']}/{$creds['phone_number_id']}/whatsapp_business_encryption";

        try {
            $response = Http::acceptJson()
                ->withToken($creds['access_token'])
                ->timeout(15)
                ->withOptions(['ip_resolve' => 'v4', 'connect_timeout' => 8])
                ->asForm()
                ->post($endpoint, [
                    'business_public_key' => trim((string) $tenant->meta_flow_public_key),
                ]);

            $json = $response->json() ?? [];
            if ($response->successful() && ($json['success'] ?? true)) {
                $tenant->update(['meta_flow_key_uploaded_at' => now()]);
                Log::info("[WhatsApp Flow] Llave pública RSA registrada en Meta para tenant #{$tenant->id} ({$tenant->slug}).");

                return [
                    'success' => true,
                    'message' => 'Llave pública RSA registrada correctamente en Meta.',
                    'data' => $json,
                ];
            }

            $errMsg = $json['error']['error_user_msg'] ?? $json['error']['message'] ?? "HTTP {$response->status()}";
            Log::warning("[WhatsApp Flow] Error registrando llave pública para tenant #{$tenant->id}: {$errMsg}");

            return [
                'success' => false,
                'message' => "Error de Meta al registrar llave pública: {$errMsg}",
                'data' => $json,
            ];
        } catch (\Throwable $e) {
            Log::error("[WhatsApp Flow] Excepción subiendo llave pública: " . $e->getMessage());

            return [
                'success' => false,
                'message' => 'Excepción de red al subir llave pública a Meta: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Orquesta en 1 clic:
     * 1) Sube la llave pública RSA a Meta.
     * 2) Crea (o reutiliza) el Flow en la WABA del salón con endpoint_uri dinámico.
     * 3) Sube el JSON de pantallas de agendamiento.
     * 4) Publica el Flow si $publish = true.
     */
    public function provisionAndPublishFlow(Tenant $tenant, bool $publish = true, bool $forceNewFlow = false): array
    {
        $creds = $this->whatsAppService->resolveMetaCredentials(null, $tenant);
        if (empty($creds['waba_id']) || empty($creds['phone_number_id']) || empty($creds['access_token'])) {
            return [
                'success' => false,
                'message' => 'Debes configurar Phone Number ID, WABA ID y Access Token de Meta antes de aprovisionar el WhatsApp Flow.',
            ];
        }

        // 1. Subir llave pública RSA (o asegurar que ya existe)
        if (empty($tenant->meta_flow_key_uploaded_at) || empty($tenant->meta_flow_private_key)) {
            $keyRes = $this->uploadPublicKeyToMeta($tenant);
            if (! ($keyRes['success'] ?? false)) {
                return $keyRes;
            }
        }

        $apiUrl = $creds['api_url'];
        $token = $creds['access_token'];
        $endpointUri = $this->getFlowEndpointUrl($tenant);
        $flowId = $forceNewFlow ? null : $tenant->meta_flow_id;

        // 2. Crear Flow si no existe o si ya estaba publicado y se desea una nueva versión
        if (empty($flowId) || strtoupper((string) $tenant->meta_flow_status) === 'PUBLISHED') {
            $flowName = 'citaclave_agendamiento_' . preg_replace('/[^a-z0-9_]/i', '_', (string) $tenant->slug) . '_' . now()->format('Ymd_His');

            try {
                $createResp = Http::acceptJson()
                    ->withToken($token)
                    ->timeout(15)
                    ->withOptions(['ip_resolve' => 'v4', 'connect_timeout' => 8])
                    ->post("{$apiUrl}/{$creds['waba_id']}/flows", [
                        'name' => mb_substr($flowName, 0, 100),
                        'categories' => ['APPOINTMENT_BOOKING'],
                        'endpoint_uri' => $endpointUri,
                    ]);

                $createJson = $createResp->json() ?? [];
                if (! $createResp->successful() || empty($createJson['id'])) {
                    $errMsg = $createJson['error']['error_user_msg'] ?? $createJson['error']['message'] ?? "HTTP {$createResp->status()}";
                    return [
                        'success' => false,
                        'message' => "Error creando Flow en Meta: {$errMsg}",
                        'data' => $createJson,
                    ];
                }

                $flowId = (string) $createJson['id'];
            } catch (\Throwable $e) {
                return [
                    'success' => false,
                    'message' => 'Excepción de red al crear Flow en Meta: ' . $e->getMessage(),
                ];
            }
        }

        // 3. Subir JSON del Flow
        $flowJson = json_encode($this->buildBookingFlowDefinition($tenant), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        try {
            $assetResp = Http::acceptJson()
                ->withToken($token)
                ->timeout(20)
                ->withOptions(['ip_resolve' => 'v4', 'connect_timeout' => 8])
                ->attach('file', $flowJson, 'flow.json', ['Content-Type' => 'application/json'])
                ->post("{$apiUrl}/{$flowId}/assets", [
                    'name' => 'flow.json',
                    'asset_type' => 'FLOW_JSON',
                ]);

            $assetJson = $assetResp->json() ?? [];
            $validationErrors = $assetJson['validation_errors'] ?? [];

            if (! $assetResp->successful() || ! empty($validationErrors)) {
                $errDetail = ! empty($validationErrors)
                    ? json_encode($validationErrors, JSON_UNESCAPED_UNICODE)
                    : ($assetJson['error']['error_user_msg'] ?? $assetJson['error']['message'] ?? "HTTP {$assetResp->status()}");

                $tenant->update([
                    'meta_flow_id' => $flowId,
                    'meta_flow_status' => 'DRAFT',
                ]);

                return [
                    'success' => false,
                    'message' => "Error validando JSON del Flow en Meta: {$errDetail}",
                    'flow_id' => $flowId,
                    'data' => $assetJson,
                ];
            }
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => 'Excepción subiendo flow.json a Meta: ' . $e->getMessage(),
                'flow_id' => $flowId,
            ];
        }

        // 4. Publicar Flow en producción si se solicitó
        $finalStatus = 'DRAFT';
        if ($publish) {
            try {
                $pubResp = Http::acceptJson()
                    ->withToken($token)
                    ->timeout(15)
                    ->withOptions(['ip_resolve' => 'v4', 'connect_timeout' => 8])
                    ->post("{$apiUrl}/{$flowId}/publish");

                $pubJson = $pubResp->json() ?? [];
                if ($pubResp->successful() && ($pubJson['success'] ?? true)) {
                    $finalStatus = 'PUBLISHED';
                } else {
                    $errMsg = $pubJson['error']['error_user_msg'] ?? $pubJson['error']['message'] ?? "HTTP {$pubResp->status()}";
                    $tenant->update([
                        'meta_flow_id' => $flowId,
                        'meta_flow_status' => 'DRAFT',
                    ]);

                    return [
                        'success' => false,
                        'message' => "Flow creado en borrador (ID: {$flowId}), pero falló la publicación: {$errMsg}",
                        'flow_id' => $flowId,
                        'flow_status' => 'DRAFT',
                        'data' => $pubJson,
                    ];
                }
            } catch (\Throwable $e) {
                $tenant->update([
                    'meta_flow_id' => $flowId,
                    'meta_flow_status' => 'DRAFT',
                ]);

                return [
                    'success' => false,
                    'message' => "Flow creado en borrador (ID: {$flowId}), pero ocurrió error de red al publicar: " . $e->getMessage(),
                    'flow_id' => $flowId,
                    'flow_status' => 'DRAFT',
                ];
            }
        }

        $tenant->update([
            'meta_flow_id' => $flowId,
            'meta_flow_status' => $finalStatus,
            'meta_flow_enabled' => true,
        ]);

        Log::info("[WhatsApp Flow] Flow {$flowId} ({$finalStatus}) configurado para tenant #{$tenant->id} ({$tenant->slug}).");

        return [
            'success' => true,
            'message' => $finalStatus === 'PUBLISHED'
                ? "WhatsApp Flow publicado y listo para recibir reservas (ID: {$flowId})."
                : "WhatsApp Flow creado en borrador exitosamente (ID: {$flowId}).",
            'flow_id' => $flowId,
            'flow_status' => $finalStatus,
            'endpoint_url' => $endpointUri,
        ];
    }
}
