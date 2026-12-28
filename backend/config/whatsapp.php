<?php

return [
    /*
    |--------------------------------------------------------------------------
    | WhatsApp Notifications Configuration
    |--------------------------------------------------------------------------
    */

    'enabled' => env('WHATSAPP_ENABLED', true),
    
    // Drivers: 'evolution' (Gateway QR Baileys), 'meta' (WhatsApp Cloud API), 'log' (desarrollo local / tests)
    'driver' => env('WHATSAPP_DRIVER', 'evolution'),

    'admin_phone' => env('WHATSAPP_ADMIN_PHONE', '573106080402'),

    // Configuración para Evolution API (Gateway QR Baileys - Sin costo)
    'evolution' => [
        'base_url' => rtrim(env('EVOLUTION_API_URL', 'http://host.docker.internal:8085'), '/'),
        'api_key' => env('EVOLUTION_API_KEY', 'nuvex_nitido_evolution_2026'),
        'instance_name' => env('EVOLUTION_INSTANCE_NAME', 'nitido_cascos'),
    ],

    // Configuración para Meta Cloud API (API Oficial de WhatsApp Business)
    'meta' => [
        'api_url' => rtrim(env('WHATSAPP_META_API_URL', 'https://graph.facebook.com/v21.0'), '/'),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID', ''),
        'waba_id' => env('WHATSAPP_WABA_ID', ''),
        'access_token' => env('WHATSAPP_ACCESS_TOKEN', ''),
        'verify_token' => env('WHATSAPP_VERIFY_TOKEN', 'nuvex_meta_verify_2026'),
        'app_secret' => env('WHATSAPP_APP_SECRET', ''),
        'language' => env('WHATSAPP_META_LANGUAGE', 'es_CO'),
        'use_templates' => (bool) env('WHATSAPP_META_USE_TEMPLATES', true),

        // Plantillas esenciales para NÍTIDO · Lavado y Desinfección de Cascos (prefijo nitido_)
        'templates' => [
            'booking_created' => env('WHATSAPP_TEMPLATE_BOOKING_CREATED', 'nitido_confirmacion_cita'),
            'booking_confirmed' => env('WHATSAPP_TEMPLATE_BOOKING_CONFIRMED', 'nitido_confirmacion_cita'),
            'pending_confirmation' => env('WHATSAPP_TEMPLATE_PENDING_CONFIRMATION', 'nitido_confirmacion_cita'),
            'deposit_approved' => env('WHATSAPP_TEMPLATE_DEPOSIT_APPROVED', 'nitido_confirmacion_cita'),
            'attendance_confirmed' => env('WHATSAPP_TEMPLATE_ATTENDANCE_CONFIRMED', 'nitido_confirmacion_cita'),
            'admin_new_booking' => env('WHATSAPP_TEMPLATE_ADMIN_NEW_BOOKING', 'nitido_alerta_nueva_cita'),
            'reminder_24h' => env('WHATSAPP_TEMPLATE_REMINDER_24H', 'nitido_recordatorio_24h'),
            'appointment_rescheduled' => env('WHATSAPP_TEMPLATE_RESCHEDULED', 'nitido_cita_reagendada'),
            'appointment_cancelled' => env('WHATSAPP_TEMPLATE_CANCELLED', 'nitido_cita_cancelada'),
            'appointment_completed' => env('WHATSAPP_TEMPLATE_COMPLETED', 'nitido_calificar_servicio'),
            'reactivation_30d' => env('WHATSAPP_TEMPLATE_REACTIVATION', 'nitido_reactivacion_cascos'),
        ],
    ],
];

