<?php

namespace App\Services;

use App\Enums\AppointmentStatus;
use App\Enums\PaymentMethod;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\WhatsAppBotConversation;
use App\Models\WhatsAppBotMessage;
use App\Models\WhatsAppBotSetting;
use App\Models\WorkingSchedule;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class WhatsAppBotService
{
    public const BTN_BOOK = 'bot_book';
    public const BTN_SERVICES = 'bot_services';
    public const BTN_HUMAN = 'bot_human';
    public const BTN_MENU = 'bot_menu';
    public const BTN_CONFIRM_BOOKING = 'book_confirm_yes';

    public function __construct(
        protected WhatsAppNotificationService $whatsAppService,
        protected BookingAvailabilityService $availabilityService
    ) {}

    /**
     * Procesa un mensaje entrante real desde Meta WhatsApp Cloud API.
     */
    public function handleIncomingMessage(
        Tenant $tenant,
        string $fromPhone,
        string $text,
        ?string $interactiveId = null,
        ?string $wamid = null,
        ?string $contactName = null,
        string $messageType = 'text'
    ): void {
        $cleanPhone = $this->whatsAppService->sanitizePhoneNumber($fromPhone);
        if ($cleanPhone === '') {
            return;
        }

        // 1. Deduplicación estricta por wamid
        if (!empty($wamid) && WhatsAppBotMessage::withoutGlobalScopes()->where('wamid', $wamid)->exists()) {
            Log::info("[WhatsApp Bot] Mensaje duplicado omitido (wamid: {$wamid}).");
            return;
        }

        // 2. Buscar o crear conversación
        $conversation = WhatsAppBotConversation::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('phone', $cleanPhone)
            ->first();

        $customer = Customer::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('phone', 'LIKE', '%' . substr($cleanPhone, -10))
            ->first();

        if (!$conversation) {
            $conversation = WhatsAppBotConversation::create([
                'tenant_id' => $tenant->id,
                'customer_id' => $customer?->id,
                'phone' => $cleanPhone,
                'contact_name' => $contactName ?: $customer?->name,
                'status' => WhatsAppBotConversation::STATUS_BOT_ACTIVE,
                'last_inbound_at' => now(),
                'last_message_preview' => mb_substr($text, 0, 250),
            ]);
        } else {
            if (
                $conversation->status === WhatsAppBotConversation::STATUS_HUMAN_HANDOFF
                && $conversation->handoff_until !== null
                && $conversation->handoff_until->isPast()
            ) {
                $conversation->status = WhatsAppBotConversation::STATUS_BOT_ACTIVE;
                $conversation->handoff_until = null;
                $conversation->unread_handoff = false;
            }

            if (empty($conversation->contact_name) && ($contactName || $customer?->name)) {
                $conversation->contact_name = $contactName ?: $customer?->name;
            }
            if (empty($conversation->customer_id) && $customer) {
                $conversation->customer_id = $customer->id;
            }
            $conversation->last_inbound_at = now();
            $conversation->last_message_preview = mb_substr($text, 0, 250);
            $conversation->save();
        }

        // 3. Registrar mensaje entrante
        WhatsAppBotMessage::create([
            'tenant_id' => $tenant->id,
            'conversation_id' => $conversation->id,
            'wamid' => $wamid ?: null,
            'direction' => 'inbound',
            'message_type' => $messageType,
            'body' => $text,
            'payload' => $interactiveId ? ['interactive_id' => $interactiveId] : null,
        ]);

        // 4. Cargar configuración del bot
        $settings = WhatsAppBotSetting::forTenant($tenant);
        if (!$settings->is_enabled) {
            return;
        }

        // 5. Respetar pausa humana activa
        if ($conversation->isPausedForHuman()) {
            $conversation->update(['unread_handoff' => true]);
            return;
        }

        // 6. Anti-ráfaga (cooldown) solo para texto libre cuando no estamos esperando un dato del flujo
        $isExpectingInput = $conversation->current_step === 'book_ask_name';
        $cooldownSeconds = max(0, (int) $settings->cooldown_seconds);
        if (
            empty($interactiveId)
            && !$isExpectingInput
            && $cooldownSeconds > 0
            && $conversation->last_bot_reply_at
            && $conversation->last_bot_reply_at->diffInSeconds(now()) < $cooldownSeconds
        ) {
            Log::info("[WhatsApp Bot] Cooldown activo para +{$cleanPhone}; se omite respuesta duplicada.");
            return;
        }

        // 7. Resolver respuesta del bot (incluyendo flujo de agendamiento paso a paso)
        $currentContext = is_array($conversation->context) ? $conversation->context : [];
        if (empty($currentContext['client_name']) && !empty($conversation->contact_name)) {
            $currentContext['client_name'] = $conversation->contact_name;
        }

        $reply = $this->buildReplyPlan(
            tenant: $tenant,
            settings: $settings,
            rawText: $text,
            interactiveId: $interactiveId,
            currentStep: $conversation->current_step,
            context: $currentContext,
            clientPhone: $cleanPhone,
            isSimulation: false
        );

        // Si el bot está en modo "solo palabras clave" y el mensaje no activó ninguna, guardar silencio total
        if ($reply === null) {
            return;
        }

        // 8. Actualizar estado y contexto de la conversación
        if (!empty($reply['trigger_handoff'])) {
            $pauseMinutes = max(5, (int) ($settings->handoff_pause_minutes ?: 720));
            $conversation->update([
                'status' => WhatsAppBotConversation::STATUS_HUMAN_HANDOFF,
                'handoff_until' => now()->addMinutes($pauseMinutes),
                'unread_handoff' => true,
                'current_step' => 'human_handoff',
                'context' => null,
            ]);
        } else {
            $conversation->update([
                'current_step' => $reply['step'] ?? 'idle',
                'context' => array_key_exists('next_context', $reply) ? $reply['next_context'] : $currentContext,
            ]);
        }

        // 9. Despachar por Meta Cloud API
        $result = $this->dispatchReply($tenant, $cleanPhone, $reply);

        // 10. Guardar historial de respuesta saliente
        WhatsAppBotMessage::create([
            'tenant_id' => $tenant->id,
            'conversation_id' => $conversation->id,
            'wamid' => $result['wamid'] ?? null,
            'direction' => 'outbound',
            'message_type' => $reply['type'] ?? 'text',
            'body' => $reply['body'] ?? '',
            'payload' => [
                'buttons' => $reply['buttons'] ?? null,
                'sections' => $reply['sections'] ?? null,
                'intent' => $reply['intent'] ?? null,
            ],
        ]);

        $conversation->update([
            'last_bot_reply_at' => now(),
            'last_message_preview' => mb_substr('Bot: ' . ($reply['body'] ?? ''), 0, 250),
        ]);
    }

    /**
     * Simula una respuesta del bot sin enviar mensajes reales ni crear citas en BD.
     */
    public function simulate(
        Tenant $tenant,
        string $text,
        ?string $interactiveId = null,
        ?string $currentStep = null,
        array $context = []
    ): array {
        $settings = WhatsAppBotSetting::forTenant($tenant);
        $reply = $this->buildReplyPlan(
            tenant: $tenant,
            settings: $settings,
            rawText: $text,
            interactiveId: $interactiveId,
            currentStep: $currentStep,
            context: $context,
            clientPhone: '573000000000',
            isSimulation: true
        );

        if ($reply === null) {
            return [
                'bot_enabled' => (bool) $settings->is_enabled,
                'ignored' => true,
                'intent' => 'ignored_no_keyword',
                'step' => $currentStep ?? 'idle',
                'context' => $context,
                'type' => 'text',
                'header' => null,
                'body' => '[Silencio] El bot no responderá a este mensaje porque no contiene ninguna palabra clave configurada.',
                'footer' => null,
                'button_label' => null,
                'buttons' => [],
                'sections' => [],
                'trigger_handoff' => false,
            ];
        }

        return [
            'bot_enabled' => (bool) $settings->is_enabled,
            'ignored' => false,
            'intent' => $reply['intent'] ?? 'menu',
            'step' => $reply['step'] ?? 'idle',
            'context' => array_key_exists('next_context', $reply) ? ($reply['next_context'] ?? []) : $context,
            'type' => $reply['type'] ?? 'text',
            'header' => $reply['header'] ?? null,
            'body' => $reply['body'] ?? '',
            'footer' => $reply['footer'] ?? null,
            'button_label' => $reply['button_label'] ?? null,
            'buttons' => $reply['buttons'] ?? [],
            'sections' => $reply['sections'] ?? [],
            'trigger_handoff' => (bool) ($reply['trigger_handoff'] ?? false),
        ];
    }

    /**
     * Motor determinista de reglas y flujo de agendamiento por fechas disponibles (sin horarios).
     */
    protected function buildReplyPlan(
        Tenant $tenant,
        WhatsAppBotSetting $settings,
        string $rawText,
        ?string $interactiveId = null,
        ?string $currentStep = null,
        array $context = [],
        string $clientPhone = '',
        bool $isSimulation = false
    ): ?array {
        $normalized = $this->normalizeText($rawText);
        $onlyKeywords = (bool) ($settings->only_trigger_on_keywords ?? true);

        // 1. Interacciones de botones/listas siempre se atienden
        if ($interactiveId === self::BTN_MENU) {
            return $this->buildMainMenuReply(
                $tenant,
                $settings->welcome_message ?: WhatsAppBotSetting::defaultValues($tenant)['welcome_message'],
                'menu'
            );
        }

        if ($interactiveId === self::BTN_HUMAN) {
            return $this->buildHumanHandoffReply($tenant, $settings);
        }

        if ($interactiveId === self::BTN_CONFIRM_BOOKING) {
            return $this->completeWhatsAppBooking($tenant, $context, $clientPhone, $isSimulation);
        }

        // 2. Si estamos en medio de pedir el nombre del cliente para cerrar su cita
        if ($currentStep === 'book_ask_name' && empty($interactiveId)) {
            if ($this->matchesAny($normalized, ['cancelar', 'salir'])) {
                return [
                    'intent' => 'book_cancelled',
                    'step' => 'idle',
                    'next_context' => null,
                    'type' => 'text',
                    'body' => 'Reserva cancelada. Cuando quieras agendar nuevamente, escribe "Agenda" o "Lavado".',
                ];
            }

            $enteredName = trim(preg_replace('/\s+/', ' ', $rawText));
            if (mb_strlen($enteredName) < 2) {
                return [
                    'intent' => 'book_ask_name_retry',
                    'step' => 'book_ask_name',
                    'next_context' => $context,
                    'type' => 'text',
                    'body' => 'Por favor escribe tu nombre completo (mínimo 2 letras) para continuar con tu reserva, o escribe "cancelar".',
                ];
            }

            $context['client_name'] = mb_substr($enteredName, 0, 120);
            return $this->buildBookingConfirmationReply($tenant, $context);
        }

        // 3. Flujo interactivo de agendamiento y catálogo (toques en botones/listas)
        if ($interactiveId && str_starts_with($interactiveId, 'book_date_')) {
            $selectedDate = substr($interactiveId, 10);
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $selectedDate)) {
                return $this->buildBookSelectServiceReply($tenant);
            }

            $context['date'] = $selectedDate;

            if (empty($context['client_name'])) {
                $dateFormatted = Carbon::parse($selectedDate)->locale('es')->isoFormat('dddd D [de] MMMM');
                return [
                    'intent' => 'book_ask_name',
                    'step' => 'book_ask_name',
                    'next_context' => $context,
                    'type' => 'text',
                    'body' => "Perfecto, fecha seleccionada: *{$dateFormatted}*.\n\nPor último, escribe tu *nombre completo* para registrar tu reserva:",
                ];
            }

            return $this->buildBookingConfirmationReply($tenant, $context);
        }

        if ($interactiveId && str_starts_with($interactiveId, 'book_svc_')) {
            $serviceId = (int) substr($interactiveId, 9);
            return $this->buildAvailableDatesReply($tenant, $serviceId, $context);
        }

        if ($interactiveId === self::BTN_BOOK) {
            return $this->buildBookSelectServiceReply($tenant);
        }

        if ($interactiveId && str_starts_with($interactiveId, 'svc_')) {
            $serviceId = (int) substr($interactiveId, 4);
            return $this->buildServiceDetailReply($tenant, $serviceId);
        }

        if ($interactiveId === self::BTN_SERVICES) {
            return $this->buildServicesListReply($tenant);
        }

        // 4. Reglas personalizadas configuradas desde el panel /admin/bot-whatsapp
        $customRules = is_array($settings->keyword_rules) ? $settings->keyword_rules : [];
        foreach ($customRules as $rule) {
            if (empty($rule['is_active'])) {
                continue;
            }
            $keywordsRaw = (string) ($rule['keywords'] ?? '');
            $keywords = array_values(array_filter(array_map(
                fn ($k) => $this->normalizeText($k),
                explode(',', $keywordsRaw)
            )));

            if (!empty($keywords) && $this->matchesAny($normalized, $keywords)) {
                $responseText = trim((string) ($rule['response'] ?? ''));
                if ($responseText !== '') {
                    return [
                        'intent' => 'custom_keyword',
                        'step' => 'idle',
                        'next_context' => null,
                        'type' => 'buttons',
                        'body' => $responseText,
                        'footer' => $tenant->name ?: 'NÍTIDO',
                        'buttons' => $this->mainMenuButtons(),
                    ];
                }
            }
        }

        // 5. Verificar palabras clave disparadoras configuradas (ej: agenda, cita, lavado, casco...)
        $triggerRaw = (string) ($settings->trigger_keywords ?? WhatsAppBotSetting::defaultValues($tenant)['trigger_keywords']);
        $triggerKeywords = array_values(array_filter(array_map(
            fn ($k) => $this->normalizeText($k),
            explode(',', $triggerRaw)
        )));

        $matchedTrigger = !empty($triggerKeywords) && $this->matchesAny($normalized, $triggerKeywords);

        // Si está en modo "solo palabras clave" y NO coincidió con ninguna, guardar silencio total
        if ($onlyKeywords && !$matchedTrigger) {
            return null;
        }

        // 6. Enrutar según intención detectada
        if ($this->matchesAny($normalized, ['asesor', 'humano', 'soporte', 'reclamo', 'queja'])) {
            return $this->buildHumanHandoffReply($tenant, $settings);
        }

        if ($this->matchesAny($normalized, ['precio', 'precios', 'servicio', 'servicios', 'catalogo', 'tarifa', 'cuanto vale', 'cuanto cuesta'])) {
            return $this->buildServicesListReply($tenant);
        }

        if ($this->matchesAny($normalized, ['agendar', 'agenda', 'cita', 'reservar', 'reserva', 'fecha', 'fechas', 'disponibilidad'])) {
            return $this->buildBookSelectServiceReply($tenant);
        }

        // Si coincidió con palabra clave general (ej. "lavado", "casco", "nitido") o modo abierto
        if ($matchedTrigger || $this->matchesAny($normalized, ['hola', 'buenas', 'buenos dias', 'buenas tardes', 'buenas noches', 'menu', 'inicio', 'info'])) {
            return $this->buildMainMenuReply(
                $tenant,
                $settings->welcome_message ?: WhatsAppBotSetting::defaultValues($tenant)['welcome_message'],
                'welcome'
            );
        }

        // Fallback (solo aplica cuando only_trigger_on_keywords = false)
        return $this->buildMainMenuReply(
            $tenant,
            $settings->fallback_message ?: WhatsAppBotSetting::defaultValues($tenant)['fallback_message'],
            'fallback'
        );
    }

    protected function buildMainMenuReply(Tenant $tenant, string $body, string $intent): array
    {
        return [
            'intent' => $intent,
            'step' => 'menu',
            'next_context' => null,
            'type' => 'buttons',
            'body' => trim($body),
            'footer' => $tenant->name ?: 'NÍTIDO',
            'buttons' => $this->mainMenuButtons(),
        ];
    }

    /**
     * Paso 1 de agendamiento: elegir servicio (lista interactiva con precios y calificaciones).
     */
    protected function buildBookSelectServiceReply(Tenant $tenant): array
    {
        $services = $this->getActiveServicesWithRatings($tenant);

        if ($services->isEmpty()) {
            return $this->buildMainMenuReply(
                $tenant,
                'En este momento no tenemos servicios activos para agendar. Escríbele a un asesor para ayudarte:',
                'services_empty'
            );
        }

        // Si solo existe 1 servicio activo, saltar directo a las fechas disponibles
        if ($services->count() === 1) {
            return $this->buildAvailableDatesReply($tenant, $services->first()->id, []);
        }

        $rows = [];
        foreach ($services as $svc) {
            $priceFormatted = '$' . number_format((float) $svc->base_price, 0, ',', '.');
            $reviewsCount = (int) ($svc->reviews_count ?? 0);
            $avg = $reviewsCount > 0 ? number_format(round((float) $svc->average_rating, 1), 1) : null;

            $desc = $avg
                ? "{$priceFormatted} · ★ {$avg} ({$reviewsCount} " . ($reviewsCount === 1 ? 'opinión' : 'opiniones') . ')'
                : "{$priceFormatted} · Lavado y desinfección";

            $rows[] = [
                'id' => 'book_svc_' . $svc->id,
                'title' => mb_substr($svc->name, 0, 24),
                'description' => mb_substr($desc, 0, 72),
            ];
        }

        return [
            'intent' => 'book_select_service',
            'step' => 'book_select_service',
            'next_context' => null,
            'type' => 'list',
            'header' => 'Agendar lavado de casco',
            'body' => 'Paso 1 de 2: Selecciona el servicio que deseas agendar para ver las fechas disponibles de recogida:',
            'footer' => 'Sin horarios fijos · Solo eliges la fecha',
            'button_label' => 'Elegir servicio',
            'sections' => [
                [
                    'title' => 'Servicios disponibles',
                    'rows' => $rows,
                ],
            ],
        ];
    }

    /**
     * Paso 2 de agendamiento: mostrar SOLO fechas disponibles para recogida del casco (SIN horarios).
     */
    protected function buildAvailableDatesReply(Tenant $tenant, int $serviceId, array $context): array
    {
        $service = Service::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('is_active', true)
            ->find($serviceId);

        if (!$service) {
            return $this->buildBookSelectServiceReply($tenant);
        }

        // Asegurar contexto de tenant activo para el servicio de disponibilidad
        app()->instance('active_tenant', $tenant);

        $allDates = $this->availabilityService->getAvailableDatesRange($service, 21, true);
        $availableDates = array_values(array_filter($allDates, fn ($d) => !empty($d['is_available'])));

        if (empty($availableDates)) {
            return [
                'intent' => 'book_no_dates',
                'step' => 'menu',
                'next_context' => null,
                'type' => 'buttons',
                'body' => "Por el momento no encontramos fechas disponibles en los próximos días para *{$service->name}*. Habla con un asesor para ayudarte a programar tu recogida:",
                'footer' => $tenant->name ?: 'NÍTIDO',
                'buttons' => [
                    ['id' => self::BTN_HUMAN, 'title' => 'Hablar con asesor'],
                    ['id' => self::BTN_MENU, 'title' => 'Menú principal'],
                ],
            ];
        }

        $rows = [];
        foreach (array_slice($availableDates, 0, 10) as $day) {
            $carbonDate = Carbon::parse($day['date'])->locale('es');
            $title = ucfirst($carbonDate->isoFormat('ddd D [de] MMM'));
            $remaining = $day['remaining_spots'] ?? null;
            $desc = ($remaining !== null && $remaining > 0)
                ? "Disponible · {$remaining} " . ($remaining === 1 ? 'cupo' : 'cupos') . ' para recogida'
                : 'Fecha disponible para recogida de casco';

            $rows[] = [
                'id' => 'book_date_' . $day['date'],
                'title' => mb_substr($title, 0, 24),
                'description' => mb_substr($desc, 0, 72),
            ];
        }

        $nextContext = array_merge($context, [
            'service_id' => $service->id,
            'service_name' => $service->name,
        ]);

        return [
            'intent' => 'book_select_date',
            'step' => 'book_select_date',
            'next_context' => $nextContext,
            'type' => 'list',
            'header' => 'Fechas disponibles',
            'body' => "Servicio: *{$service->name}*\n\nPaso 2 de 2: Elige la *fecha disponible* para la recogida de tu casco. Por este mismo chat coordinaremos la recogida ese día:",
            'footer' => 'Selecciona la fecha que prefieras',
            'button_label' => 'Ver fechas',
            'sections' => [
                [
                    'title' => 'Próximas fechas disponibles',
                    'rows' => $rows,
                ],
            ],
        ];
    }

    /**
     * Paso 3 de agendamiento: resumen antes de confirmar la cita (sin mostrar horarios).
     */
    protected function buildBookingConfirmationReply(Tenant $tenant, array $context): array
    {
        $serviceId = (int) ($context['service_id'] ?? 0);
        $dateStr = (string) ($context['date'] ?? '');
        $clientName = trim((string) ($context['client_name'] ?? 'Cliente'));

        $service = Service::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('is_active', true)
            ->find($serviceId);

        if (!$service || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateStr)) {
            return $this->buildBookSelectServiceReply($tenant);
        }

        $dateFormatted = ucfirst(Carbon::parse($dateStr)->locale('es')->isoFormat('dddd D [de] MMMM'));
        $priceFormatted = '$' . number_format((float) $service->base_price, 0, ',', '.');

        $body = "*Confirma tu reserva*\n\n"
            . "*Cliente:* {$clientName}\n"
            . "*Servicio:* {$service->name}\n"
            . "*Fecha de recogida:* {$dateFormatted}\n"
            . "*Valor del servicio:* {$priceFormatted} COP\n\n"
            . "Por este mismo chat coordinaremos la recogida y entrega de tu casco. ¿Confirmamos tu cupo?";

        return [
            'intent' => 'book_confirm_summary',
            'step' => 'book_confirm',
            'next_context' => $context,
            'type' => 'buttons',
            'body' => $body,
            'footer' => $tenant->name ?: 'NÍTIDO',
            'buttons' => [
                ['id' => self::BTN_CONFIRM_BOOKING, 'title' => 'Confirmar cita'],
                ['id' => 'book_svc_' . $service->id, 'title' => 'Cambiar fecha'],
                ['id' => self::BTN_MENU, 'title' => 'Cancelar'],
            ],
        ];
    }

    /**
     * Paso 4 de agendamiento: crea la cita real en BD (o simulada si isSimulation = true).
     */
    protected function completeWhatsAppBooking(
        Tenant $tenant,
        array $context,
        string $clientPhone,
        bool $isSimulation
    ): array {
        $serviceId = (int) ($context['service_id'] ?? 0);
        $dateStr = (string) ($context['date'] ?? '');
        $clientName = trim((string) ($context['client_name'] ?? 'Cliente'));

        $service = Service::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('is_active', true)
            ->find($serviceId);

        if (!$service || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateStr)) {
            return $this->buildBookSelectServiceReply($tenant);
        }

        $date = Carbon::parse($dateStr);
        $dateFormatted = ucfirst($date->locale('es')->isoFormat('dddd D [de] MMMM'));
        $priceFormatted = '$' . number_format((float) $service->base_price, 0, ',', '.');

        // En el Simulador en Vivo del panel admin no creamos citas reales en BD
        if ($isSimulation) {
            $body = "*Reserva Confirmada (Simulación)*\n\n"
                . "*Código:* #NT-SIM-DEMO\n"
                . "*Cliente:* {$clientName}\n"
                . "*Servicio:* {$service->name}\n"
                . "*Fecha de recogida:* {$dateFormatted}\n"
                . "*Valor:* {$priceFormatted} COP\n\n"
                . "En WhatsApp real esta cita queda registrada automáticamente en tu agenda y te llega la alerta de nueva reserva.";

            return [
                'intent' => 'book_completed_sim',
                'step' => 'menu',
                'next_context' => null,
                'type' => 'buttons',
                'body' => $body,
                'footer' => $tenant->name ?: 'NÍTIDO',
                'buttons' => $this->mainMenuButtons(),
            ];
        }

        app()->instance('active_tenant', $tenant);

        // Validar disponibilidad real y crear cita en transacción
        $result = DB::transaction(function () use ($tenant, $service, $date, $clientName, $clientPhone) {
            if ($date->isToday() && Carbon::now()->hour >= 17) {
                return ['error' => 'Los cupos de recogida para hoy ya cerraron. Por favor selecciona una fecha a partir de mañana.'];
            }

            $dateCheck = $this->availabilityService->getDateAvailability($service, $date);
            if (empty($dateCheck['is_available'])) {
                return ['error' => 'Los cupos para esa fecha ya se agotaron. Por favor selecciona otra fecha disponible.'];
            }

            $maxDaily = $tenant->getMaxDailyCapacity();
            if ($maxDaily !== null) {
                $usedDaily = Appointment::countActiveForDate($date, null, $tenant->id, true);
                if ($usedDaily >= $maxDaily) {
                    return ['error' => 'Los cupos para esa fecha acaban de completarse. Por favor elige otro día disponible.'];
                }
            }

            $schedule = WorkingSchedule::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->where('day_of_week', $date->dayOfWeek)
                ->first();
            $scheduleOpen = $schedule ? substr($schedule->open_time, 0, 5) : '17:00';
            $startTime = $scheduleOpen >= '17:00' ? $scheduleOpen : '17:00';
            $endTime = Carbon::parse($date->toDateString() . ' ' . $startTime)
                ->addMinutes($service->duration_minutes)
                ->format('H:i:s');

            $appointment = new Appointment([
                'tenant_id' => $tenant->id,
                'service_id' => $service->id,
                'services_payload' => [[
                    'id' => $service->id,
                    'name' => $service->name,
                    'duration_minutes' => (int) $service->duration_minutes,
                    'base_price' => (float) $service->base_price,
                    'deposit_amount' => (float) $service->deposit_amount,
                ]],
                'client_name' => $clientName,
                'client_phone' => $clientPhone,
                'appointment_date' => $date->toDateString(),
                'start_time' => $startTime . ':00',
                'end_time' => $endTime,
                'total_amount' => $service->base_price,
                'deposit_amount' => 0,
                'deposit_paid' => 0,
                'balance_due' => $service->base_price,
                'payment_method' => PaymentMethod::CASH_AT_LOCATION,
                'status' => AppointmentStatus::CONFIRMED,
                'client_notes' => 'Reserva agendada desde Bot WhatsApp',
            ]);

            // El bot responde directamente en este chat, evitamos mensaje duplicado al cliente
            $appointment->skipObserverClientWhatsApp = true;
            $appointment->save();

            return ['appointment' => $appointment];
        });

        if (!empty($result['error'])) {
            return [
                'intent' => 'book_date_full',
                'step' => 'book_select_date',
                'next_context' => ['service_id' => $service->id, 'service_name' => $service->name, 'client_name' => $clientName],
                'type' => 'buttons',
                'body' => $result['error'],
                'footer' => $tenant->name ?: 'NÍTIDO',
                'buttons' => [
                    ['id' => 'book_svc_' . $service->id, 'title' => 'Elegir otra fecha'],
                    ['id' => self::BTN_HUMAN, 'title' => 'Hablar con asesor'],
                ],
            ];
        }

        /** @var Appointment $appointment */
        $appointment = $result['appointment'];
        $voucherUrl = $this->resolvePortalUrl($tenant) . "/reserva/confirmacion/{$appointment->appointment_number}";

        $body = "*Reserva Confirmada en " . ($tenant->name ?: 'NÍTIDO') . "*\n\n"
            . "*Código:* #{$appointment->appointment_number}\n"
            . "*Cliente:* {$appointment->client_name}\n"
            . "*Servicio:* {$service->name}\n"
            . "*Fecha de recogida:* {$dateFormatted}\n"
            . "*Valor:* {$priceFormatted} COP\n\n"
            . "Por este mismo chat coordinaremos contigo la recogida y entrega de tu casco.\n\n"
            . "Resumen digital:\n{$voucherUrl}";

        return [
            'intent' => 'book_completed',
            'step' => 'idle',
            'next_context' => null,
            'type' => 'text',
            'body' => $body,
        ];
    }

    /**
     * Lista interactiva con los servicios activos, precios y calificaciones reales desde BD.
     */
    protected function buildServicesListReply(Tenant $tenant): array
    {
        $services = $this->getActiveServicesWithRatings($tenant);

        if ($services->isEmpty()) {
            return $this->buildMainMenuReply(
                $tenant,
                'En este momento estamos actualizando nuestro catálogo de servicios. Puedes hablar con un asesor:',
                'services_empty'
            );
        }

        $rows = [];
        foreach ($services as $svc) {
            $priceFormatted = '$' . number_format((float) $svc->base_price, 0, ',', '.');
            $reviewsCount = (int) ($svc->reviews_count ?? 0);
            $avg = $reviewsCount > 0 ? number_format(round((float) $svc->average_rating, 1), 1) : null;

            $desc = $avg
                ? "{$priceFormatted} · ★ {$avg} ({$reviewsCount} " . ($reviewsCount === 1 ? 'opinión' : 'opiniones') . ')'
                : "{$priceFormatted} · Lavado y desinfección";

            $rows[] = [
                'id' => 'svc_' . $svc->id,
                'title' => mb_substr($svc->name, 0, 24),
                'description' => mb_substr($desc, 0, 72),
            ];
        }

        $brand = $tenant->name ?: 'NÍTIDO';

        return [
            'intent' => 'services_list',
            'step' => 'services_list',
            'next_context' => null,
            'type' => 'list',
            'header' => "Servicios {$brand}",
            'body' => "Estos son nuestros servicios activos con precios y calificaciones verificadas de clientes. Toca uno para ver el detalle y agendar tu fecha de recogida:",
            'footer' => 'Selecciona un servicio para ver más',
            'button_label' => 'Ver servicios',
            'sections' => [
                [
                    'title' => 'Catálogo disponible',
                    'rows' => $rows,
                ],
            ],
        ];
    }

    /**
     * Ficha detallada de un servicio específico con su calificación, reseñas y botón directo para agendar.
     */
    protected function buildServiceDetailReply(Tenant $tenant, int $serviceId): array
    {
        $service = Service::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('is_active', true)
            ->withCount(['reviews as reviews_count' => fn ($q) => $q->where('is_public', true)])
            ->withAvg(['reviews as average_rating' => fn ($q) => $q->where('is_public', true)], 'rating')
            ->find($serviceId);

        if (!$service) {
            return $this->buildServicesListReply($tenant);
        }

        $priceFormatted = '$' . number_format((float) $service->base_price, 0, ',', '.');
        $reviewsCount = (int) ($service->reviews_count ?? 0);
        $avg = $reviewsCount > 0 ? number_format(round((float) $service->average_rating, 1), 1) : null;

        $lines = [
            "*{$service->name}*",
            '',
            "Precio: *{$priceFormatted} COP*",
        ];

        if ($avg) {
            $lines[] = "Calificación: *★ {$avg} / 5.0* ({$reviewsCount} " . ($reviewsCount === 1 ? 'opinión verificada' : 'opiniones verificadas') . ')';
        }

        if (!empty($service->description)) {
            $lines[] = '';
            $lines[] = trim((string) $service->description);
        }

        $topReviews = $service->reviews()
            ->withoutGlobalScopes()
            ->where('is_public', true)
            ->whereNotNull('comment')
            ->where('comment', '!=', '')
            ->orderByDesc('is_featured')
            ->orderByDesc('rating')
            ->orderByDesc('created_at')
            ->limit(2)
            ->get();

        if ($topReviews->isNotEmpty()) {
            $lines[] = '';
            $lines[] = '*Opiniones de clientes:*';
            foreach ($topReviews as $rev) {
                $shortComment = mb_substr(trim((string) $rev->comment), 0, 120);
                $lines[] = "★ {$rev->rating}.0 — \"{$shortComment}\" ({$rev->client_name})";
            }
        }

        return [
            'intent' => 'service_detail',
            'step' => 'service_detail',
            'next_context' => ['service_id' => $service->id, 'service_name' => $service->name],
            'type' => 'buttons',
            'body' => implode("\n", $lines),
            'footer' => $tenant->name ?: 'NÍTIDO',
            'buttons' => [
                ['id' => 'book_svc_' . $service->id, 'title' => 'Agendar este servicio'],
                ['id' => self::BTN_SERVICES, 'title' => 'Ver otros servicios'],
                ['id' => self::BTN_HUMAN, 'title' => 'Hablar con asesor'],
            ],
        ];
    }

    /**
     * Transferencia a asesor humano (pausa el bot en esta conversación).
     */
    protected function buildHumanHandoffReply(Tenant $tenant, WhatsAppBotSetting $settings): array
    {
        $msg = trim((string) ($settings->handoff_message ?: WhatsAppBotSetting::defaultValues($tenant)['handoff_message']));

        return [
            'intent' => 'human_handoff',
            'step' => 'human_handoff',
            'next_context' => null,
            'type' => 'text',
            'body' => $msg,
            'trigger_handoff' => true,
        ];
    }

    protected function getActiveServicesWithRatings(Tenant $tenant)
    {
        return Service::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('is_active', true)
            ->withCount(['reviews as reviews_count' => fn ($q) => $q->where('is_public', true)])
            ->withAvg(['reviews as average_rating' => fn ($q) => $q->where('is_public', true)], 'rating')
            ->orderByDesc('is_favorite')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->limit(10)
            ->get();
    }

    protected function dispatchReply(Tenant $tenant, string $phone, array $reply): array
    {
        $type = $reply['type'] ?? 'text';

        if ($type === 'buttons' && !empty($reply['buttons'])) {
            return $this->whatsAppService->sendInteractiveButtonsViaMeta(
                phone: $phone,
                bodyText: (string) ($reply['body'] ?? ''),
                buttons: $reply['buttons'],
                tenant: $tenant,
                footerText: $reply['footer'] ?? null
            );
        }

        if ($type === 'list' && !empty($reply['sections'])) {
            return $this->whatsAppService->sendInteractiveListViaMeta(
                phone: $phone,
                bodyText: (string) ($reply['body'] ?? ''),
                buttonLabel: (string) ($reply['button_label'] ?? 'Ver opciones'),
                sections: $reply['sections'],
                tenant: $tenant,
                headerText: $reply['header'] ?? null,
                footerText: $reply['footer'] ?? null
            );
        }

        return $this->whatsAppService->sendViaMetaWithDetails(
            phone: $phone,
            message: (string) ($reply['body'] ?? ''),
            tenant: $tenant
        );
    }

    protected function mainMenuButtons(): array
    {
        return [
            ['id' => self::BTN_BOOK, 'title' => 'Agendar lavado'],
            ['id' => self::BTN_SERVICES, 'title' => 'Servicios y precios'],
            ['id' => self::BTN_HUMAN, 'title' => 'Hablar con asesor'],
        ];
    }

    protected function resolvePortalUrl(Tenant $tenant): string
    {
        if (!empty($tenant->domain)) {
            $domain = trim($tenant->domain);
            return str_starts_with($domain, 'http') ? $domain : "https://{$domain}";
        }

        return rtrim((string) config('app.url', 'https://nitido.nuvex-tecnologia.com'), '/');
    }

    protected function normalizeText(string $text): string
    {
        $ascii = Str::ascii(mb_strtolower(trim($text)));
        return (string) preg_replace('/\s+/', ' ', $ascii);
    }

    protected function matchesAny(string $normalizedText, array $keywords): bool
    {
        if ($normalizedText === '') {
            return false;
        }

        foreach ($keywords as $kw) {
            if ($kw !== '' && str_contains($normalizedText, $kw)) {
                return true;
            }
        }

        return false;
    }
}
