<?php

namespace App\Services;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Tenant;
use Carbon\Carbon;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WhatsAppNotificationService
{
    protected bool $enabled;
    protected string $driver;
    protected array $evolutionConfig;
    protected array $metaConfig;
    protected string $adminPhone;

    /** @var array<string, string> Cache en memoria del idioma aprobado por (phone_id + plantilla) */
    protected array $resolvedMetaTemplateLangCache = [];

    /** @var array<string, array> Cache en memoria de plantillas personalizadas por archivo */
    protected array $customTemplatesCache = [];

    /** @var string|null URL activa de Evolution API detectada en la corrida actual */
    protected ?string $resolvedEvolutionUrl = null;

    /** @var int|null Índice de variante de payload de Evolution que funcionó */
    protected ?int $resolvedEvolutionVariantIndex = null;

    /** @var string|null Último detalle de error registrado en un despacho */
    protected ?string $lastDispatchError = null;

    /** @var string|null Último ID de mensaje (wamid) devuelto por Meta Cloud API */
    protected ?string $lastDispatchMessageId = null;

    public function __construct()
    {
        $this->enabled = (bool) config('whatsapp.enabled', true);
        $this->driver = config('whatsapp.driver', 'evolution');
        $this->evolutionConfig = config('whatsapp.evolution', []);
        $this->metaConfig = config('whatsapp.meta', []);
        $this->adminPhone = config('whatsapp.admin_phone', '573106080402');
    }

    public function getLastDispatchError(): ?string
    {
        return $this->lastDispatchError;
    }

    public function getLastDispatchMessageId(): ?string
    {
        return $this->lastDispatchMessageId;
    }

    /**
     * Resuelve el driver activo ('meta', 'evolution', 'log') considerando configuración del Tenant o global.
     */
    public function resolveDriver(?Appointment $appointment = null, ?Tenant $tenant = null): string
    {
        $resolvedTenant = $tenant ?? $appointment?->tenant ?? (app()->has('active_tenant') ? app('active_tenant') : null);

        if ($resolvedTenant && ! empty($resolvedTenant->whatsapp_driver)) {
            return strtolower(trim($resolvedTenant->whatsapp_driver));
        }

        // Si el tenant tiene credenciales de Meta configuradas explícitamente, usar 'meta' si el driver global no fue forzado
        if ($resolvedTenant && ! empty($resolvedTenant->meta_phone_number_id) && ! empty($resolvedTenant->meta_access_token)) {
            return 'meta';
        }

        return strtolower(trim($this->driver ?: 'evolution'));
    }

    /**
     * Resuelve las credenciales de Meta Cloud API priorizando las del Tenant y haciendo fallback a .env.
     */
    public function resolveMetaCredentials(?Appointment $appointment = null, ?Tenant $tenant = null): array
    {
        $resolvedTenant = $tenant ?? $appointment?->tenant ?? (app()->has('active_tenant') ? app('active_tenant') : Tenant::where('is_active', true)->first());

        $apiUrl = rtrim($this->metaConfig['api_url'] ?? 'https://graph.facebook.com/v21.0', '/');
        $phoneId = ($resolvedTenant?->meta_phone_number_id ?: ($this->metaConfig['phone_number_id'] ?? ''));
        $wabaId = ($resolvedTenant?->meta_waba_id ?: ($this->metaConfig['waba_id'] ?? ''));
        $token = ($resolvedTenant?->meta_access_token ?: ($this->metaConfig['access_token'] ?? ''));
        $verifyToken = ($resolvedTenant?->meta_verify_token ?: ($this->metaConfig['verify_token'] ?? 'nuvex_meta_verify_2026'));
        $language = $this->metaConfig['language'] ?? 'es';
        $useTemplates = (bool) ($this->metaConfig['use_templates'] ?? true);
        $templates = $this->metaConfig['templates'] ?? [];

        return [
            'api_url' => $apiUrl,
            'phone_number_id' => trim((string) $phoneId),
            'waba_id' => trim((string) $wabaId),
            'access_token' => trim((string) $token),
            'verify_token' => trim((string) $verifyToken),
            'language' => trim((string) $language),
            'use_templates' => $useTemplates,
            'templates' => $templates,
        ];
    }

    /**
     * 1. Notificación de cita creada a la clienta; selecciona la plantilla según su estado.
     */
    public function sendBookingCreated(Appointment $appointment): bool
    {
        return $this->sendBookingConfirmation($appointment);
    }

    /**
     * Resuelve dinámicamente el número de WhatsApp de la administradora/dueña del salón para la cita.
     */
    public function resolveAdminPhone(?Appointment $appointment = null): ?string
    {
        if ($appointment) {
            $appointment->loadMissing('tenant');
            $tenant = $appointment->tenant;

            if ($tenant) {
                // 1. WhatsApp directo configurado en el salón (Tenant)
                if (!empty($tenant->whatsapp_number)) {
                    return $this->sanitizePhoneNumber($tenant->whatsapp_number);
                }

                // 2. Teléfono principal del salón (Tenant)
                if (!empty($tenant->phone)) {
                    return $this->sanitizePhoneNumber($tenant->phone);
                }

                // 3. Teléfono del usuario con rol ADMIN del salón
                try {
                    $adminUserPhone = $tenant->users()
                        ->where('role', \App\Enums\UserRole::ADMIN)
                        ->whereNotNull('phone')
                        ->value('phone');

                    if (!empty($adminUserPhone)) {
                        return $this->sanitizePhoneNumber($adminUserPhone);
                    }
                } catch (\Throwable $e) {
                    // Fallback silencioso
                }
            }
        }

        // 4. Configuración global en .env / config('whatsapp.admin_phone')
        if (!empty($this->adminPhone)) {
            return $this->sanitizePhoneNumber($this->adminPhone);
        }

        return null;
    }

    /**
     * 2. Alerta inmediata a la administradora sobre una "Nueva Cita Agendada".
     */
    public function sendAdminNewBookingAlert(Appointment $appointment): bool
    {
        $adminPhone = $this->resolveAdminPhone($appointment);
        if (blank($adminPhone)) {
            Log::warning("No se pudo enviar WhatsApp de Nueva Cita Agendada: teléfono de administradora no configurado.");
            return false;
        }

        $appointment->loadMissing(['tenant', 'service', 'customer']);
        $serviceName = $appointment->service?->name ?? 'Tratamiento Especializado';
        $clientNickname = $appointment->customer?->nickname;
        $clientName = !empty($clientNickname)
            ? trim($appointment->client_name) . " ({$clientNickname})"
            : trim($appointment->client_name);
        $dateFormatted = Carbon::parse($appointment->appointment_date)->locale('es')->isoFormat('dddd D [de] MMMM [de] YYYY');
        $startTime = Appointment::formatTime12h($appointment->start_time);
        $totalFormatted = number_format($appointment->total_amount, 0, ',', '.');
        $depositFormatted = number_format($appointment->deposit_amount, 0, ',', '.');
        $balanceFormatted = number_format($appointment->balance_due, 0, ',', '.');
        $adminUrl = url("/admin/appointments");

        // Estado descriptivo de la cita
        $statusText = match ($appointment->status) {
            \App\Enums\AppointmentStatus::CONFIRMED => '✅ Confirmada' . ($appointment->payment_method === \App\Enums\PaymentMethod::CASH_AT_LOCATION ? ' (Clienta Habitual - Pago en Salón)' : ''),
            \App\Enums\AppointmentStatus::PENDING_VERIFICATION => '⏳ Pendiente de Verificación de Abono (Nequi)',
            \App\Enums\AppointmentStatus::PENDING_DEPOSIT => '⏳ Pendiente de Pago en Línea',
            default => $appointment->status->label(),
        };

        // Enlace de WhatsApp directo para escribirle a la clienta en 1 toque
        $clientPhoneClean = preg_replace('/\D/', '', (string) $appointment->client_phone);
        $clientWaUrl = !empty($clientPhoneClean) ? "https://wa.me/57{$clientPhoneClean}" : null;
        $clientContact = !empty($clientWaUrl)
            ? "+57 {$appointment->client_phone} ({$clientWaUrl})"
            : ($appointment->client_phone ?: 'No registrado');

        $message = "*Nueva Reserva Agendada: {$clientName} — {$serviceName}*\n\n"
            . "*Detalles de la Reserva:*\n"
            . "*Cliente:* {$clientName}\n"
            . "*WhatsApp:* {$clientContact}\n"
            . "*Servicio:* {$serviceName}\n"
            . "*Fecha:* {$dateFormatted}\n"
            . "*Hora:* {$startTime}\n"
            . "*Total Servicio:* \${$totalFormatted} COP\n"
            . "*Abono:* \${$depositFormatted} COP\n"
            . "*Saldo pendiente:* \${$balanceFormatted} COP\n"
            . "*Reserva:* #{$appointment->appointment_number}\n"
            . "*Estado:* {$statusText}\n\n"
            . "Ver y gestionar en el panel administrativo:\n"
            . "{$adminUrl}";

        return $this->dispatchAppointmentNotification(
            appointment: $appointment,
            phone: $adminPhone,
            message: $message,
            templateKey: 'admin_new_booking',
            templateParams: [
                $clientName,
                (string) ($appointment->client_phone ?: 'N/A'),
                $serviceName,
                "{$dateFormatted} a las {$startTime}",
                $adminUrl,
            ]
        );
    }

    /**
     * 3. Abono Nequi Verificado y Cita Confirmada (disparado desde Filament).
     */
    public function sendDepositApproved(Appointment $appointment): bool
    {
        $clientPhone = $appointment->client_phone;
        if (blank($clientPhone)) {
            return false;
        }

        $appointment->loadMissing(['tenant', 'service', 'customer']);
        $salonName = $appointment->tenant?->name ?: config('app.name', 'Cita Clave');
        $salonCity = $appointment->tenant?->city ?: 'Bogotá';
        $clientName = $appointment->getNotificationClientName();
        $serviceName = $appointment->service?->name ?? 'Servicio';
        $dateFormatted = Carbon::parse($appointment->appointment_date)->locale('es')->isoFormat('dddd D [de] MMMM');
        $startTime = Appointment::formatTime12h($appointment->start_time);
        $depositFormatted = number_format($appointment->deposit_amount, 0, ',', '.');
        $balanceFormatted = number_format($appointment->balance_due, 0, ',', '.');
        $voucherUrl = url("/reserva/confirmacion/{$appointment->appointment_number}");

        $message = "*Abono Verificado y Reserva Confirmada*\n\n"
            . "Hola {$clientName}, hemos validado con éxito tu abono de *\${$depositFormatted} COP* para tu servicio de *{$serviceName}*.\n\n"
            . "*Servicio:* {$serviceName}\n"
            . "*Fecha:* {$dateFormatted}\n"
            . "*Hora:* {$startTime}\n"
            . "*Centro:* {$salonName} ({$salonCity})\n"
            . "*Saldo pendiente:* *\${$balanceFormatted} COP*\n\n"
            . "Comprobante digital actualizado:\n"
            . "{$voucherUrl}\n\n"
            . "_Te esperamos puntualmente. Recibirás un recordatorio 24h antes._";

        return $this->dispatchAppointmentNotification(
            appointment: $appointment,
            phone: $clientPhone,
            message: $message,
            templateKey: 'deposit_approved',
            templateParams: [
                $clientName,
                $serviceName,
                "{$dateFormatted} a las {$startTime}",
                "\${$balanceFormatted} COP",
                $voucherUrl,
            ]
        );
    }

    /**
     * 4. Abono Nequi Rechazado (Comprobante no válido o no coincide).
     */
    public function sendDepositRejected(Appointment $appointment, ?string $reason = null): bool
    {
        $clientPhone = $appointment->client_phone;
        if (blank($clientPhone)) {
            return false;
        }

        $appointment->loadMissing(['tenant', 'service', 'customer']);
        $clientName = $appointment->getNotificationClientName();
        $serviceName = $appointment->service?->name ?? 'Servicio';
        $voucherUrl = url("/reserva/confirmacion/{$appointment->appointment_number}");

        $message = "⚠️ *Novedad con tu Comprobante de Abono* Hola {$clientName},\n\n"
            . "Revisamos tu solicitud de cita para *{$serviceName}*, pero no pudimos validar el comprobante de transferencia.\n\n"
            . ($reason ? "📝 *Motivo:* {$reason}\n\n" : "")
            . "👉 *Por favor sube nuevamente tu comprobante aquí para asegurar tu cupo:*\n"
            . "{$voucherUrl}\n\n"
            . "_O comunícate con nosotros si tienes alguna duda._";

        return $this->dispatchAppointmentNotification(
            appointment: $appointment,
            phone: $clientPhone,
            message: $message,
            templateKey: 'deposit_rejected',
            templateParams: [
                $clientName,
                $serviceName,
                $reason ?: 'Comprobante no legible o pendiente de validación',
                $voucherUrl,
            ]
        );
    }

    /**
     * 5. Cita Cancelada.
     */
    public function sendAppointmentCancelled(Appointment $appointment, ?string $reason = null): bool
    {
        $clientPhone = $appointment->client_phone;
        if (blank($clientPhone)) {
            return false;
        }

        $appointment->loadMissing(['tenant', 'service', 'customer']);
        $clientName = $appointment->getNotificationClientName();
        $serviceName = $appointment->service?->name ?? 'Servicio';
        $dateFormatted = Carbon::parse($appointment->appointment_date)->locale('es')->isoFormat('dddd D [de] MMMM');
        $startTime = Appointment::formatTime12h($appointment->start_time);
        $bookingUrl = url("/");

        $reasonText = $reason ?: 'Cancelada por administración';
        $message = "🚫 *Cita Cancelada* Hola {$clientName},\n\n"
            . "Te informamos que tu cita para *{$serviceName}* programada para el *{$dateFormatted} a las {$startTime}* ha sido cancelada.\n\n"
            . "📝 *Motivo:* {$reasonText}\n\n"
            . "Tu horario ha sido liberado. Si deseas agendar para otra ocasión, puedes hacerlo aquí:\n"
            . "{$bookingUrl}\n\n"
            . "¡Esperamos verte pronto!";

        return $this->dispatchAppointmentNotification(
            appointment: $appointment,
            phone: $clientPhone,
            message: $message,
            templateKey: 'appointment_cancelled',
            templateParams: [
                $clientName,
                $serviceName,
                "{$dateFormatted} a las {$startTime}",
                $reasonText,
                $bookingUrl,
            ],
            extraContext: ['reason' => $reasonText]
        );
    }

    /**
     * 5.1. Cita Reagendada / Reprogramada.
     */
    public function sendAppointmentRescheduled(Appointment $appointment, string $oldDate, string $oldTime): bool
    {
        $clientPhone = $appointment->client_phone;
        if (blank($clientPhone)) {
            return false;
        }

        $appointment->loadMissing(['tenant', 'service', 'customer']);
        $clientName = $appointment->getNotificationClientName();
        $serviceName = $appointment->service?->name ?? 'Servicio';
        $dateFormatted = Carbon::parse($appointment->appointment_date)->locale('es')->isoFormat('dddd D [de] MMMM');
        $startTime = Appointment::formatTime12h($appointment->start_time);
        $oldTimeFormatted = Appointment::formatTime12h($oldTime);
        $voucherUrl = url("/reserva/confirmacion/{$appointment->appointment_number}");

        $message = "*Reserva Reprogramada*\n\n"
            . "Hola {$clientName}, hemos reprogramado tu servicio de *{$serviceName}*:\n\n"
            . "*Servicio:* {$serviceName}\n"
            . "*Nueva Fecha:* {$dateFormatted}\n"
            . "*Nuevo Horario:* {$startTime}\n"
            . "*Horario anterior:* {$oldDate} a las {$oldTimeFormatted}\n\n"
            . "Tu reserva se mantiene vigente.\n\n"
            . "Consulta tu comprobante digital actualizado:\n"
            . "{$voucherUrl}";

        return $this->dispatchAppointmentNotification(
            appointment: $appointment,
            phone: $clientPhone,
            message: $message,
            templateKey: 'appointment_rescheduled',
            templateParams: [
                $clientName,
                $serviceName,
                "{$dateFormatted} a las {$startTime}",
                "{$oldDate} a las {$oldTimeFormatted}",
                $voucherUrl,
            ],
            extraContext: ['previous_date' => "{$oldDate} a las {$oldTimeFormatted}"]
        );
    }

    /**
     * Construye el mensaje y parámetros de plantilla para el recordatorio 24h de una cita.
     *
     * @return array{message: string, template_params: array<int, string>, confirmation_url: string}
     */
    protected function buildReminder24hData(Appointment $appointment): array
    {
        $appointment->loadMissing(['tenant', 'service', 'customer']);
        $salonName = $appointment->tenant?->name ?: config('app.name', 'Cita Clave');
        $salonCity = $appointment->tenant?->city ?: 'Bogotá';
        $clientName = $appointment->getNotificationClientName();
        $serviceName = $appointment->service?->name ?? 'Servicio';
        $appointmentDate = Carbon::parse($appointment->appointment_date);
        $dateFormatted = $appointmentDate->locale('es')->isoFormat('dddd D [de] MMMM');
        $startTime = Appointment::formatTime12h($appointment->start_time);
        $buttonParam = "{$appointment->appointment_number}?token=" . $appointment->generateSecurityToken();
        $confirmationUrl = url("/reserva/confirmar/{$buttonParam}");

        $isTomorrow = $appointmentDate->isTomorrow();
        $greetingDay = $isTomorrow ? 'mañana' : 'este ' . $dateFormatted;
        $headerTitle = $isTomorrow ? '*Recordatorio: tu servicio es mañana*' : '*Recordatorio de tu próximo servicio*';

        $message = "{$headerTitle}\n\n"
            . "Hola {$clientName},\n\n"
            . "Te recordamos tu servicio programado para {$greetingDay} en {$salonName}:\n\n"
            . "*Servicio:* {$serviceName}\n"
            . "*Fecha:* {$dateFormatted}\n"
            . "*Hora:* {$startTime}\n"
            . "*Centro:* {$salonName} ({$salonCity})\n\n"
            . "Confirma tu recogida o consulta los detalles aquí:\n"
            . "{$confirmationUrl}\n\n"
            . "Si necesitas reprogramar, escríbenos por este mismo chat.";

        return [
            'message' => $message,
            'template_params' => [
                $clientName,
                $serviceName,
                $dateFormatted,
                $startTime,
                $confirmationUrl,
            ],
            'confirmation_url' => $confirmationUrl,
            'button_param' => $buttonParam,
        ];
    }

    /**
     * 6. Recordatorio de cita con 24 horas de anticipación a la clienta (Cron).
     */
    public function sendReminder24h(Appointment $appointment, bool $persistTracking = true): bool
    {
        $this->lastDispatchError = null;
        $this->lastDispatchMessageId = null;
        $clientPhone = $appointment->client_phone;
        if (blank($clientPhone)) {
            $this->lastDispatchError = 'Sin teléfono registrado';
            Log::warning("No se puede enviar WhatsApp para cita #{$appointment->appointment_number}: teléfono vacío.");
            return false;
        }

        $data = $this->buildReminder24hData($appointment);

        $sent = $this->dispatchAppointmentNotification(
            appointment: $appointment,
            phone: $clientPhone,
            message: $data['message'],
            templateKey: 'reminder_24h',
            templateParams: $data['template_params'],
            extraContext: [
                'confirmation_url' => $data['confirmation_url'],
                'button_param' => $data['button_param'],
            ]
        );

        if ($persistTracking) {
            if ($sent) {
                $update = [
                    'reminder_24h_sent_at' => now(),
                    'reminder_whatsapp_status' => 'sent',
                    'reminder_whatsapp_error' => null,
                ];
                if (\Illuminate\Support\Facades\Schema::hasColumn('appointments', 'reminder_whatsapp_message_id')) {
                    $update['reminder_whatsapp_message_id'] = $this->lastDispatchMessageId;
                    $update['reminder_whatsapp_delivered_at'] = null;
                }
                $appointment->updateQuietly($update);
            } else {
                $appointment->updateQuietly([
                    'reminder_whatsapp_status' => 'failed',
                    'reminder_whatsapp_error' => mb_substr($this->lastDispatchError ?: 'Fallo en la entrega de WhatsApp', 0, 250),
                ]);
            }
        }

        return $sent;
    }

    /**
     * Envía recordatorios 24h en lote con concurrencia controlada (Http::pool) para Meta Cloud API
     * y con caché de sesión para Evolution API, evitando ráfagas y capturando el wamid real de entrega.
     *
     * @param Collection<int, Appointment> $appointments
     * @return array<int, array{sent: bool, status: string, error: ?string, message_id: ?string}>
     */
    public function sendReminders24hBatch(Collection $appointments, int $concurrency = 2): array
    {
        $results = [];
        $metaPoolQueue = [];
        $warmedTemplateKeys = [];

        foreach ($appointments as $appointment) {
            $clientPhone = $appointment->client_phone;
            if (blank($clientPhone)) {
                $results[$appointment->id] = [
                    'sent' => false,
                    'status' => 'missing_phone',
                    'error' => 'Sin teléfono registrado',
                    'message_id' => null,
                ];
                continue;
            }

            if (!$this->enabled) {
                $results[$appointment->id] = [
                    'sent' => true,
                    'status' => 'sent',
                    'error' => null,
                    'message_id' => null,
                ];
                continue;
            }

            $activeDriver = $this->resolveDriver($appointment);
            $metaCreds = $activeDriver === 'meta' ? $this->resolveMetaCredentials($appointment) : null;
            $templateName = $metaCreds
                ? ($metaCreds['templates']['reminder_24h'] ?? $this->resolveTemplateKey('reminder_24h'))
                : null;

            $canUseMetaPool = $activeDriver === 'meta'
                && $metaCreds !== null
                && !empty($metaCreds['phone_number_id'])
                && !empty($metaCreds['access_token'])
                && !empty($metaCreds['use_templates'])
                && !empty($templateName);

            if (!$canUseMetaPool) {
                $results[$appointment->id] = $this->executeSingleReminderForBatch($appointment);
                continue;
            }

            $cacheKey = $this->buildMetaLangCacheKey($metaCreds['phone_number_id'], $templateName);
            $cachedLang = $this->getCachedMetaTemplateLang($cacheKey);

            // Si aún no conocemos el idioma aprobado para este tenant/plantilla, calentamos con la 1ª cita
            if ($cachedLang === null && !isset($warmedTemplateKeys[$cacheKey])) {
                $warmedTemplateKeys[$cacheKey] = true;
                $results[$appointment->id] = $this->executeSingleReminderForBatch($appointment);
                continue;
            }

            $cachedLang = $this->getCachedMetaTemplateLang($cacheKey) ?: ($metaCreds['language'] ?: 'es_CO');
            $sanitizedPhone = $this->sanitizePhoneNumber($clientPhone);

            // Anti auto-envío (Meta Error #100)
            $businessPhoneClean = $this->sanitizePhoneNumber((string) ($appointment->tenant?->whatsapp_number ?: $this->resolveAdminPhone($appointment)));
            if (!empty($businessPhoneClean) && $sanitizedPhone === $businessPhoneClean) {
                Log::warning("[WhatsApp Meta] Se omitió envío a +{$sanitizedPhone}: es el mismo número comercial del salón.");
                $results[$appointment->id] = [
                    'sent' => false,
                    'status' => 'failed',
                    'error' => 'El destinatario coincide con el número comercial del salón',
                    'message_id' => null,
                ];
                continue;
            }

            $data = $this->buildReminder24hData($appointment);
            $dynamicParams = $this->resolveDynamicTemplateParameters(
                appointment: $appointment,
                templateKey: 'reminder_24h',
                fallbackParams: $data['template_params'],
                extraContext: ['confirmation_url' => $data['confirmation_url']]
            );

            $formattedParams = [];
            foreach ($dynamicParams as $param) {
                $cleanText = preg_replace('/[\r\n\t]+/', ' ', (string) $param);
                $cleanText = preg_replace('/\s{2,}/', ' ', trim($cleanText));
                $formattedParams[] = [
                    'type' => 'text',
                    'text' => mb_substr($cleanText ?: '-', 0, 1024),
                ];
            }

            $templatePayload = [
                'name' => trim($templateName),
                'language' => ['code' => trim($cachedLang)],
            ];

            $poolComponents = [];
            if (!empty($formattedParams)) {
                $poolComponents[] = [
                    'type' => 'body',
                    'parameters' => $formattedParams,
                ];
            }
            if (!empty($data['button_param'])) {
                $poolComponents[] = [
                    'type' => 'button',
                    'sub_type' => 'url',
                    'index' => '0',
                    'parameters' => [
                        [
                            'type' => 'text',
                            'text' => (string) $data['button_param'],
                        ],
                    ],
                ];
            }
            if (!empty($poolComponents)) {
                $templatePayload['components'] = $poolComponents;
            }

            $metaPoolQueue[] = [
                'appointment' => $appointment,
                'endpoint' => "{$metaCreds['api_url']}/{$metaCreds['phone_number_id']}/messages",
                'token' => $metaCreds['access_token'],
                'phone' => $sanitizedPhone,
                'template_name' => $templateName,
                'lang' => $cachedLang,
                'payload' => [
                    'messaging_product' => 'whatsapp',
                    'recipient_type' => 'individual',
                    'to' => $sanitizedPhone,
                    'type' => 'template',
                    'template' => $templatePayload,
                ],
            ];
        }

        if (!empty($metaPoolQueue)) {
            $chunkSize = max(1, min(5, $concurrency));
            $chunks = array_chunk($metaPoolQueue, $chunkSize);
            $totalChunks = count($chunks);

            foreach ($chunks as $chunkIdx => $chunk) {
                $responses = Http::pool(function (Pool $pool) use ($chunk) {
                    foreach ($chunk as $item) {
                        $key = (string) $item['appointment']->id;
                        $pool->as($key)
                            ->acceptJson()
                            ->withToken($item['token'])
                            ->timeout(15)
                            ->withOptions([
                                'force_ip_resolve' => 'v4',
                                'connect_timeout' => 8,
                            ])
                            ->post($item['endpoint'], $item['payload']);
                    }
                });

                foreach ($chunk as $item) {
                    /** @var Appointment $apt */
                    $apt = $item['appointment'];
                    $key = (string) $apt->id;
                    $resp = $responses[$key] ?? null;

                    if ($resp instanceof \Illuminate\Http\Client\Response && $resp->successful()) {
                        $wamid = $resp->json()['messages'][0]['id'] ?? null;
                        $wamidDisplay = $wamid ?: 'OK';
                        Log::info("[WhatsApp Meta][Pool] Plantilla '{$item['template_name']}' ({$item['lang']}) enviada a +{$item['phone']} (wamid: {$wamidDisplay}).");
                        $results[$apt->id] = [
                            'sent' => true,
                            'status' => 'sent',
                            'error' => null,
                            'message_id' => $wamid ? (string) $wamid : null,
                        ];
                        continue;
                    }

                    if ($resp instanceof \Illuminate\Http\Client\Response) {
                        $json = $resp->json() ?? [];
                        $errCode = (int) ($json['error']['code'] ?? $resp->status());
                        $errDetails = (string) ($json['error']['error_data']['details'] ?? '');

                        // Si falló por plantilla/idioma/parámetros/botón o error temporal (429/5xx), reintentar individualmente
                        if (
                            in_array($errCode, [100, 132000, 132001, 132012, 130429, 131016], true)
                            || $resp->status() === 429
                            || $resp->status() >= 500
                            || str_contains($errDetails, 'Button at index 0')
                            || str_contains(strtolower($errDetails), 'button')
                        ) {
                            usleep(500_000);
                            $results[$apt->id] = $this->executeSingleReminderForBatch($apt);
                            continue;
                        }

                        $parsed = $this->formatMetaError($resp->status(), $json);
                        Log::warning("[WhatsApp Meta][Pool] Error HTTP {$resp->status()} enviando plantilla '{$item['template_name']}' a +{$item['phone']}: {$parsed['message']}");
                        $results[$apt->id] = [
                            'sent' => false,
                            'status' => 'failed',
                            'error' => mb_substr((string) ($parsed['message'] ?? 'Fallo al entregar mensaje vía WhatsApp'), 0, 250),
                            'message_id' => null,
                        ];
                        continue;
                    }

                    // Error de red/timeout: 1 reintento individual inmediato antes de marcar fallido
                    $errMsg = $resp instanceof \Throwable
                        ? 'Excepción de red al conectar con Meta Graph API: ' . $resp->getMessage()
                        : 'Sin respuesta de Meta Graph API';
                    Log::warning("[WhatsApp Meta][Pool] {$errMsg} — Reintentando individualmente para +{$item['phone']}...");
                    usleep(600_000);
                    $retryResult = $this->executeSingleReminderForBatch($apt);
                    if ($retryResult['sent']) {
                        $results[$apt->id] = $retryResult;
                        continue;
                    }

                    Log::error("[WhatsApp Meta][Pool] Reintento fallido para +{$item['phone']}: " . ($retryResult['error'] ?? $errMsg));
                    $results[$apt->id] = [
                        'sent' => false,
                        'status' => 'failed',
                        'error' => mb_substr($retryResult['error'] ?? $errMsg, 0, 250),
                        'message_id' => null,
                    ];
                }

                // Pausa breve entre chunks para evitar ráfagas contra Meta Cloud API
                if ($chunkIdx < $totalChunks - 1) {
                    usleep(450_000);
                }
            }
        }

        return $results;
    }

    /**
     * Ejecuta el envío individual de un recordatorio sin persistir tracking (para el orquestador en lote).
     *
     * @return array{sent: bool, status: string, error: ?string, message_id: ?string}
     */
    protected function executeSingleReminderForBatch(Appointment $appointment): array
    {
        try {
            $sent = $this->sendReminder24h($appointment, persistTracking: false);
            return [
                'sent' => $sent,
                'status' => $sent ? 'sent' : 'failed',
                'error' => $sent ? null : mb_substr($this->lastDispatchError ?: 'Fallo al entregar mensaje vía WhatsApp', 0, 250),
                'message_id' => $sent ? $this->lastDispatchMessageId : null,
            ];
        } catch (\Throwable $e) {
            return [
                'sent' => false,
                'status' => 'failed',
                'error' => mb_substr($e->getMessage(), 0, 250),
                'message_id' => null,
            ];
        }
    }

    /**
     * Alerta a la administradora del salón cuando un recordatorio 24h falla definitivamente en WhatsApp,
     * incluyendo un enlace directo wa.me para contactar a la clienta sin perder la cita.
     */
    public function sendAdminReminderFailureAlert(Appointment $appointment, string $reason): bool
    {
        $cacheKey = "wa_reminder_fail_alert:{$appointment->id}";
        if (!Cache::add($cacheKey, true, now()->addMinutes(30))) {
            return false;
        }

        $adminPhone = $this->resolveAdminPhone($appointment);
        if (blank($adminPhone)) {
            return false;
        }

        $appointment->loadMissing(['tenant', 'service']);
        $dateFormatted = Carbon::parse($appointment->appointment_date)->locale('es')->isoFormat('dddd D [de] MMMM');
        $startTime = Appointment::formatTime12h($appointment->start_time);
        $clientPhoneClean = $this->sanitizePhoneNumber((string) $appointment->client_phone);
        $waDirect = !empty($clientPhoneClean) ? "https://wa.me/{$clientPhoneClean}" : 'Sin teléfono';
        $shortReason = mb_substr(trim($reason) ?: 'Error no especificado por WhatsApp', 0, 180);

        $message = "Alerta de Recordatorio No Entregado\n\n"
            . "No se pudo entregar el recordatorio automático de WhatsApp para la siguiente cita:\n\n"
            . "Cita: #{$appointment->appointment_number}\n"
            . "Clienta: {$appointment->client_name}\n"
            . "Fecha: {$dateFormatted} - {$startTime}\n"
            . "Servicio: " . ($appointment->service?->name ?? 'Servicio') . "\n"
            . "Motivo: {$shortReason}\n\n"
            . "Contactar directo por WhatsApp:\n{$waDirect}";

        try {
            return $this->sendMessage($adminPhone, $message, $appointment->tenant);
        } catch (\Throwable $e) {
            Log::warning("[WhatsApp] No se pudo enviar alerta de fallo de recordatorio al admin para cita #{$appointment->appointment_number}: " . $e->getMessage());
            return false;
        }
    }

    protected function buildMetaLangCacheKey(string $phoneNumberId, string $templateName): string
    {
        return 'wa_meta_tpl_lang:' . md5(trim($phoneNumberId) . '|' . trim($templateName));
    }

    protected function getCachedMetaTemplateLang(string $cacheKey): ?string
    {
        if (isset($this->resolvedMetaTemplateLangCache[$cacheKey])) {
            return $this->resolvedMetaTemplateLangCache[$cacheKey];
        }

        if (config('app.env') === 'testing') {
            return null;
        }

        try {
            $cached = Cache::get($cacheKey);
            if (is_string($cached) && $cached !== '') {
                $this->resolvedMetaTemplateLangCache[$cacheKey] = $cached;
                return $cached;
            }
        } catch (\Throwable $e) {
            // Ignorar fallos de cache
        }

        return null;
    }

    protected function rememberMetaTemplateLang(string $cacheKey, string $langCode): void
    {
        $this->resolvedMetaTemplateLangCache[$cacheKey] = $langCode;

        if (config('app.env') === 'testing') {
            return;
        }

        try {
            Cache::put($cacheKey, $langCode, now()->addMinutes(60));
        } catch (\Throwable $e) {
            // Ignorar fallos de cache
        }
    }

    /**
     * 7. Notificación de reserva a la clienta, pendiente o confirmada según su estado.
     */
    public function sendBookingConfirmation(Appointment $appointment): bool
    {
        $clientPhone = $appointment->client_phone;
        if (blank($clientPhone)) {
            return false;
        }

        $salonName = $appointment->tenant?->name ?: config('app.name', 'Cita Clave');
        $salonCity = $appointment->tenant?->city ?: 'Bogotá';
        $salonLocation = "{$salonName} ({$salonCity})";
        $clientName = $appointment->getNotificationClientName();
        $appointmentNumber = (string) ($appointment->appointment_number ?? $appointment->id);
        $serviceName = $appointment->service?->name ?? 'Servicio';
        $dateFormatted = Carbon::parse($appointment->appointment_date)->locale('es')->isoFormat('dddd D [de] MMMM');
        $startTime = Appointment::formatTime12h($appointment->start_time);
        $voucherUrl = url("/reserva/confirmacion/{$appointmentNumber}");
        $isPendingConfirmation = $appointment->status === AppointmentStatus::PENDING_CONFIRMATION;

        if ($isPendingConfirmation) {
            $message = "*Reserva Registrada en {$salonName}*\n\n"
                . "Hola {$clientName}, tu lavado de casco ha quedado programado:\n\n"
                . "*Servicio:* {$serviceName}\n"
                . "*Fecha:* {$dateFormatted}\n"
                . "*Hora:* {$startTime}\n"
                . "*Centro:* {$salonLocation}\n\n"
                . "Consulta tu resumen aquí:\n"
                . "{$voucherUrl}";
            $templateKey = 'pending_confirmation';
            $templateParams = [
                $clientName,
                $serviceName,
                $dateFormatted,
                $startTime,
                $salonLocation,
                $voucherUrl,
            ];
        } else {
            $message = "*Reserva Confirmada en {$salonName}*\n\n"
                . "Hola {$clientName}, tu servicio de *{$serviceName}* ha quedado confirmado:\n\n"
                . "*Servicio:* {$serviceName}\n"
                . "*Fecha:* {$dateFormatted}\n"
                . "*Hora:* {$startTime}\n"
                . "*Centro:* {$salonLocation}\n\n"
                . "Consulta tu comprobante digital aquí:\n"
                . "{$voucherUrl}\n\n"
                . "_Gracias por elegirnos. Recibirás un recordatorio 24h antes de tu servicio._";
            $templateKey = 'booking_confirmed';
            $templateParams = [
                $clientName,
                $serviceName,
                $dateFormatted,
                $startTime,
                $salonLocation,
                $voucherUrl,
            ];
        }

        return $this->dispatchAppointmentNotification(
            appointment: $appointment,
            phone: $clientPhone,
            message: $message,
            templateKey: $templateKey,
            templateParams: $templateParams
        );
    }

    /**
     * 8. Notificación cuando el cliente confirma su asistencia desde el enlace web.
     */
    public function sendAttendanceConfirmedNotification(Appointment $appointment): bool
    {
        $appointment->loadMissing(['tenant', 'service', 'customer']);
        $salonName = $appointment->tenant?->name ?: config('app.name', 'Cita Clave');
        $salonCity = $appointment->tenant?->city ?: 'Bogotá';
        $salonLocation = "{$salonName} ({$salonCity})";
        $clientName = $appointment->getNotificationClientName();
        $serviceName = $appointment->service?->name ?? 'Servicio';
        $dateFormatted = Carbon::parse($appointment->appointment_date)->locale('es')->isoFormat('dddd D [de] MMMM');
        $startTime = Appointment::formatTime12h($appointment->start_time);
        $voucherUrl = url("/reserva/confirmacion/{$appointment->appointment_number}");

        $sentClient = false;
        if (!blank($appointment->client_phone)) {
            $clientMsg = "*Asistencia Confirmada*\n\n"
                . "Hola {$clientName},\n\n"
                . "Hemos registrado con éxito la confirmación de tu reserva:\n\n"
                . "*Servicio:* {$serviceName}\n"
                . "*Fecha:* {$dateFormatted}\n"
                . "*Hora:* {$startTime}\n"
                . "*Centro:* {$salonLocation}\n\n"
                . "Puedes consultar tu comprobante digital aquí:\n"
                . "{$voucherUrl}\n\n"
                . "Gracias por confirmar. Te esperamos puntualmente.";

            $sentClient = $this->dispatchAppointmentNotification(
                appointment: $appointment,
                phone: $appointment->client_phone,
                message: $clientMsg,
                templateKey: 'attendance_confirmed',
                templateParams: [
                    $clientName,
                    $serviceName,
                    $dateFormatted,
                    $startTime,
                    $salonLocation,
                    $voucherUrl,
                ]
            );
        }

        return $sentClient;
    }

    /**
     * 9. Invitación a calificar el servicio cuando la cita cambia a estado COMPLETADO.
     */
    public function sendServiceReviewInvitation(Appointment $appointment): bool
    {
        $clientPhone = $appointment->client_phone;
        if (blank($clientPhone)) {
            return false;
        }

        $appointment->loadMissing(['tenant', 'service', 'customer']);
        $salonName = $appointment->tenant?->name ?: config('app.name', 'NÍTIDO');
        $clientName = $appointment->getNotificationClientName();
        $serviceName = $appointment->services_names ?: ($appointment->service?->name ?? 'Servicio');
        $appointmentNumber = (string) ($appointment->appointment_number ?? $appointment->id);
        $reviewToken = $appointment->generateSecurityToken();
        $reviewUrl = url("/calificar/{$appointmentNumber}?token={$reviewToken}");

        $message = "*Gracias por confiar en {$salonName}*\n\n"
            . "Hola {$clientName}, tu servicio de *{$serviceName}* ha sido completado.\n\n"
            . "Tu opinión es muy importante para seguir mejorando y ayudar a otros clientes a conocer nuestro trabajo. "
            . "Toma menos de 1 minuto calificar tu experiencia y dejarnos tu comentario aquí:\n"
            . "{$reviewUrl}\n\n"
            . "Gracias por elegirnos. Te esperamos pronto.";

        return $this->dispatchAppointmentNotification(
            appointment: $appointment,
            phone: $clientPhone,
            message: $message,
            templateKey: 'appointment_completed',
            templateParams: [
                $clientName,
                $serviceName,
                $salonName,
                $reviewUrl,
            ],
            extraContext: [
                'review_url' => $reviewUrl,
            ]
        );
    }

    /**
     * Orquesta el envío de una notificación de cita adaptándose automáticamente a Meta Cloud API (Plantillas + Texto) o Evolution API.
     */
    protected function dispatchAppointmentNotification(
        Appointment $appointment,
        string $phone,
        string $message,
        string $templateKey,
        array $templateParams = [],
        array $extraContext = []
    ): bool {
        if (!$this->enabled) {
            Log::info("[WhatsApp Disabled] Mensaje no enviado a {$phone}: {$message}");
            return true;
        }

        $sanitizedPhone = $this->sanitizePhoneNumber($phone);
        $activeDriver = $this->resolveDriver($appointment);

        try {
            if ($activeDriver === 'meta') {
                $metaCreds = $this->resolveMetaCredentials($appointment);
                $templateName = $metaCreds['templates'][$templateKey] ?? null;
                if (empty($templateName)) {
                    $templateName = $this->resolveTemplateKey($templateKey);
                }

                // Resolver dinámicamente los parámetros para evitar error #100
                $dynamicParams = $this->resolveDynamicTemplateParameters(
                    appointment: $appointment,
                    templateKey: $templateKey,
                    fallbackParams: $templateParams,
                    extraContext: $extraContext
                );

                // Anti auto-envío (Meta Error #100): si el destinatario es el mismo teléfono comercial del salón
                $businessPhoneClean = $this->sanitizePhoneNumber((string) ($appointment->tenant?->whatsapp_number ?: $this->resolveAdminPhone($appointment)));
                if (!empty($businessPhoneClean) && $sanitizedPhone === $businessPhoneClean) {
                    Log::warning("[WhatsApp Meta] Se omitió envío a +{$sanitizedPhone}: es el mismo número comercial del salón (Meta prohíbe auto-mensajes a su propia cuenta).");
                    return false;
                }

                // Estrategia 1: Si use_templates está activo y existe nombre de plantilla, intentar en el idioma cacheado/configurado
                $lastMetaErrorCode = null;
                if ($metaCreds['use_templates'] && !empty($templateName)) {
                    $candidateNames = [$templateName];

                    $baseLangs = array_values(array_unique([$metaCreds['language'], 'es_CO', 'es', 'es_ES']));
                    $stopTemplateRetries = false;

                    foreach ($candidateNames as $candName) {
                        $langCacheKey = !empty($metaCreds['phone_number_id'])
                            ? $this->buildMetaLangCacheKey($metaCreds['phone_number_id'], $candName)
                            : null;
                        $cachedLang = $langCacheKey ? $this->getCachedMetaTemplateLang($langCacheKey) : null;
                        $langsToTry = $cachedLang
                            ? array_values(array_unique(array_merge([$cachedLang], $baseLangs)))
                            : $baseLangs;

                        $buttonParameters = [];
                        if ($templateKey === 'reminder_24h') {
                            $buttonParameters = [
                                (string) ($extraContext['button_param'] ?? ("{$appointment->appointment_number}?token=" . $appointment->generateSecurityToken())),
                            ];
                        }

                        foreach ($langsToTry as $langCode) {
                            $tplRes = $this->sendTemplateViaMetaWithDetails(
                                phone: $sanitizedPhone,
                                templateName: $candName,
                                bodyParameters: $dynamicParams,
                                languageCode: $langCode,
                                tenant: $appointment->tenant,
                                buttonParameters: $buttonParameters
                            );

                            if ($tplRes['success']) {
                                if ($langCacheKey) {
                                    $this->rememberMetaTemplateLang($langCacheKey, $langCode);
                                }
                                return true;
                            }

                            $lastMetaErrorCode = $tplRes['error_code'] ?? null;
                            $this->lastDispatchError = $tplRes['message'] ?? 'Fallo al entregar plantilla Meta';

                            // Solo reintentar otros idiomas si el error corresponde a plantilla/traducción no encontrada
                            $isLangOrTemplateNotFound = in_array((int) $lastMetaErrorCode, [132000, 132001, 132007, 132012], true);
                            if (!$isLangOrTemplateNotFound) {
                                $stopTemplateRetries = true;
                                break;
                            }
                        }

                        if ($stopTemplateRetries) {
                            break;
                        }
                    }

                    $tplErrMsg = $tplRes['message'] ?? 'falló';
                    Log::warning("[WhatsApp Meta] Plantilla '{$templateName}' no entregada ({$tplErrMsg}).");

                    // Errores fatales de credenciales, red, sandbox o número no registrado: no desperdiciar tiempo en fallbacks
                    if (in_array($lastMetaErrorCode, ['MISSING_CREDENTIALS', 'NETWORK_EXCEPTION'], true)
                        || in_array((int) $lastMetaErrorCode, [190, 131030, 133010], true)) {
                        $this->sendViaLog($sanitizedPhone, $message);
                        return false;
                    }
                }

                // Estrategia 2: Fallback oficial a nitido_confirmacion_cita SOLO para eventos de confirmación de reserva.
                if (in_array($templateKey, ['booking_created', 'booking_confirmed', 'pending_confirmation', 'deposit_approved'], true)) {
                    $appointment->loadMissing(['tenant', 'service', 'customer']);
                    $apptNum = (string) ($appointment->appointment_number ?? $appointment->id);
                    $clientName = $appointment->getNotificationClientName();
                    $serviceName = $appointment->service?->name ?? 'Lavado de Casco';
                    $dateOnly = Carbon::parse($appointment->appointment_date)->locale('es')->isoFormat('dddd D [de] MMMM');
                    $startTime = Appointment::formatTime12h($appointment->start_time);
                    $location = ($appointment->tenant?->name ?: 'NÍTIDO') . ' (' . ($appointment->tenant?->city ?: 'Bogotá') . ')';
                    $voucherUrl = url("/reserva/confirmacion/{$apptNum}");

                    $fallbackParams = [
                        $clientName,
                        $serviceName,
                        $dateOnly,
                        $startTime,
                        $location,
                        $voucherUrl,
                    ];

                    $fallbackDynamic = $this->resolveDynamicTemplateParameters(
                        appointment: $appointment,
                        templateKey: 'nitido_confirmacion_cita',
                        fallbackParams: $fallbackParams
                    );

                    $fallbackCandidateNames = ['nitido_confirmacion_cita'];
                    $fallbackLangs = array_values(array_unique([$metaCreds['language'], 'es_CO', 'es', 'es_ES']));

                    foreach ($fallbackCandidateNames as $fbName) {
                        $fbCacheKey = !empty($metaCreds['phone_number_id'])
                            ? $this->buildMetaLangCacheKey($metaCreds['phone_number_id'], $fbName)
                            : null;
                        $fbCachedLang = $fbCacheKey ? $this->getCachedMetaTemplateLang($fbCacheKey) : null;
                        $fbLangsToTry = $fbCachedLang
                            ? array_values(array_unique(array_merge([$fbCachedLang], $fallbackLangs)))
                            : $fallbackLangs;

                        foreach ($fbLangsToTry as $fallbackLang) {
                            $fallbackRes = $this->sendTemplateViaMetaWithDetails(
                                phone: $sanitizedPhone,
                                templateName: $fbName,
                                bodyParameters: $fallbackDynamic,
                                languageCode: $fallbackLang,
                                tenant: $appointment->tenant,
                                buttonParameters: []
                            );

                            if ($fallbackRes['success']) {
                                if ($fbCacheKey) {
                                    $this->rememberMetaTemplateLang($fbCacheKey, $fallbackLang);
                                }
                                return true;
                            }

                            $fbCode = $fallbackRes['error_code'] ?? null;
                            if (!in_array((int) $fbCode, [132000, 132001, 132007, 132012], true)) {
                                break 2;
                            }
                        }
                    }
                }

                // Estrategia 3: Enviar mensaje de texto enriquecido (si hay ventana de 24h abierta)
                $textRes = $this->sendViaMetaWithDetails($sanitizedPhone, $message, $appointment->tenant);
                if ($textRes['success']) {
                    return true;
                }

                $this->lastDispatchError = $textRes['message'] ?? $this->lastDispatchError;
                $this->sendViaLog($sanitizedPhone, $message);
                return false;
            }

            if ($activeDriver === 'evolution') {
                return $this->sendViaEvolution($sanitizedPhone, $message);
            }

            return $this->sendViaLog($sanitizedPhone, $message);
        } catch (\Throwable $e) {
            Log::error("[WhatsApp Exception] Error enviando notificación ({$templateKey}) a {$sanitizedPhone}: " . $e->getMessage());
            $this->sendViaLog($sanitizedPhone, $message);
            return false;
        }
    }

    /**
     * Envío seguro con manejo de excepciones (nunca arroja error fatal).
     */
    public function sendTextMessageSafe(string $phone, string $message, ?Tenant $tenant = null): bool
    {
        try {
            return $this->sendTextMessage($phone, $message, $tenant);
        } catch (\Throwable $e) {
            Log::error("[WhatsApp Exception] Error enviando mensaje a {$phone}: " . $e->getMessage());
            $this->sendViaLog($phone, $message);
            return false;
        }
    }

    /**
     * Envía un mensaje de texto plano a un número de teléfono.
     */
    public function sendTextMessage(string $phone, string $message, ?Tenant $tenant = null): bool
    {
        if (!$this->enabled) {
            Log::info("[WhatsApp Disabled] Mensaje no enviado a {$phone}: {$message}");
            return true;
        }

        $sanitizedPhone = $this->sanitizePhoneNumber($phone);
        $activeDriver = $this->resolveDriver(null, $tenant);

        return match ($activeDriver) {
            'evolution' => $this->sendViaEvolution($sanitizedPhone, $message),
            'meta' => $this->sendViaMeta($sanitizedPhone, $message, $tenant),
            default => $this->sendViaLog($sanitizedPhone, $message),
        };
    }

    /**
     * Envía un mensaje con retorno detallado del resultado (útil para pruebas en UI y diagnósticos).
     */
    public function sendTextMessageWithDetails(string $phone, string $message, ?Tenant $tenant = null): array
    {
        if (!$this->enabled) {
            return [
                'success' => false,
                'message' => 'WhatsApp está deshabilitado en configuración (WHATSAPP_ENABLED=false).',
            ];
        }

        $sanitizedPhone = $this->sanitizePhoneNumber($phone);
        $activeDriver = $this->resolveDriver(null, $tenant);

        if ($activeDriver === 'evolution') {
            return $this->sendViaEvolutionWithDetails($sanitizedPhone, $message);
        }

        if ($activeDriver === 'meta') {
            return $this->sendViaMetaWithDetails($sanitizedPhone, $message, $tenant);
        }

        $sent = $this->sendViaLog($sanitizedPhone, $message);
        return [
            'success' => $sent,
            'message' => "Mensaje registrado en el log local para +{$sanitizedPhone} (driver: log).",
        ];
    }

    /**
     * Envío a través de Evolution API (Gateway QR / Baileys).
     */
    protected function sendViaEvolution(string $phone, string $message): bool
    {
        $result = $this->sendViaEvolutionWithDetails($phone, $message);
        return $result['success'];
    }

    /**
     * Obtiene la lista de URLs candidatas ordenadas por probabilidad de éxito.
     */
    public function getEvolutionCandidateUrls(): array
    {
        $baseUrl = $this->evolutionConfig['base_url'] ?? 'http://host.docker.internal:8085';

        return array_unique(array_filter([
            'http://host.docker.internal:8085',
            $baseUrl,
            str_replace([':8080', ':8085'], ':8085', $baseUrl),
            str_contains($baseUrl, 'localhost') ? str_replace('localhost', 'host.docker.internal', $baseUrl) : null,
            'http://localhost:8085',
            'http://host.docker.internal:8080',
            'http://localhost:8080',
        ]));
    }

    /**
     * Ejecuta el envío vía Evolution API con soporte dual v1/v2 y diagnóstico detallado.
     */
    public function sendViaEvolutionWithDetails(string $phone, string $message): array
    {
        $apiKey = $this->evolutionConfig['api_key'] ?? 'nuvex_evolution_key_2026';
        $instance = $this->evolutionConfig['instance_name'] ?? 'paola_estudio';
        $sanitizedPhone = $this->sanitizePhoneNumber($phone);

        // 1. Detectar la URL que realmente está respondiendo (cacheada en memoria para toda la corrida)
        $targetUrl = $this->resolvedEvolutionUrl;

        if (!$targetUrl) {
            $candidateUrls = $this->getEvolutionCandidateUrls();
            foreach ($candidateUrls as $url) {
                try {
                    $check = Http::withHeaders(['apikey' => $apiKey])
                        ->timeout(2)
                        ->withOptions(['connect_timeout' => 2])
                        ->get("{$url}/instance/connectionState/{$instance}");
                    if ($check->successful()) {
                        $targetUrl = $url;
                        $this->resolvedEvolutionUrl = $url;
                        break;
                    }
                } catch (\Throwable $e) {
                    // Siguiente candidato
                }
            }
        }

        if (!$targetUrl) {
            $targetUrl = 'http://host.docker.internal:8085';
        }

        $endpoint = "{$targetUrl}/message/sendText/{$instance}";

        // 2. Variantes de payload aceptadas por Evolution API v2 y Baileys
        $payloadVariants = [
            // Variante 1: Formato directo sin delay artificial (rápido e inmediato)
            [
                'number' => $sanitizedPhone,
                'text' => $message,
                'linkPreview' => false,
            ],
            // Variante 2: Anidado textMessage Evolution API v2
            [
                'number' => $sanitizedPhone,
                'textMessage' => [
                    'text' => $message,
                ],
            ],
            // Variante 3: Texto plano mínimo
            [
                'number' => $sanitizedPhone,
                'text' => $message,
            ],
            // Variante 4: Con sufijo WhatsApp JID
            [
                'number' => "{$sanitizedPhone}@s.whatsapp.net",
                'text' => $message,
            ],
        ];

        // Priorizar la variante que ya funcionó en esta instancia
        $variantOrder = array_keys($payloadVariants);
        if ($this->resolvedEvolutionVariantIndex !== null && isset($payloadVariants[$this->resolvedEvolutionVariantIndex])) {
            $variantOrder = array_values(array_unique(array_merge([$this->resolvedEvolutionVariantIndex], $variantOrder)));
        }

        $lastError = 'No se obtuvo respuesta exitosa de Evolution API';
        $lastStatus = 500;

        foreach ($variantOrder as $idx) {
            $payload = $payloadVariants[$idx];
            try {
                $response = Http::withHeaders([
                    'apikey' => $apiKey,
                    'Content-Type' => 'application/json',
                ])->timeout(10)->withOptions(['connect_timeout' => 4])->post($endpoint, $payload);

                if ($response->successful()) {
                    $this->resolvedEvolutionUrl = $targetUrl;
                    $this->resolvedEvolutionVariantIndex = $idx;
                    Log::info("[WhatsApp Evolution] Mensaje enviado a {$sanitizedPhone} vía {$targetUrl} (variante {$idx}): " . substr($message, 0, 50) . "...");
                    return [
                        'success' => true,
                        'message' => "Mensaje enviado exitosamente a +{$sanitizedPhone}.",
                        'url' => $targetUrl,
                        'data' => $response->json(),
                    ];
                }

                $body = $response->json() ?? $response->body();
                $errorMsg = is_array($body)
                    ? ($body['response']['message'][0] ?? $body['message'] ?? $body['error'] ?? json_encode($body))
                    : (string) $body;

                $lastError = "{$targetUrl} HTTP {$response->status()}: {$errorMsg}";
                $lastStatus = $response->status();
                Log::warning("[WhatsApp Evolution] Intento payload variante {$idx} falló en {$endpoint} ({$response->status()}): " . (is_string($body) ? $body : json_encode($body)));

                // Si el error es de autenticación o instancia inexistente, no reintentar más variantes
                if (in_array($response->status(), [401, 403, 404], true)) {
                    break;
                }
            } catch (\Throwable $e) {
                $lastError = "{$targetUrl}: " . $e->getMessage();
                $this->resolvedEvolutionUrl = null;
                Log::warning("[WhatsApp Evolution] Excepción al enviar a {$endpoint}: " . $e->getMessage());
                // Error de red/timeout contra el servidor: abortar variantes restantes para no multiplicar el bloqueo
                break;
            }
        }

        $this->lastDispatchError = $lastError;

        // Si fallaron los intentos, registrar en log de respaldo
        $this->sendViaLog($sanitizedPhone, $message);

        return [
            'success' => false,
            'message' => "No se pudo enviar el mensaje. Detalle: {$lastError}",
            'status' => $lastStatus,
        ];
    }

    /**
     * Envío de mensaje de texto libre a través de Meta Cloud API.
     */
    protected function sendViaMeta(string $phone, string $message, ?Tenant $tenant = null): bool
    {
        $res = $this->sendViaMetaWithDetails($phone, $message, $tenant);
        return $res['success'];
    }

    /**
     * Cliente HTTP optimizado para Meta Graph API (fuerza IPv4 para evitar error cURL 7 en Docker Alpine).
     */
    protected function metaHttp(?string $token = null, int $timeout = 12): \Illuminate\Http\Client\PendingRequest
    {
        $request = Http::acceptJson()
            ->timeout($timeout)
            ->withOptions([
                'force_ip_resolve' => 'v4',
                'connect_timeout' => min($timeout, 8),
            ]);

        if (! empty($token)) {
            $request->withToken($token);
        }

        return $request;
    }

    /**
     * Envío de mensaje de texto libre a través de Meta Cloud API con diagnóstico detallado.
     */
    public function sendViaMetaWithDetails(string $phone, string $message, ?Tenant $tenant = null): array
    {
        $creds = $this->resolveMetaCredentials(null, $tenant);
        $apiUrl = $creds['api_url'];
        $phoneId = $creds['phone_number_id'];
        $token = $creds['access_token'];
        $sanitizedPhone = $this->sanitizePhoneNumber($phone);

        if (empty($phoneId) || empty($token)) {
            $msg = 'Faltan credenciales de Meta Cloud API (WHATSAPP_PHONE_NUMBER_ID o WHATSAPP_ACCESS_TOKEN).';
            Log::warning("[WhatsApp Meta] {$msg}");
            $this->sendViaLog($sanitizedPhone, $message);
            return [
                'success' => false,
                'message' => $msg,
                'error_code' => 'MISSING_CREDENTIALS',
            ];
        }

        $endpoint = "{$apiUrl}/{$phoneId}/messages";
        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $sanitizedPhone,
            'type' => 'text',
            'text' => [
                'preview_url' => true,
                'body' => $message,
            ],
        ];

        try {
            $response = $this->metaHttp($token, 12)->post($endpoint, $payload);

            $json = $response->json() ?? [];

            if ($response->successful()) {
                $wamid = $json['messages'][0]['id'] ?? 'OK';
                Log::info("[WhatsApp Meta] Mensaje de texto enviado a +{$sanitizedPhone} (wamid: {$wamid}).");
                return [
                    'success' => true,
                    'message' => "Mensaje enviado exitosamente a +{$sanitizedPhone} vía Meta Cloud API (ID: {$wamid}).",
                    'wamid' => $wamid,
                    'data' => $json,
                ];
            }

            $parsedError = $this->formatMetaError($response->status(), $json);
            Log::warning("[WhatsApp Meta] Error HTTP {$response->status()} enviando texto a +{$sanitizedPhone}: {$parsedError['message']}");
            return $parsedError;
        } catch (\Throwable $e) {
            Log::error("[WhatsApp Meta] Excepción enviando texto a +{$sanitizedPhone}: " . $e->getMessage());
            return [
                'success' => false,
                'message' => 'Excepción de red al conectar con Meta Graph API: ' . $e->getMessage(),
                'error_code' => 'NETWORK_EXCEPTION',
            ];
        }
    }

    /**
     * Envía un mensaje interactivo con Botones de Respuesta Rápida (máximo 3 botones) vía Meta Cloud API.
     * Solo válido dentro de la ventana de servicio gratuita de 24h abierta por el cliente.
     *
     * @param array<int, array{id: string, title: string}> $buttons
     */
    public function sendInteractiveButtonsViaMeta(
        string $phone,
        string $bodyText,
        array $buttons,
        ?Tenant $tenant = null,
        ?string $footerText = null
    ): array {
        $sanitizedPhone = $this->sanitizePhoneNumber($phone);

        if (!$this->enabled) {
            Log::info("[WhatsApp Bot Disabled][Buttons] a +{$sanitizedPhone}: {$bodyText}");
            return ['success' => true, 'wamid' => null, 'simulated' => true];
        }

        $creds = $this->resolveMetaCredentials(null, $tenant);
        if (empty($creds['phone_number_id']) || empty($creds['access_token'])) {
            Log::warning("[WhatsApp Meta][Interactive] Credenciales faltantes; registrando en log para +{$sanitizedPhone}.");
            $this->sendViaLog($sanitizedPhone, $bodyText);
            return ['success' => false, 'error_code' => 'MISSING_CREDENTIALS'];
        }

        $formattedButtons = [];
        foreach (array_slice($buttons, 0, 3) as $btn) {
            $id = mb_substr(trim((string) ($btn['id'] ?? '')), 0, 256);
            $title = mb_substr(trim((string) ($btn['title'] ?? '')), 0, 20);
            if ($id !== '' && $title !== '') {
                $formattedButtons[] = [
                    'type' => 'reply',
                    'reply' => [
                        'id' => $id,
                        'title' => $title,
                    ],
                ];
            }
        }

        if (empty($formattedButtons)) {
            return $this->sendViaMetaWithDetails($sanitizedPhone, $bodyText, $tenant);
        }

        $interactive = [
            'type' => 'button',
            'body' => ['text' => mb_substr($bodyText, 0, 1024)],
            'action' => ['buttons' => $formattedButtons],
        ];
        if (!empty($footerText)) {
            $interactive['footer'] = ['text' => mb_substr($footerText, 0, 60)];
        }

        $endpoint = "{$creds['api_url']}/{$creds['phone_number_id']}/messages";
        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $sanitizedPhone,
            'type' => 'interactive',
            'interactive' => $interactive,
        ];

        try {
            $response = $this->metaHttp($creds['access_token'], 12)->post($endpoint, $payload);
            $json = $response->json() ?? [];

            if ($response->successful()) {
                $wamid = $json['messages'][0]['id'] ?? null;
                Log::info("[WhatsApp Meta][Buttons] Enviado a +{$sanitizedPhone} (wamid: " . ($wamid ?: 'OK') . ").");
                return ['success' => true, 'wamid' => $wamid, 'data' => $json];
            }

            $parsed = $this->formatMetaError($response->status(), $json);
            Log::warning("[WhatsApp Meta][Buttons] Error HTTP {$response->status()} a +{$sanitizedPhone}: {$parsed['message']}");
            return $parsed;
        } catch (\Throwable $e) {
            Log::error("[WhatsApp Meta][Buttons] Excepción a +{$sanitizedPhone}: " . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage(), 'error_code' => 'NETWORK_EXCEPTION'];
        }
    }

    /**
     * Envía un mensaje interactivo tipo Lista (hasta 10 filas) vía Meta Cloud API.
     *
     * @param array<int, array{title: string, rows: array<int, array{id: string, title: string, description?: string}>}> $sections
     */
    public function sendInteractiveListViaMeta(
        string $phone,
        string $bodyText,
        string $buttonLabel,
        array $sections,
        ?Tenant $tenant = null,
        ?string $headerText = null,
        ?string $footerText = null
    ): array {
        $sanitizedPhone = $this->sanitizePhoneNumber($phone);

        if (!$this->enabled) {
            Log::info("[WhatsApp Bot Disabled][List] a +{$sanitizedPhone}: {$bodyText}");
            return ['success' => true, 'wamid' => null, 'simulated' => true];
        }

        $creds = $this->resolveMetaCredentials(null, $tenant);
        if (empty($creds['phone_number_id']) || empty($creds['access_token'])) {
            Log::warning("[WhatsApp Meta][List] Credenciales faltantes; registrando en log para +{$sanitizedPhone}.");
            $this->sendViaLog($sanitizedPhone, $bodyText);
            return ['success' => false, 'error_code' => 'MISSING_CREDENTIALS'];
        }

        $formattedSections = [];
        $totalRows = 0;
        foreach ($sections as $section) {
            $rows = [];
            foreach ($section['rows'] ?? [] as $row) {
                if ($totalRows >= 10) {
                    break 2;
                }
                $rowId = mb_substr(trim((string) ($row['id'] ?? '')), 0, 200);
                $rowTitle = mb_substr(trim((string) ($row['title'] ?? '')), 0, 24);
                if ($rowId === '' || $rowTitle === '') {
                    continue;
                }
                $item = [
                    'id' => $rowId,
                    'title' => $rowTitle,
                ];
                if (!empty($row['description'])) {
                    $item['description'] = mb_substr(trim((string) $row['description']), 0, 72);
                }
                $rows[] = $item;
                $totalRows++;
            }

            if (!empty($rows)) {
                $formattedSections[] = [
                    'title' => mb_substr(trim((string) ($section['title'] ?? 'Opciones')), 0, 24),
                    'rows' => $rows,
                ];
            }
        }

        if (empty($formattedSections)) {
            return $this->sendViaMetaWithDetails($sanitizedPhone, $bodyText, $tenant);
        }

        $interactive = [
            'type' => 'list',
            'body' => ['text' => mb_substr($bodyText, 0, 1024)],
            'action' => [
                'button' => mb_substr(trim($buttonLabel) ?: 'Ver opciones', 0, 20),
                'sections' => $formattedSections,
            ],
        ];
        if (!empty($headerText)) {
            $interactive['header'] = ['type' => 'text', 'text' => mb_substr($headerText, 0, 60)];
        }
        if (!empty($footerText)) {
            $interactive['footer'] = ['text' => mb_substr($footerText, 0, 60)];
        }

        $endpoint = "{$creds['api_url']}/{$creds['phone_number_id']}/messages";
        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $sanitizedPhone,
            'type' => 'interactive',
            'interactive' => $interactive,
        ];

        try {
            $response = $this->metaHttp($creds['access_token'], 12)->post($endpoint, $payload);
            $json = $response->json() ?? [];

            if ($response->successful()) {
                $wamid = $json['messages'][0]['id'] ?? null;
                Log::info("[WhatsApp Meta][List] Enviado a +{$sanitizedPhone} (wamid: " . ($wamid ?: 'OK') . ").");
                return ['success' => true, 'wamid' => $wamid, 'data' => $json];
            }

            $parsed = $this->formatMetaError($response->status(), $json);
            Log::warning("[WhatsApp Meta][List] Error HTTP {$response->status()} a +{$sanitizedPhone}: {$parsed['message']}");
            return $parsed;
        } catch (\Throwable $e) {
            Log::error("[WhatsApp Meta][List] Excepción a +{$sanitizedPhone}: " . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage(), 'error_code' => 'NETWORK_EXCEPTION'];
        }
    }

    /**
     * Envía una Plantilla Oficial aprobada en Meta Cloud API (type = "template").
     * Indispensable para notificaciones iniciadas por el negocio fuera de la ventana de 24 horas.
     */
    public function sendTemplateViaMetaWithDetails(
        string $phone,
        string $templateName,
        array $bodyParameters = [],
        ?string $languageCode = null,
        ?Tenant $tenant = null,
        array $buttonParameters = []
    ): array {
        $creds = $this->resolveMetaCredentials(null, $tenant);
        $apiUrl = $creds['api_url'];
        $phoneId = $creds['phone_number_id'];
        $token = $creds['access_token'];
        $lang = $languageCode ?: ($templateName === 'hello_world' ? 'en_US' : $creds['language']);
        $sanitizedPhone = $this->sanitizePhoneNumber($phone);

        if (empty($phoneId) || empty($token)) {
            if (config('whatsapp.driver') === 'log' || config('app.env') === 'testing') {
                Log::info("[WhatsApp Log/Testing] Plantilla '{$templateName}' enviada a +{$sanitizedPhone}.", [
                    'params' => $bodyParameters,
                ]);
                return [
                    'success' => true,
                    'message' => "Plantilla '{$templateName}' simulada exitosamente a +{$sanitizedPhone}.",
                    'wamid' => 'SIMULATED_' . uniqid(),
                ];
            }

            $msg = 'Faltan credenciales de Meta Cloud API (WHATSAPP_PHONE_NUMBER_ID o WHATSAPP_ACCESS_TOKEN).';
            Log::warning("[WhatsApp Meta] {$msg}");
            return [
                'success' => false,
                'message' => $msg,
                'error_code' => 'MISSING_CREDENTIALS',
            ];
        }

        $templatePayload = [
            'name' => trim($templateName),
            'language' => [
                'code' => trim($lang),
            ],
        ];

        $components = [];

        if (!empty($bodyParameters)) {
            $formattedParams = [];
            foreach ($bodyParameters as $param) {
                // Meta no permite saltos de línea (\n), tabulaciones (\t) ni más de 4 espacios seguidos dentro de parámetros de plantilla
                $cleanText = preg_replace('/[\r\n\t]+/', ' ', (string) $param);
                $cleanText = preg_replace('/\s{2,}/', ' ', trim($cleanText));
                $formattedParams[] = [
                    'type' => 'text',
                    'text' => mb_substr($cleanText ?: '-', 0, 1024),
                ];
            }

            $components[] = [
                'type' => 'body',
                'parameters' => $formattedParams,
            ];
        }

        if (!empty($buttonParameters)) {
            foreach ($buttonParameters as $btnIdx => $btnVal) {
                $components[] = [
                    'type' => 'button',
                    'sub_type' => 'url',
                    'index' => (string) $btnIdx,
                    'parameters' => [
                        [
                            'type' => 'text',
                            'text' => (string) $btnVal,
                        ],
                    ],
                ];
            }
        }

        if (!empty($components)) {
            $templatePayload['components'] = $components;
        }

        $endpoint = "{$apiUrl}/{$phoneId}/messages";
        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $sanitizedPhone,
            'type' => 'template',
            'template' => $templatePayload,
        ];

        try {
            $response = $this->metaHttp($token, 12)->post($endpoint, $payload);

            $json = $response->json() ?? [];

            if ($response->successful()) {
                $wamid = $json['messages'][0]['id'] ?? 'OK';
                $this->lastDispatchMessageId = ($wamid && $wamid !== 'OK') ? (string) $wamid : null;
                Log::info("[WhatsApp Meta] Plantilla '{$templateName}' ({$lang}) enviada a +{$sanitizedPhone} (wamid: {$wamid}).");
                return [
                    'success' => true,
                    'message' => "Plantilla '{$templateName}' enviada exitosamente a +{$sanitizedPhone} vía Meta Cloud API (ID: {$wamid}).",
                    'wamid' => $wamid,
                    'data' => $json,
                ];
            }

            // Si la plantilla requiere botón dinámico URL y no se incluyó, auto-reintentar con el ID/número de cita
            $errorDetails = $json['error']['error_data']['details'] ?? '';
            if (str_contains($errorDetails, 'Button at index 0 of type Url requires a parameter') && empty($buttonParameters)) {
                $fallbackBtn = $bodyParameters[1] ?? '1';
                Log::info("[WhatsApp Meta] Reintentando plantilla '{$templateName}' con parámetro de botón URL index 0 ({$fallbackBtn})...");
                return $this->sendTemplateViaMetaWithDetails(
                    $phone,
                    $templateName,
                    $bodyParameters,
                    $languageCode,
                    $tenant,
                    [$fallbackBtn]
                );
            }

            // Si la plantilla NO tiene botones y se enviaron parámetros de botón por error (#100 Invalid parameter), auto-reintentar sin botones
            if (!empty($buttonParameters) && ($response->status() === 400 && (str_contains($errorDetails, 'parameter') || str_contains($errorDetails, 'button') || str_contains($json['error']['message'] ?? '', '(#100)')))) {
                Log::info("[WhatsApp Meta] Reintentando plantilla '{$templateName}' sin parámetros de botón...");
                return $this->sendTemplateViaMetaWithDetails(
                    $phone,
                    $templateName,
                    $bodyParameters,
                    $languageCode,
                    $tenant,
                    []
                );
            }

            // Si el número de parámetros no coincide con la plantilla aprobada en Meta (error #132000), auto-adaptar
            if (preg_match('/number of localizable_params \((\d+)\) does not match the expected number of params \((\d+)\)/', $errorDetails, $paramMatches)) {
                $actualCount = (int) $paramMatches[1];
                $expectedCount = (int) $paramMatches[2];
                Log::info("[WhatsApp Meta] Auto-adaptando parámetros para '{$templateName}' (enviados: {$actualCount}, esperados por Meta: {$expectedCount})...");

                $adapted = $bodyParameters;
                if ($expectedCount === 5 && count($adapted) === 7) {
                    // Si Meta aún tiene la versión de 5 parámetros aprobada
                    $adapted = [
                        $bodyParameters[0] ?? 'Cliente',
                        'Cita',
                        $bodyParameters[1] ?? 'Servicio',
                        ($bodyParameters[3] ?? '') . ' a las ' . ($bodyParameters[4] ?? ''),
                        $bodyParameters[6] ?? url('/'),
                    ];
                    return $this->sendTemplateViaMetaWithDetails($phone, $templateName, $adapted, $languageCode, $tenant, $buttonParameters);
                } elseif ($expectedCount === 7 && count($adapted) === 5) {
                    // Si Meta ya aprobó la versión de 7 parámetros
                    $adapted = [
                        $bodyParameters[0] ?? 'Cliente',
                        $bodyParameters[2] ?? 'Servicio',
                        $bodyParameters[2] ?? 'Servicio',
                        $bodyParameters[3] ?? 'Hoy',
                        '09:00',
                        'La Belle Nails Bogotá • Paola Aguilera',
                        $bodyParameters[4] ?? url('/'),
                    ];
                    return $this->sendTemplateViaMetaWithDetails($phone, $templateName, $adapted, $languageCode, $tenant, $buttonParameters);
                } elseif ($templateName === 'cita_recibida' && $expectedCount === 5 && count($adapted) === 6) {
                    // Si Meta aún tiene la versión anterior de 5 parámetros (fecha y hora juntas)
                    $adapted = [
                        $bodyParameters[0] ?? 'Cliente',
                        $bodyParameters[1] ?? 'Servicio',
                        ($bodyParameters[2] ?? '') . ' a las ' . ($bodyParameters[3] ?? ''),
                        $bodyParameters[4] ?? '$0 COP',
                        $bodyParameters[5] ?? url('/'),
                    ];
                    return $this->sendTemplateViaMetaWithDetails($phone, $templateName, $adapted, $languageCode, $tenant, $buttonParameters);
                } elseif ($templateName === 'cita_recibida' && $expectedCount === 6 && count($adapted) === 5) {
                    // Si Meta ya aprobó la nueva versión de 6 parámetros (fecha y hora separadas)
                    $adapted = [
                        $bodyParameters[0] ?? 'Cliente',
                        $bodyParameters[1] ?? 'Servicio',
                        $bodyParameters[2] ?? 'Fecha',
                        '09:00',
                        $bodyParameters[3] ?? '$0 COP',
                        $bodyParameters[4] ?? url('/'),
                    ];
                    return $this->sendTemplateViaMetaWithDetails($phone, $templateName, $adapted, $languageCode, $tenant, $buttonParameters);
                } elseif ($templateName === 'cita_pendiente_confirmacion' && $expectedCount === 6 && count($adapted) === 5) {
                    // Compatibilidad temporal si Meta aún tiene aprobada la versión de 6 parámetros
                    $adapted[] = url('/');
                    return $this->sendTemplateViaMetaWithDetails($phone, $templateName, $adapted, $languageCode, $tenant, $buttonParameters);
                } elseif ($templateName === 'cita_pendiente_confirmacion' && $expectedCount === 5 && count($adapted) === 6) {
                    // Si Meta ya aprobó la versión sin enlace (5 parámetros)
                    $adapted = array_slice($adapted, 0, 5);
                    return $this->sendTemplateViaMetaWithDetails($phone, $templateName, $adapted, $languageCode, $tenant, $buttonParameters);
                } elseif ($expectedCount === 5 && count($adapted) === 4) {
                    array_splice($adapted, 1, 0, ['Cita']);
                    return $this->sendTemplateViaMetaWithDetails($phone, $templateName, $adapted, $languageCode, $tenant, $buttonParameters);
                } elseif ($expectedCount === 4 && count($adapted) === 5) {
                    array_splice($adapted, 1, 1);
                    return $this->sendTemplateViaMetaWithDetails($phone, $templateName, $adapted, $languageCode, $tenant, $buttonParameters);
                }
            }

            $parsedError = $this->formatMetaError($response->status(), $json);
            Log::warning("[WhatsApp Meta] Error HTTP {$response->status()} enviando plantilla '{$templateName}' a +{$sanitizedPhone}: {$parsedError['message']}");
            return $parsedError;
        } catch (\Throwable $e) {
            Log::error("[WhatsApp Meta] Excepción enviando plantilla '{$templateName}' a +{$sanitizedPhone}: " . $e->getMessage());
            return [
                'success' => false,
                'message' => 'Excepción de red al conectar con Meta Graph API: ' . $e->getMessage(),
                'error_code' => 'NETWORK_EXCEPTION',
            ];
        }
    }

    /**
     * Consulta en vivo el estado del número y cuenta en Meta Graph API.
     */
    public function getMetaAccountStatus(?Tenant $tenant = null): array
    {
        $creds = $this->resolveMetaCredentials(null, $tenant);
        $apiUrl = $creds['api_url'];
        $phoneId = $creds['phone_number_id'];
        $token = $creds['access_token'];

        if (empty($phoneId) || empty($token)) {
            return [
                'connected' => false,
                'state' => 'unconfigured',
                'message' => 'Falta configurar WHATSAPP_PHONE_NUMBER_ID y WHATSAPP_ACCESS_TOKEN en .env o en el panel SuperAdmin.',
            ];
        }

        try {
            $response = $this->metaHttp($token, 12)->get("{$apiUrl}/{$phoneId}", [
                'fields' => 'id,display_phone_number,verified_name,quality_rating,code_verification_status,name_status',
            ]);

            $json = $response->json() ?? [];

            if ($response->successful() && !empty($json['id'])) {
                return [
                    'connected' => true,
                    'state' => 'connected',
                    'phone_number_id' => $json['id'],
                    'display_phone_number' => $json['display_phone_number'] ?? 'No disponible',
                    'verified_name' => $json['verified_name'] ?? 'WhatsApp Business API',
                    'quality_rating' => $json['quality_rating'] ?? 'GREEN',
                    'code_verification_status' => $json['code_verification_status'] ?? 'VERIFIED',
                    'message' => 'Conectado correctamente a Meta WhatsApp Cloud API.',
                ];
            }

            $parsed = $this->formatMetaError($response->status(), $json);
            return [
                'connected' => false,
                'state' => 'error',
                'message' => $parsed['message'],
                'error_code' => $parsed['error_code'] ?? $response->status(),
            ];
        } catch (\Throwable $e) {
            return [
                'connected' => false,
                'state' => 'unreachable',
                'message' => 'Error conectando a Meta Graph API: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Consulta las plantillas oficiales registradas y aprobadas en la WABA de Meta.
     */
    public function getMetaTemplates(?Tenant $tenant = null): array
    {
        $creds = $this->resolveMetaCredentials(null, $tenant);
        $apiUrl = $creds['api_url'];
        $wabaId = $creds['waba_id'];
        $token = $creds['access_token'];

        if (empty($wabaId) || empty($token)) {
            return [
                'success' => false,
                'message' => 'Falta WABA ID o Access Token para consultar las plantillas en Meta.',
                'templates' => [],
            ];
        }

        try {
            $response = $this->metaHttp($token, 10)->get("{$apiUrl}/{$wabaId}/message_templates", [
                'limit' => 50,
            ]);

            if ($response->successful()) {
                $data = $response->json()['data'] ?? [];
                return [
                    'success' => true,
                    'templates' => $data,
                ];
            }

            $parsed = $this->formatMetaError($response->status(), $response->json());
            return [
                'success' => false,
                'message' => $parsed['message'],
                'templates' => [],
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => 'Excepción conectando con Meta: ' . $e->getMessage(),
                'templates' => [],
            ];
        }
    }

    /**
     * Catálogo maestro de definiciones de plantillas oficiales del sistema.
     * 100% alineado con Meta WhatsApp Cloud API y PLANTILLAS_WHATSAPP_META.md.
     */
    public function getDefaultTemplatesDefinitions(): array
    {
        return [
            'nitido_confirmacion_cita' => [
                'key' => 'nitido_confirmacion_cita',
                'name' => 'nitido_confirmacion_cita',
                'display_name' => 'NÍTIDO · Confirmación de Reserva',
                'description' => 'Se envía al cliente apenas agenda su fecha de lavado de casco.',
                'category' => 'UTILITY',
                'language' => 'es_CO',
                'body' => "Reserva confirmada en NÍTIDO.\n\nHola {{1}}, tu lavado de casco ha quedado programado:\n\nServicio: {{2}}\nFecha de recogida: {{3}} (a partir de las {{4}})\nCentro: {{5}}\n\nPor este mismo chat coordinaremos la hora exacta de recogida y entrega de tu casco. Consulta tu resumen aquí:\n{{6}}\n\nSé imparable, con tu casco como nuevo.",
                'samples' => [
                    'Carlos',
                    'Lavado Integral Nítido',
                    'jueves 24 de diciembre',
                    '5:00 PM',
                    'NÍTIDO (Bogotá)',
                    'https://nitido.nuvex-tecnologia.com/reserva/confirmacion/NT-261224-8HZN',
                ],
                'variable_keys' => ['apodo', 'servicio', 'fecha', 'hora', 'lugar', 'link_comprobante'],
                'trigger' => 'Inmediatamente al confirmar una reserva de lavado de casco.',
            ],
            'nitido_alerta_nueva_cita' => [
                'key' => 'nitido_alerta_nueva_cita',
                'name' => 'nitido_alerta_nueva_cita',
                'display_name' => 'NÍTIDO · Alerta de Nueva Reserva (Admin)',
                'description' => 'Aviso interno a tu WhatsApp (310 608 0402) cada vez que un cliente reserva un lavado.',
                'category' => 'UTILITY',
                'language' => 'es_CO',
                'body' => "Nueva reserva en NÍTIDO.\nCliente: {{1}} (WhatsApp: {{2}})\nServicio: {{3}}\nFecha de recogida: {{4}}\n\nGestiona el cupo en el panel:\n{{5}}\n\nNÍTIDO · Panel Administrativo.",
                'samples' => [
                    'Carlos Méndez',
                    '3106080402',
                    'Lavado Integral Nítido',
                    'jueves 24 de diciembre a partir de las 5:00 PM',
                    'https://nitido.nuvex-tecnologia.com/admin/appointments',
                ],
                'variable_keys' => ['cliente', 'telefono_cliente', 'servicio', 'fecha_hora', 'link_admin'],
                'trigger' => 'Al registrarse cualquier nueva reserva en el portal.',
            ],
            'nitido_recordatorio_24h' => [
                'key' => 'nitido_recordatorio_24h',
                'name' => 'nitido_recordatorio_24h',
                'display_name' => 'NÍTIDO · Recordatorio de Recogida (24h)',
                'description' => 'Recordatorio enviado un día antes para que el cliente tenga listo su casco y coordine la recogida desde las 5:00 PM.',
                'category' => 'UTILITY',
                'language' => 'es_CO',
                'body' => "Recordatorio de tu lavado en NÍTIDO.\n\nHola {{1}}, te recordamos tu servicio programado para mañana:\n\nServicio: {{2}}\nFecha: {{3}} (recogida a partir de las {{4}})\n\nConfirma tu recogida o consulta los detalles aquí:\n{{5}}\n\nSi necesitas reprogramar, escríbenos por este mismo chat.",
                'samples' => [
                    'Carlos',
                    'Lavado Integral Nítido',
                    'jueves 24 de diciembre',
                    '5:00 PM',
                    'https://nitido.nuvex-tecnologia.com/reserva/confirmar/NT-261224-8HZN?token=xyz123',
                ],
                'variable_keys' => ['apodo', 'servicio', 'fecha', 'hora', 'link_confirmacion'],
                'buttons' => [
                    [
                        'type' => 'URL',
                        'text' => 'Confirmar Recogida',
                        'url' => 'https://nitido.nuvex-tecnologia.com/reserva/confirmar/{{1}}',
                        'example' => ['NT-261224-8HZN?token=xyz123'],
                    ],
                ],
                'trigger' => 'Envío automático 24 horas antes de la fecha programada.',
            ],
            'nitido_cita_reagendada' => [
                'key' => 'nitido_cita_reagendada',
                'name' => 'nitido_cita_reagendada',
                'display_name' => 'NÍTIDO · Fecha Reprogramada',
                'description' => 'Notificación cuando se cambia la fecha de recogida del casco.',
                'category' => 'UTILITY',
                'language' => 'es_CO',
                'body' => "Hola {{1}}, tu servicio de {{2}} en NÍTIDO ha sido reprogramado para el {{3}} (fecha anterior: {{4}}).\n\nConsulta tu reserva actualizada aquí:\n{{5}}\n\nCoordinaremos contigo por este chat la recogida de tu casco.",
                'samples' => [
                    'Carlos',
                    'Lavado Integral Nítido',
                    'viernes 25 de diciembre a partir de las 5:00 PM',
                    'jueves 24 de diciembre a partir de las 5:00 PM',
                    'https://nitido.nuvex-tecnologia.com/reserva/confirmacion/NT-261224-8HZN',
                ],
                'variable_keys' => ['apodo', 'servicio', 'fecha_hora', 'horario_previo', 'link_comprobante'],
                'trigger' => 'Al reprogramar la fecha desde el panel administrativo o portal.',
            ],
            'nitido_cita_cancelada' => [
                'key' => 'nitido_cita_cancelada',
                'name' => 'nitido_cita_cancelada',
                'display_name' => 'NÍTIDO · Reserva Cancelada',
                'description' => 'Aviso enviado al cliente cuando se cancela la reserva y se libera el cupo.',
                'category' => 'UTILITY',
                'language' => 'es_CO',
                'body' => "Hola {{1}}, te confirmamos que tu reserva de {{2}} programada para el {{3}} ha sido cancelada.\n\nMotivo: {{4}}\n\nCuando quieras agendar nuevamente el lavado de tu casco, puedes hacerlo aquí:\n{{5}}\n\nGracias por contar con NÍTIDO.",
                'samples' => [
                    'Carlos',
                    'Lavado Integral Nítido',
                    'jueves 24 de diciembre',
                    'Cancelación solicitada por el cliente',
                    'https://nitido.nuvex-tecnologia.com',
                ],
                'variable_keys' => ['apodo', 'servicio', 'fecha_hora', 'motivo', 'link_portal'],
                'trigger' => 'Al cancelar una reserva desde el portal o el panel administrativo.',
            ],
            'nitido_calificar_servicio' => [
                'key' => 'nitido_calificar_servicio',
                'name' => 'nitido_calificar_servicio',
                'display_name' => 'NÍTIDO · Calificar Servicio Completado',
                'description' => 'Se envía automáticamente al cliente cuando su cita cambia a estado Completado para que califique el servicio y deje un comentario.',
                'category' => 'UTILITY',
                'language' => 'es_CO',
                'body' => "Hola {{1}}, tu servicio de {{2}} en {{3}} ha sido completado.\n\nNos encantaría conocer tu opinión. Toma menos de 1 minuto calificar tu experiencia y dejarnos tu comentario aquí:\n{{4}}\n\nGracias por confiar en nosotros.",
                'samples' => [
                    'Carlos',
                    'Lavado Integral Nítido',
                    'NÍTIDO',
                    'https://nitido.nuvex-tecnologia.com/calificar/NT-261224-8HZN?token=xyz123',
                ],
                'variable_keys' => ['apodo', 'servicio', 'salon', 'link_calificacion'],
                'trigger' => 'Automáticamente al marcar una cita como Completado.',
            ],
            'nitido_reactivacion_cascos' => [
                'key' => 'nitido_reactivacion_cascos',
                'name' => 'nitido_reactivacion_cascos',
                'display_name' => 'NÍTIDO · Recordatorio de Re-lavado (30 días)',
                'description' => 'Mensaje de fidelización para clientes que lavaron su casco hace más de 30 días.',
                'category' => 'MARKETING',
                'language' => 'es_CO',
                'body' => "Hola {{1}}, hace un mes dejamos tu casco impecable en {{2}}.\n\nPara mantenerlo fresco, desinfectado y libre de malos olores, agenda tu próximo lavado aquí:\n{{3}}\n\nSé imparable, con tu casco como nuevo.",
                'samples' => [
                    'Carlos',
                    'NÍTIDO',
                    'https://nitido.nuvex-tecnologia.com',
                ],
                'variable_keys' => ['apodo', 'salon', 'link_portal'],
                'trigger' => 'Campañas de difusión a clientes con más de 30 días desde su último lavado.',
            ],
        ];
    }

    /**
     * Diccionario semántico de variables dinámicas disponibles para personalización.
     */
    public function getAvailableVariables(): array
    {
        return [
            ['key' => 'apodo', 'label' => 'Nombre Corto / Apodo del Cliente', 'sample' => 'Carlos', 'token' => '{{apodo}}'],
            ['key' => 'cliente', 'label' => 'Nombre Completo del Cliente', 'sample' => 'Carlos Méndez', 'token' => '{{cliente}}'],
            ['key' => 'salon', 'label' => 'Nombre de la Marca', 'sample' => 'NÍTIDO', 'token' => '{{salon}}'],
            ['key' => 'lugar', 'label' => 'Centro y Ciudad', 'sample' => 'NÍTIDO (Bogotá)', 'token' => '{{lugar}}'],
            ['key' => 'link_portal', 'label' => 'Enlace del Portal de Reservas', 'sample' => 'https://nitido.nuvex-tecnologia.com', 'token' => '{{link_portal}}'],
            ['key' => 'servicio', 'label' => 'Servicio de Lavado', 'sample' => 'Lavado Integral Nítido', 'token' => '{{servicio}}'],
            ['key' => 'fecha', 'label' => 'Fecha de Recogida', 'sample' => 'jueves 24 de diciembre', 'token' => '{{fecha}}'],
            ['key' => 'hora', 'label' => 'Hora de Inicio Recogida', 'sample' => '5:00 PM', 'token' => '{{hora}}'],
            ['key' => 'fecha_hora', 'label' => 'Fecha y Referencia Horaria', 'sample' => 'jueves 24 de diciembre a partir de las 5:00 PM', 'token' => '{{fecha_hora}}'],
            ['key' => 'precio_total', 'label' => 'Valor del Servicio', 'sample' => '$30.000 COP', 'token' => '{{precio_total}}'],
            ['key' => 'link_comprobante', 'label' => 'Enlace al Resumen de Reserva', 'sample' => 'https://nitido.nuvex-tecnologia.com/reserva/confirmacion/NT-261224-8HZN', 'token' => '{{link_comprobante}}'],
            ['key' => 'link_calificacion', 'label' => 'Enlace para Calificar el Servicio', 'sample' => 'https://nitido.nuvex-tecnologia.com/calificar/NT-261224-8HZN?token=xyz123', 'token' => '{{link_calificacion}}'],
            ['key' => 'motivo', 'label' => 'Motivo de Cancelación', 'sample' => 'Cancelación solicitada por el cliente', 'token' => '{{motivo}}'],
            ['key' => 'horario_previo', 'label' => 'Fecha Previa Reprogramada', 'sample' => 'jueves 24 de diciembre', 'token' => '{{horario_previo}}'],
            ['key' => 'telefono_cliente', 'label' => 'WhatsApp del Cliente', 'sample' => '3106080402', 'token' => '{{telefono_cliente}}'],
            ['key' => 'telefono_salon', 'label' => 'WhatsApp Oficial NÍTIDO', 'sample' => '3106080402', 'token' => '{{telefono_salon}}'],
            ['key' => 'link_admin', 'label' => 'Enlace al Panel de Administración', 'sample' => 'https://nitido.nuvex-tecnologia.com/admin/appointments', 'token' => '{{link_admin}}'],
        ];
    }

    /**
     * Ruta del archivo de personalizaciones de plantillas por Tenant (aislado y seguro).
     */
    public function getCustomTemplatesFilePath(?Tenant $tenant = null): string
    {
        $tenantId = $tenant?->id ?? 'global';
        return storage_path("app/tenants/{$tenantId}/whatsapp_templates.json");
    }

    /**
     * Obtiene las personalizaciones locales de plantillas para el Tenant.
     */
    public function getTenantCustomTemplates(?Tenant $tenant = null): array
    {
        $file = $this->getCustomTemplatesFilePath($tenant);
        if (array_key_exists($file, $this->customTemplatesCache)) {
            return $this->customTemplatesCache[$file];
        }

        if (!file_exists($file)) {
            return $this->customTemplatesCache[$file] = [];
        }

        try {
            $content = file_get_contents($file);
            return $this->customTemplatesCache[$file] = (json_decode($content, true) ?: []);
        } catch (\Throwable $e) {
            Log::warning("[WhatsApp] Error leyendo plantillas personalizadas: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Mapea alias de eventos a los nombres canónicos de las plantillas oficiales de NÍTIDO.
     */
    public function resolveTemplateKey(string $key): string
    {
        $aliasMap = [
            'booking_created' => 'nitido_confirmacion_cita',
            'booking_confirmed' => 'nitido_confirmacion_cita',
            'pending_confirmation' => 'nitido_confirmacion_cita',
            'deposit_approved' => 'nitido_confirmacion_cita',
            'attendance_confirmed' => 'nitido_confirmacion_cita',
            'confirmacion_cita' => 'nitido_confirmacion_cita',
            'admin_new_booking' => 'nitido_alerta_nueva_cita',
            'alerta_nueva_cita_admin' => 'nitido_alerta_nueva_cita',
            'appointment_cancelled' => 'nitido_cita_cancelada',
            'cita_cancelada' => 'nitido_cita_cancelada',
            'appointment_completed' => 'nitido_calificar_servicio',
            'calificar_servicio' => 'nitido_calificar_servicio',
            'appointment_rescheduled' => 'nitido_cita_reagendada',
            'cita_reagendada' => 'nitido_cita_reagendada',
            'reminder_24h' => 'nitido_recordatorio_24h',
            'recordatorio_cita_24h' => 'nitido_recordatorio_24h',
            'reactivation_30d' => 'nitido_reactivacion_cascos',
            'reactivacion_clientas' => 'nitido_reactivacion_cascos',
        ];

        return $aliasMap[$key] ?? $key;
    }

    /**
     * Obtiene la definición efectiva de una plantilla (fusiona defaults con personalizaciones).
     */
    public function getEffectiveTemplateDefinition(string $templateKey, ?Tenant $tenant = null): ?array
    {
        $canonicalKey = $this->resolveTemplateKey($templateKey);
        $defaults = $this->getDefaultTemplatesDefinitions();
        $def = $defaults[$canonicalKey] ?? $defaults[$templateKey] ?? null;
        if (!$def) {
            return null;
        }

        $customs = $this->getTenantCustomTemplates($tenant);
        $override = $customs[$canonicalKey] ?? $customs[$templateKey] ?? null;
        if (!empty($override)) {
            $def['body'] = $override['body'] ?? $def['body'];
            $def['samples'] = $override['samples'] ?? $def['samples'];
            $def['variable_keys'] = $override['variable_keys'] ?? $def['variable_keys'];
            $def['is_customized'] = true;
            $def['original_body'] = $defaults[$canonicalKey]['body'] ?? $defaults[$templateKey]['body'] ?? $def['body'];
        } else {
            $def['is_customized'] = false;
            $def['original_body'] = $def['body'];
        }

        $def['preview_text'] = $this->renderTemplatePreview($def['body'], $def['samples']);
        return $def;
    }

    /**
     * Guarda la personalización de una plantilla y opcionalmente la sincroniza en Meta.
     */
    public function saveTenantCustomTemplate(string $templateKey, array $data, ?Tenant $tenant = null): array
    {
        $canonicalKey = $this->resolveTemplateKey($templateKey);
        $defaults = $this->getDefaultTemplatesDefinitions();
        if (!isset($defaults[$canonicalKey])) {
            return [
                'success' => false,
                'message' => "La plantilla '{$templateKey}' no forma parte del catálogo oficial.",
            ];
        }

        $body = trim($data['body'] ?? '');
        if (empty($body)) {
            return [
                'success' => false,
                'message' => 'El cuerpo del mensaje no puede estar vacío.',
            ];
        }

        // Validación estricta Meta: no leading ni trailing variables (Error 2388299)
        if (preg_match('/^\s*\{\{\d+\}\}/', $body)) {
            return [
                'success' => false,
                'message' => 'Meta no permite variables al inicio de la plantilla. Debes comenzar con un saludo o texto fijo (ej: "Hola {{1}}").',
            ];
        }

        if (preg_match('/\{\{\d+\}\}\s*$/', $body)) {
            return [
                'success' => false,
                'message' => 'Meta no permite variables al final de la plantilla (Error #2388299). Debes incluir una frase o texto de cierre después de la última variable.',
            ];
        }

        // Extraer placeholders
        preg_match_all('/\{\{(\d+)\}\}/', $body, $matches);
        $foundVars = $matches[1] ?? [];
        $varCount = count($foundVars);

        // Validar numeración secuencial 1, 2, 3...
        for ($i = 1; $i <= $varCount; $i++) {
            if (!in_array((string) $i, $foundVars, true)) {
                return [
                    'success' => false,
                    'message' => "Las variables deben ser secuenciales iniciando en {{1}} (falta la variable {{' . $i . '}}).",
                ];
            }
        }

        // Completar samples
        $samples = $data['samples'] ?? [];
        if (count($samples) < $varCount) {
            $defaultSamples = $defaults[$templateKey]['samples'] ?? [];
            for ($i = count($samples); $i < $varCount; $i++) {
                $samples[] = $defaultSamples[$i] ?? "Dato {$i}";
            }
        }
        $samples = array_slice($samples, 0, $varCount);

        // Guardar en JSON por Tenant
        $file = $this->getCustomTemplatesFilePath($tenant);
        $dir = dirname($file);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $allCustom = $this->getTenantCustomTemplates($tenant);
        $allCustom[$templateKey] = [
            'key' => $templateKey,
            'body' => $body,
            'samples' => $samples,
            'variable_keys' => $data['variable_keys'] ?? $defaults[$templateKey]['variable_keys'] ?? [],
            'updated_at' => now()->toIso8601String(),
        ];

        file_put_contents($file, json_encode($allCustom, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        $this->customTemplatesCache[$file] = $allCustom;

        $metaResult = null;
        if (!empty($data['sync_to_meta'])) {
            $effectiveDef = $this->getEffectiveTemplateDefinition($templateKey, $tenant);
            $metaResult = $this->createMetaTemplate($effectiveDef, $tenant);
        }

        $metaMsg = "";
        if ($metaResult) {
            if ($metaResult['updated'] ?? false) {
                $metaMsg = " Contenido actualizado exitosamente en Meta Cloud API.";
            } elseif ($metaResult['already_exists'] ?? false) {
                $metaMsg = " La plantilla ya está registrada y aprobada en Meta WhatsApp Manager.";
            } elseif ($metaResult['success'] ?? false) {
                $metaMsg = " Registrada con éxito en Meta Cloud API.";
            } else {
                $metaMsg = " (Nota Meta: " . ($metaResult['message'] ?? 'Pendiente de sincronización') . ")";
            }
        }

        return [
            'success' => true,
            'message' => "Plantilla '{$defaults[$templateKey]['display_name']}' guardada correctamente." . $metaMsg,
            'meta_result' => $metaResult,
            'template' => $this->getEffectiveTemplateDefinition($templateKey, $tenant),
        ];
    }

    /**
     * Restablece una plantilla a su versión oficial original.
     */
    public function resetTenantCustomTemplate(string $templateKey, ?Tenant $tenant = null): array
    {
        $file = $this->getCustomTemplatesFilePath($tenant);
        if (file_exists($file)) {
            $allCustom = $this->getTenantCustomTemplates($tenant);
            if (isset($allCustom[$templateKey])) {
                unset($allCustom[$templateKey]);
                file_put_contents($file, json_encode($allCustom, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
                $this->customTemplatesCache[$file] = $allCustom;
            }
        }

        return [
            'success' => true,
            'message' => "Plantilla restablecida a su versión oficial por defecto.",
            'template' => $this->getEffectiveTemplateDefinition($templateKey, $tenant),
        ];
    }

    /**
     * Mecanismo Inteligente de Adaptación Dinámica (Dynamic Variable Resolver).
     * Resuelve los parámetros requeridos por la plantilla activa a partir de los datos reales de la cita,
     * garantizando que la cantidad y formato coincidan exactamente con la definición en Meta (Evita Error #100).
     */
    public function resolveDynamicTemplateParameters(
        Appointment $appointment,
        string $templateKey,
        array $fallbackParams = [],
        array $extraContext = []
    ): array {
        $appointment->loadMissing(['service', 'customer', 'tenant']);

        $apptNum = (string) ($appointment->appointment_number ?? $appointment->id);
        $clientName = $appointment->getNotificationClientName();
        $serviceName = $appointment->service?->name ?? 'Servicio';
        $dateFormatted = Carbon::parse($appointment->appointment_date)->locale('es')->isoFormat('dddd D [de] MMMM');
        $timeFormatted = Appointment::formatTime12h($appointment->start_time);
        $dateTime = "{$dateFormatted} a las {$timeFormatted}";
        $voucherUrl = url("/reserva/confirmacion/{$apptNum}");
        $deposit = number_format((float) ($appointment->deposit_amount ?? 0), 0, ',', '.');
        $price = number_format((float) ($appointment->service?->price ?? 0), 0, ',', '.');
        $remaining = number_format(max(0, (float) ($appointment->service?->price ?? 0) - (float) ($appointment->deposit_amount ?? 0)), 0, ',', '.');
        $salonPhone = $appointment->tenant?->phone ?? $appointment->tenant?->whatsapp_number ?? '';
        $clientPhone = $appointment->customer?->phone ?? $appointment->client_phone ?? '';
        $reason = $extraContext['reason'] ?? $appointment->cancellation_reason ?? 'Cancelación de cita';
        $prevDate = $extraContext['previous_date'] ?? '';

        $salonName = $appointment->tenant?->name ?: config('app.name', 'Cita Clave');
        $salonCity = $appointment->tenant?->city ?: 'Bogotá';
        $salonLocation = "{$salonName} ({$salonCity})";

        $confirmationUrl = $extraContext['confirmation_url']
            ?? url("/reserva/confirmar/{$apptNum}?token=" . $appointment->generateSecurityToken());

        $reviewUrl = $extraContext['review_url']
            ?? url("/calificar/{$apptNum}?token=" . $appointment->generateSecurityToken());

        $dict = [
            'apodo' => $clientName,
            'cliente' => $clientName,
            'codigo_cita' => $apptNum,
            'servicio' => $serviceName,
            'fecha_hora' => $dateTime,
            'fecha' => $dateFormatted,
            'hora' => $timeFormatted,
            'lugar' => $salonLocation,
            'salon' => $salonName,
            'abono' => "\${$deposit} COP",
            'precio_total' => "\${$price} COP",
            'saldo_restante' => "\${$remaining} COP",
            'link_comprobante' => $voucherUrl,
            'link_confirmacion' => $confirmationUrl,
            'link_calificacion' => $reviewUrl,
            'link_portal' => url('/'),
            'motivo' => $reason,
            'horario_previo' => $prevDate,
            'telefono_cliente' => $clientPhone,
            'telefono_salon' => $salonPhone,
            'link_admin' => url('/admin/appointments'),
        ];

        $canonicalKey = $this->resolveTemplateKey($templateKey);
        $effectiveDef = $this->getEffectiveTemplateDefinition($canonicalKey, $appointment->tenant);
        $body = $effectiveDef['body'] ?? '';
        preg_match_all('/\{\{(\d+)\}\}/', $body, $matches);
        $varCount = count($matches[1] ?? []);

        if ($varCount === 0) {
            if (!empty($fallbackParams)) {
                return array_values(array_map(function ($val) {
                    $clean = preg_replace('/[\r\n\t]+/', ' ', (string) $val);
                    $clean = preg_replace('/\s{2,}/', ' ', trim($clean));
                    return mb_substr($clean ?: '-', 0, 1024);
                }, $fallbackParams));
            }
            return [];
        }

        $variableKeys = $effectiveDef['variable_keys'] ?? [];
        $resolved = [];

        for ($i = 0; $i < $varCount; $i++) {
            $key = $variableKeys[$i] ?? null;
            if ($key && isset($dict[$key])) {
                $val = $dict[$key];
            } elseif (isset($fallbackParams[$i])) {
                $val = $fallbackParams[$i];
            } else {
                $val = '-';
            }

            // Sanitización estricta para Meta Cloud API (no saltos de línea ni tabuladores en parámetros)
            $clean = preg_replace('/[\r\n\t]+/', ' ', (string) $val);
            $clean = preg_replace('/\s{2,}/', ' ', trim($clean));
            $resolved[] = mb_substr($clean ?: '-', 0, 1024);
        }

        return $resolved;
    }

    /**
     * Reemplaza variables {{1}}, {{2}}... por los valores de muestra para previsualización realista.
     */
    public function renderTemplatePreview(string $body, array $samples): string
    {
        $preview = $body;
        foreach ($samples as $index => $value) {
            $placeholder = '{{' . ($index + 1) . '}}';
            $preview = str_replace($placeholder, (string) $value, $preview);
        }
        return $preview;
    }

    /**
     * Crea una plantilla en Meta WhatsApp Cloud API mediante POST /{waba_id}/message_templates.
     */
    public function createMetaTemplate(array $templateDefinition, ?Tenant $tenant = null): array
    {
        $creds = $this->resolveMetaCredentials(null, $tenant);
        $apiUrl = $creds['api_url'];
        $wabaId = $creds['waba_id'];
        $token = $creds['access_token'];

        if (empty($wabaId) || empty($token)) {
            return [
                'success' => false,
                'message' => 'Faltan credenciales de Meta (WABA ID o Access Token) para crear plantillas.',
                'error_code' => 'MISSING_CREDENTIALS',
            ];
        }

        $name = trim($templateDefinition['name'] ?? '');
        $category = strtoupper(trim($templateDefinition['category'] ?? 'UTILITY'));
        $language = trim($templateDefinition['language'] ?? 'es_CO');
        $bodyText = trim($templateDefinition['body'] ?? '');
        $samples = $templateDefinition['samples'] ?? [];

        if (empty($name) || empty($bodyText)) {
            return [
                'success' => false,
                'message' => 'Nombre y cuerpo de la plantilla son obligatorios.',
                'error_code' => 'INVALID_PAYLOAD',
            ];
        }

        // Meta exige example.body_text como array de arrays de strings
        $bodyComponent = [
            'type' => 'BODY',
            'text' => $bodyText,
        ];

        if (! empty($samples)) {
            $bodyComponent['example'] = [
                'body_text' => [
                    array_values(array_map('strval', $samples)),
                ],
            ];
        }

        $components = [
            $bodyComponent,
        ];

        $buttons = $templateDefinition['buttons'] ?? [];
        if (! empty($buttons) && is_array($buttons)) {
            $components[] = [
                'type' => 'BUTTONS',
                'buttons' => array_values($buttons),
            ];
        }

        $payload = [
            'name' => $name,
            'category' => $category,
            'language' => $language,
            'components' => $components,
        ];

        $endpoint = "{$apiUrl}/{$wabaId}/message_templates";

        try {
            $response = $this->metaHttp($token, 15)->post($endpoint, $payload);

            $json = $response->json() ?? [];

            if ($response->successful()) {
                $templateId = $json['id'] ?? null;
                $status = $json['status'] ?? 'PENDING';
                Log::info("[WhatsApp Meta] Plantilla '{$name}' ({$language}) creada exitosamente. ID Meta: {$templateId}, Status: {$status}.");

                return [
                    'success' => true,
                    'message' => "Plantilla '{$name}' creada exitosamente en Meta Cloud API.",
                    'template_id' => $templateId,
                    'name' => $name,
                    'status' => $status,
                    'category' => $category,
                    'language' => $language,
                    'data' => $json,
                ];
            }

            // Detección de plantilla ya existente (Subcódigo 2388024: A template with this name already exists)
            $errorMsg = $json['error']['message'] ?? '';
            $subcode = $json['error']['error_subcode'] ?? null;

            if (str_contains(strtolower($errorMsg), 'already exists') || in_array((int) $subcode, [2388024, 2388043], true)) {
                // Intentar actualizar la plantilla existente en Meta vía POST /{template_id}
                try {
                    $existingList = $this->getMetaTemplates($tenant)['templates'] ?? [];
                    $matched = collect($existingList)->first(fn ($t) => strtolower($t['name'] ?? '') === strtolower($name));
                    if ($matched && !empty($matched['id'])) {
                        $templateId = $matched['id'];
                        $updateRes = $this->metaHttp($token, 15)->post("{$apiUrl}/{$templateId}", [
                                'components' => $components,
                            ]);

                        if ($updateRes->successful()) {
                            Log::info("[WhatsApp Meta] Plantilla '{$name}' (ID: {$templateId}) actualizada con éxito en Meta Cloud API.");
                            return [
                                'success' => true,
                                'already_exists' => true,
                                'updated' => true,
                                'message' => "La plantilla '{$name}' ya existía en Meta y se actualizó correctamente con el nuevo contenido.",
                                'name' => $name,
                                'template_id' => $templateId,
                                'status' => 'PENDING',
                                'data' => $updateRes->json(),
                            ];
                        }
                    }
                } catch (\Throwable $updateEx) {
                    Log::warning("[WhatsApp Meta] No se pudo auto-actualizar plantilla existente '{$name}': " . $updateEx->getMessage());
                }

                return [
                    'success' => true,
                    'already_exists' => true,
                    'message' => "La plantilla '{$name}' ya está registrada en tu cuenta de Meta WhatsApp Manager y guardada en el sistema.",
                    'name' => $name,
                    'status' => 'APPROVED',
                    'data' => $json,
                ];
            }

            return $this->formatMetaError($response->status(), $json);
        } catch (\Throwable $e) {
            Log::error("[WhatsApp Meta] Excepción al crear plantilla '{$name}': " . $e->getMessage());
            return [
                'success' => false,
                'message' => 'Excepción de red al crear plantilla en Meta: ' . $e->getMessage(),
                'error_code' => 'NETWORK_EXCEPTION',
            ];
        }
    }

    /**
     * Crea una plantilla del catálogo oficial por su clave.
     */
    public function createOfficialTemplate(string $templateKey, ?Tenant $tenant = null): array
    {
        $definitions = $this->getDefaultTemplatesDefinitions();

        if (! isset($definitions[$templateKey])) {
            return [
                'success' => false,
                'message' => "La plantilla '{$templateKey}' no forma parte del catálogo oficial del sistema.",
                'error_code' => 'TEMPLATE_NOT_FOUND',
            ];
        }

        $def = $this->getEffectiveTemplateDefinition($templateKey, $tenant) ?? $definitions[$templateKey];
        return $this->createMetaTemplate($def, $tenant);
    }

    /**
     * Crea todas las plantillas oficiales del catálogo en Meta con 1 solo clic.
     */
    public function createAllOfficialTemplates(?Tenant $tenant = null): array
    {
        $definitions = $this->getDefaultTemplatesDefinitions();
        $results = [];
        $createdCount = 0;
        $alreadyExistedCount = 0;
        $failedCount = 0;

        foreach ($definitions as $key => $definition) {
            $effectiveDef = $this->getEffectiveTemplateDefinition($key, $tenant) ?? $definition;
            $res = $this->createMetaTemplate($effectiveDef, $tenant);
            $results[$key] = $res;

            if ($res['success'] ?? false) {
                if ($res['already_exists'] ?? false) {
                    $alreadyExistedCount++;
                } else {
                    $createdCount++;
                }
            } else {
                $failedCount++;
            }
        }

        return [
            'success' => $failedCount === 0,
            'message' => "Proceso completado: {$createdCount} creadas, {$alreadyExistedCount} ya existentes, {$failedCount} fallidas.",
            'summary' => [
                'created' => $createdCount,
                'already_exists' => $alreadyExistedCount,
                'failed' => $failedCount,
                'total' => count($definitions),
            ],
            'details' => $results,
        ];
    }

    /**
     * Obtiene el catálogo completo de plantillas oficiales cruzado con el estado real en Meta.
     */
    public function getOfficialTemplatesCatalog(?Tenant $tenant = null): array
    {
        $definitions = $this->getDefaultTemplatesDefinitions();
        $metaTemplatesRes = $this->getMetaTemplates($tenant);
        $wabaTemplates = $metaTemplatesRes['templates'] ?? [];

        // Mapear por nombre en minúsculas
        $wabaMap = [];
        foreach ($wabaTemplates as $wt) {
            $wtName = strtolower(trim($wt['name'] ?? ''));
            $wabaMap[$wtName] = $wt;
        }

        $catalog = [];
        foreach ($definitions as $key => $defaultDef) {
            $effectiveDef = $this->getEffectiveTemplateDefinition($key, $tenant) ?? $defaultDef;
            $nameLower = strtolower($effectiveDef['name']);
            $metaData = $wabaMap[$nameLower] ?? null;

            $previewText = $this->renderTemplatePreview($effectiveDef['body'], $effectiveDef['samples']);

            $catalog[] = array_merge($effectiveDef, [
                'exists_in_meta' => ! is_null($metaData),
                'meta_status' => $metaData['status'] ?? 'NOT_REGISTERED',
                'meta_id' => $metaData['id'] ?? null,
                'meta_language' => $metaData['language'] ?? $effectiveDef['language'],
                'meta_category' => $metaData['category'] ?? $effectiveDef['category'],
                'preview_text' => $previewText,
            ]);
        }

        return [
            'success' => true,
            'meta_connected' => ($metaTemplatesRes['success'] ?? false),
            'meta_error_message' => ($metaTemplatesRes['success'] ?? false) ? null : ($metaTemplatesRes['message'] ?? null),
            'available_variables' => $this->getAvailableVariables(),
            'templates' => $catalog,
        ];
    }

    /**
     * Registra / activa el número de teléfono en Meta Cloud API con un PIN de 6 dígitos.
     * Requerido por Meta para números reales (resuelve el error 133010: Account not registered).
     */
    public function registerMetaPhoneNumber(string $pin = '123456', ?Tenant $tenant = null): array
    {
        $creds = $this->resolveMetaCredentials(null, $tenant);
        $apiUrl = $creds['api_url'];
        $phoneId = $creds['phone_number_id'];
        $token = $creds['access_token'];

        if (empty($phoneId) || empty($token)) {
            return [
                'success' => false,
                'message' => 'Faltan credenciales de Meta (Phone Number ID o Access Token).',
            ];
        }

        try {
            $response = $this->metaHttp($token, 15)->post("{$apiUrl}/{$phoneId}/register", [
                'messaging_product' => 'whatsapp',
                'pin' => $pin,
            ]);

            $json = $response->json() ?? [];

            if ($response->successful() && ($json['success'] ?? false)) {
                Log::info("[WhatsApp Meta] Número Phone ID {$phoneId} registrado exitosamente en Cloud API.");
                return [
                    'success' => true,
                    'message' => 'Número registrado y activado con éxito en Meta WhatsApp Cloud API.',
                    'data' => $json,
                ];
            }

            return $this->formatMetaError($response->status(), $json);
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => 'Excepción al registrar número en Meta: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Traduce errores de Meta Graph API a diagnósticos claros en español.
     */
    protected function formatMetaError(int $httpStatus, mixed $body): array
    {
        $err = is_array($body) ? ($body['error'] ?? []) : [];
        $code = $err['code'] ?? $httpStatus;
        $subcode = $err['error_subcode'] ?? null;
        $rawMsg = $err['message'] ?? (is_string($body) ? $body : json_encode($body));
        $details = $err['error_data']['details'] ?? null;

        $hint = match ((int) $code) {
            190 => 'El Access Token de Meta ha expirado o es inválido. Genera un Token Permanente de Usuario del Sistema en Meta Business Suite.',
            131030 => 'El número destinatario no está en la lista de números de prueba permitidos (Modo Sandbox de Meta). Agrégalo en Meta for Developers > WhatsApp > Configuración de la API (campo "Para" / Manage phone number list) o pasa el número a Producción.',
            131047, 131026 => 'Han pasado más de 24 horas desde el último mensaje del destinatario. Para iniciar conversaciones fuera de la ventana de 24h, Meta exige usar una Plantilla aprobada (type: template).',
            131058 => 'La plantilla "hello_world" sólo está permitida por Meta en números públicos de prueba (sandbox). Al estar usando un número real o Phone Number ID de producción, Meta bloquea "hello_world". Debes usar una plantilla propia aprobada en tu Meta WhatsApp Manager (por ejemplo: "reserva_confirmada", "recordatorio_cita_24h" o "cita_recibida") con su idioma correspondiente (ej: "es_CO" o "es").',
            132000, 132001 => 'La plantilla solicitada no existe o aún no está aprobada en el idioma indicado dentro de Meta WhatsApp Manager.',
            131009, 100 => match ((int) $subcode) {
                2388024 => 'La plantilla ya existe registrada con este nombre e idioma en tu cuenta de Meta WhatsApp Manager. Los cambios se guardaron localmente en el sistema.',
                2388299 => 'Meta no permite variables al inicio o al final del texto de la plantilla (Error #2388299: Leading or trailing parameters not allowed). Toda plantilla debe comenzar y terminar siempre con texto o palabras fijas.',
                default => 'Parámetro inválido en la petición a Meta Graph API (#100). Causas principales: 1) Si estás creando una plantilla, verifica que no termine en una variable. 2) Si estás enviando un mensaje, el número destinatario no puede ser el mismo número comercial del salón (Meta prohíbe auto-mensajes), o la cantidad de variables enviadas no coincide con las registradas en Meta.',
            },
            133010 => 'El número de teléfono está en tu cuenta de Meta pero no ha sido registrado/activado en Cloud API (Error #133010: Account not registered). Para resolverlo: 1) Si este número está actualmente activo en la app de WhatsApp de tu celular físico, debes eliminar la cuenta en la app móvil de WhatsApp (Meta prohíbe operar simultáneamente en app móvil y en Cloud API). 2) Registra y activa el número usando el botón "Activar Número con PIN" en este panel o ejecutando en terminal: php artisan whatsapp:register 123456.',
            default => null,
        };

        $fullMessage = "Meta API Error (#{$code}" . ($subcode ? "/{$subcode}" : "") . "): {$rawMsg}"
            . ($details ? " — Detalle: {$details}" : "")
            . ($hint ? " | Sugerencia: {$hint}" : "");

        return [
            'success' => false,
            'status' => $httpStatus,
            'error_code' => $code,
            'error_subcode' => $subcode,
            'message' => $fullMessage,
            'raw' => $body,
        ];
    }

    /**
     * Driver Log para desarrollo o pruebas.
     */
    protected function sendViaLog(string $phone, string $message): bool
    {
        Log::info("================ [WHATSAPP SIMULADO] ================\n"
            . "Para: {$phone}\n"
            . "Mensaje:\n{$message}\n"
            . "======================================================");
        return true;
    }

    /**
     * Genera enlace dinámico directo a WhatsApp para abrir en navegador o app móvil.
     */
    public function generateWhatsAppUrl(string $phone, string $message, bool $webOnly = false): string
    {
        $sanitizedPhone = $this->sanitizePhoneNumber($phone);
        $encodedText = rawurlencode($message);

        if ($webOnly) {
            return "https://web.whatsapp.com/send?phone={$sanitizedPhone}&text={$encodedText}";
        }

        return "https://wa.me/{$sanitizedPhone}?text={$encodedText}";
    }

    /**
     * Consulta el estado de conexión de la instancia en Evolution API.
     */
    public function getEvolutionInstanceStatus(): array
    {
        $apiKey = $this->evolutionConfig['api_key'] ?? 'nuvex_evolution_key_2026';
        $instance = $this->evolutionConfig['instance_name'] ?? 'paola_estudio';
        $candidateUrls = $this->getEvolutionCandidateUrls();

        foreach ($candidateUrls as $url) {
            try {
                $response = Http::withHeaders([
                    'apikey' => $apiKey,
                ])->timeout(4)->get("{$url}/instance/connectionState/{$instance}");

                if ($response->successful()) {
                    return $response->json();
                }
            } catch (\Throwable $e) {
                // Siguiente candidato
            }
        }

        return ['state' => 'unreachable', 'message' => 'No se pudo conectar a Evolution API en ningún endpoint'];
    }

    /**
     * Crea la instancia en Evolution API si aún no existe.
     */
    public function createEvolutionInstance(): array
    {
        $apiKey = $this->evolutionConfig['api_key'] ?? 'nuvex_evolution_key_2026';
        $instance = $this->evolutionConfig['instance_name'] ?? 'paola_estudio';
        $candidateUrls = $this->getEvolutionCandidateUrls();

        foreach ($candidateUrls as $url) {
            try {
                $response = Http::withHeaders([
                    'apikey' => $apiKey,
                    'Content-Type' => 'application/json',
                ])->timeout(8)->post("{$url}/instance/create", [
                    'instanceName' => $instance,
                    'qrcode' => true,
                    'integration' => 'WHATSAPP-BAILEYS',
                ]);

                if ($response->successful() || $response->status() === 403 || $response->status() === 400) {
                    return $response->json();
                }
            } catch (\Throwable $e) {
                // Siguiente candidato
            }
        }

        return ['error' => 'No se pudo conectar con el servicio Evolution API'];
    }

    /**
     * Obtiene el código QR en base64 para vincular la instancia.
     */
    public function getEvolutionQrCode(): ?string
    {
        $apiKey = $this->evolutionConfig['api_key'] ?? 'nuvex_evolution_key_2026';
        $instance = $this->evolutionConfig['instance_name'] ?? 'paola_estudio';
        $candidateUrls = $this->getEvolutionCandidateUrls();

        foreach ($candidateUrls as $url) {
            try {
                $response = Http::withHeaders([
                    'apikey' => $apiKey,
                ])->timeout(8)->get("{$url}/instance/connect/{$instance}");

                if ($response->successful()) {
                    $json = $response->json();
                    $base64 = $json['base64'] 
                        ?? $json['qrcode']['base64'] 
                        ?? (is_string($json['qrcode'] ?? null) ? $json['qrcode'] : null);

                    if (!empty($base64)) {
                        return str_starts_with($base64, 'data:image')
                            ? $base64
                            : 'data:image/png;base64,' . $base64;
                    }
                }
            } catch (\Throwable $e) {
                // Siguiente candidato
            }
        }

        return null;
    }

    /**
     * Obtiene el código de emparejamiento numérico (8 dígitos) para vincular por teléfono sin cámara.
     */
    public function getPairingCode(string $phone): ?string
    {
        $apiKey = $this->evolutionConfig['api_key'] ?? 'nuvex_evolution_key_2026';
        $instance = $this->evolutionConfig['instance_name'] ?? 'paola_estudio';
        $sanitizedPhone = $this->sanitizePhoneNumber($phone);
        $candidateUrls = $this->getEvolutionCandidateUrls();

        foreach ($candidateUrls as $url) {
            try {
                $response = Http::withHeaders([
                    'apikey' => $apiKey,
                ])->timeout(8)->get("{$url}/instance/connect/{$instance}?number={$sanitizedPhone}");

                if ($response->successful()) {
                    $json = $response->json();
                    return $json['pairingCode'] ?? null;
                }
            } catch (\Throwable $e) {
                // Siguiente candidato
            }
        }

        return null;
    }

    /**
     * Normaliza el número al formato internacional estándar (E.164 sin signo +).
     * Ejemplo para Colombia: 3106080402 -> 573106080402
     */
    public function sanitizePhoneNumber(string $phone): string
    {
        $clean = preg_replace('/\D/', '', $phone);

        // Si empieza por 0 y luego 3 (ej: 0310...), quitar el 0 inicial
        if (strlen($clean) === 11 && str_starts_with($clean, '03')) {
            $clean = substr($clean, 1);
        }

        // Si tiene 10 dígitos (celular de Colombia ej: 310...), anteponer '57'
        if (strlen($clean) === 10 && str_starts_with($clean, '3')) {
            return '57' . $clean;
        }

        return $clean;
    }

    /**
     * Cierra la sesión activa en Evolution API (Logout).
     */
    public function logoutEvolutionInstance(): bool
    {
        $apiKey = $this->evolutionConfig['api_key'] ?? 'nuvex_evolution_key_2026';
        $instance = $this->evolutionConfig['instance_name'] ?? 'paola_estudio';
        $candidateUrls = $this->getEvolutionCandidateUrls();

        foreach ($candidateUrls as $url) {
            try {
                $response = Http::withHeaders(['apikey' => $apiKey])->timeout(5)->delete("{$url}/instance/logout/{$instance}");
                if ($response->successful()) {
                    return true;
                }
            } catch (\Throwable $e) {
                // Siguiente candidato
            }
        }

        return false;
    }

    /**
     * Elimina por completo la instancia de Evolution API para permitir recrear una limpia desde cero.
     */
    public function deleteEvolutionInstance(): bool
    {
        $apiKey = $this->evolutionConfig['api_key'] ?? 'nuvex_evolution_key_2026';
        $instance = $this->evolutionConfig['instance_name'] ?? 'paola_estudio';
        $candidateUrls = $this->getEvolutionCandidateUrls();

        foreach ($candidateUrls as $url) {
            try {
                $response = Http::withHeaders(['apikey' => $apiKey])->timeout(5)->delete("{$url}/instance/delete/{$instance}");
                if ($response->successful()) {
                    return true;
                }
            } catch (\Throwable $e) {
                // Siguiente candidato
            }
        }

        return false;
    }
}
