<?php

return [
    /*
    |--------------------------------------------------------------------------
    | WhatsApp Notifications & Automation Configuration (Meta Cloud API)
    |--------------------------------------------------------------------------
    */

    'enabled' => env('WHATSAPP_ENABLED', true),

    // Drivers soportados: 'meta' (WhatsApp Cloud API oficial), 'log' (desarrollo local / tests)
    'driver' => env('WHATSAPP_DRIVER', 'meta'),

    'admin_phone' => env('WHATSAPP_ADMIN_PHONE', '573106080402'),

    // Configuración para Meta Cloud API (API Oficial de WhatsApp Business)
    'meta' => [
        'api_url' => rtrim(env('WHATSAPP_META_API_URL', 'https://graph.facebook.com/v21.0'), '/'),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID', ''),
        'waba_id' => env('WHATSAPP_WABA_ID', ''),
        'access_token' => env('WHATSAPP_ACCESS_TOKEN', ''),
        'verify_token' => env('WHATSAPP_VERIFY_TOKEN', 'nuvex_meta_verify_2026'),
        'app_secret' => env('WHATSAPP_APP_SECRET', ''),
        'language' => env('WHATSAPP_META_LANGUAGE', 'es'),
        'use_templates' => (bool) env('WHATSAPP_META_USE_TEMPLATES', true),

        // Configuración de WhatsApp Flows (Formularios nativos de agendamiento)
        'flows' => [
            'flow_version' => env('WHATSAPP_FLOW_VERSION', '5.0'),
            'data_api_version' => env('WHATSAPP_FLOW_DATA_API_VERSION', '3.0'),
            'cta_label' => env('WHATSAPP_FLOW_CTA_LABEL', 'Agendar Cita'),
            'lookahead_days' => (int) env('WHATSAPP_FLOW_LOOKAHEAD_DAYS', 14),
            'max_dates_shown' => (int) env('WHATSAPP_FLOW_MAX_DATES', 10),
        ],

        // Nombres de plantillas aprobadas en Meta WhatsApp Manager (Categoría: UTILITY)
        'templates' => [
            'booking_created' => env('WHATSAPP_TEMPLATE_BOOKING_CREATED', 'confirmacion_cita'),
            'pending_confirmation' => env('WHATSAPP_TEMPLATE_PENDING_CONFIRMATION', 'cita_pendiente_confirmacion'),
            'admin_new_booking' => env('WHATSAPP_TEMPLATE_ADMIN_NEW_BOOKING', 'alerta_nueva_cita_admin'),
            'deposit_approved' => env('WHATSAPP_TEMPLATE_DEPOSIT_APPROVED', 'cita_confirmada_abono'),
            'deposit_rejected' => env('WHATSAPP_TEMPLATE_DEPOSIT_REJECTED', 'novedad_comprobante_cita'),
            'appointment_cancelled' => env('WHATSAPP_TEMPLATE_CANCELLED', 'cita_cancelada'),
            'appointment_rescheduled' => env('WHATSAPP_TEMPLATE_RESCHEDULED', 'cita_reagendada'),
            'reminder_24h' => env('WHATSAPP_TEMPLATE_REMINDER_24H', 'recordatorio_cita_24h'),
            'booking_confirmed' => env('WHATSAPP_TEMPLATE_BOOKING_CONFIRMED', 'confirmacion_cita'),
            'attendance_confirmed' => env('WHATSAPP_TEMPLATE_ATTENDANCE_CONFIRMED', 'confirmacion_cita'),
        ],
    ],
];
