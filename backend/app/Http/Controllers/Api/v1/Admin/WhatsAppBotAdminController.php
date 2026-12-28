<?php

namespace App\Http\Controllers\Api\v1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Models\WhatsAppBotConversation;
use App\Models\WhatsAppBotMessage;
use App\Models\WhatsAppBotSetting;
use App\Services\WhatsAppBotService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WhatsAppBotAdminController extends Controller
{
    public function __construct(
        protected WhatsAppBotService $botService
    ) {}

    protected function resolveActiveTenant(Request $request): Tenant
    {
        if (app()->has('active_tenant') && app('active_tenant') instanceof Tenant) {
            return app('active_tenant');
        }

        $tenantId = $request->user()?->tenant_id;
        if ($tenantId) {
            $tenant = Tenant::find($tenantId);
            if ($tenant) {
                return $tenant;
            }
        }

        return Tenant::where('is_active', true)->firstOrFail();
    }

    /**
     * Obtiene configuración del bot y métricas resumen para el dashboard del módulo.
     */
    public function getSettings(Request $request): JsonResponse
    {
        $tenant = $this->resolveActiveTenant($request);
        $settings = WhatsAppBotSetting::forTenant($tenant);

        $totalConversations = WhatsAppBotConversation::query()->count();
        $humanHandoffCount = WhatsAppBotConversation::query()
            ->where('status', WhatsAppBotConversation::STATUS_HUMAN_HANDOFF)
            ->where(function ($q) {
                $q->whereNull('handoff_until')
                  ->orWhere('handoff_until', '>', now());
            })
            ->count();

        $botRepliesToday = WhatsAppBotMessage::query()
            ->where('direction', 'outbound')
            ->whereDate('created_at', today())
            ->count();

        $totalBotReplies = WhatsAppBotMessage::query()
            ->where('direction', 'outbound')
            ->count();

        return response()->json([
            'success' => true,
            'data' => [
                'settings' => [
                    'is_enabled' => (bool) $settings->is_enabled,
                    'only_trigger_on_keywords' => (bool) ($settings->only_trigger_on_keywords ?? true),
                    'trigger_keywords' => $settings->trigger_keywords ?? 'agenda, agendar, cita, lavado, casco, nitido, precio, precios, servicio, servicios',
                    'welcome_message' => $settings->welcome_message,
                    'schedule_info_message' => $settings->schedule_info_message,
                    'handoff_message' => $settings->handoff_message,
                    'fallback_message' => $settings->fallback_message,
                    'handoff_pause_minutes' => (int) $settings->handoff_pause_minutes,
                    'cooldown_seconds' => (int) $settings->cooldown_seconds,
                    'keyword_rules' => $settings->keyword_rules ?? [],
                ],
                'stats' => [
                    'total_conversations' => $totalConversations,
                    'human_handoff_count' => $humanHandoffCount,
                    'bot_replies_today' => $botRepliesToday,
                    'total_bot_replies' => $totalBotReplies,
                ],
                'webhook_url' => url('/api/v1/webhooks/whatsapp'),
            ],
        ]);
    }

    /**
     * Actualiza configuración, mensajes y reglas de palabras clave del bot.
     */
    public function updateSettings(Request $request): JsonResponse
    {
        $tenant = $this->resolveActiveTenant($request);
        $settings = WhatsAppBotSetting::forTenant($tenant);

        $validated = $request->validate([
            'is_enabled' => 'required|boolean',
            'only_trigger_on_keywords' => 'sometimes|boolean',
            'trigger_keywords' => 'nullable|string|max:500',
            'welcome_message' => 'required|string|max:1000',
            'schedule_info_message' => 'required|string|max:1000',
            'handoff_message' => 'required|string|max:1000',
            'fallback_message' => 'required|string|max:1000',
            'handoff_pause_minutes' => 'required|integer|min:5|max:10080',
            'cooldown_seconds' => 'required|integer|min:0|max:300',
            'keyword_rules' => 'nullable|array|max:30',
            'keyword_rules.*.id' => 'nullable|string|max:64',
            'keyword_rules.*.keywords' => 'required|string|max:255',
            'keyword_rules.*.response' => 'required|string|max:1000',
            'keyword_rules.*.is_active' => 'required|boolean',
        ]);

        $cleanRules = [];
        foreach ($validated['keyword_rules'] ?? [] as $idx => $rule) {
            $cleanRules[] = [
                'id' => !empty($rule['id']) ? trim((string) $rule['id']) : 'rule_' . ($idx + 1),
                'keywords' => trim((string) $rule['keywords']),
                'response' => trim((string) $rule['response']),
                'is_active' => (bool) $rule['is_active'],
            ];
        }

        $settings->update([
            'is_enabled' => (bool) $validated['is_enabled'],
            'only_trigger_on_keywords' => array_key_exists('only_trigger_on_keywords', $validated)
                ? (bool) $validated['only_trigger_on_keywords']
                : (bool) ($settings->only_trigger_on_keywords ?? true),
            'trigger_keywords' => array_key_exists('trigger_keywords', $validated)
                ? trim((string) ($validated['trigger_keywords'] ?? ''))
                : $settings->trigger_keywords,
            'welcome_message' => trim((string) $validated['welcome_message']),
            'schedule_info_message' => trim((string) $validated['schedule_info_message']),
            'handoff_message' => trim((string) $validated['handoff_message']),
            'fallback_message' => trim((string) $validated['fallback_message']),
            'handoff_pause_minutes' => (int) $validated['handoff_pause_minutes'],
            'cooldown_seconds' => (int) $validated['cooldown_seconds'],
            'keyword_rules' => $cleanRules,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Configuración del bot guardada correctamente.',
            'data' => $settings->fresh(),
        ]);
    }

    /**
     * Simula en tiempo real una respuesta del bot sin enviar mensajes reales.
     */
    public function simulate(Request $request): JsonResponse
    {
        $tenant = $this->resolveActiveTenant($request);

        $validated = $request->validate([
            'text' => 'nullable|string|max:500',
            'interactive_id' => 'nullable|string|max:256',
            'current_step' => 'nullable|string|max:64',
            'context' => 'nullable|array',
        ]);

        $text = trim((string) ($validated['text'] ?? ''));
        $interactiveId = isset($validated['interactive_id']) ? trim((string) $validated['interactive_id']) : null;
        $currentStep = isset($validated['current_step']) ? trim((string) $validated['current_step']) : null;
        $context = is_array($validated['context'] ?? null) ? $validated['context'] : [];

        if ($text === '' && empty($interactiveId)) {
            $text = 'hola';
        }

        $result = $this->botService->simulate($tenant, $text, $interactiveId ?: null, $currentStep ?: null, $context);

        return response()->json([
            'success' => true,
            'data' => $result,
        ]);
    }

    /**
     * Listado paginado de conversaciones registradas por el bot.
     */
    public function conversations(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => 'nullable|string|in:all,bot_active,human_handoff',
            'search' => 'nullable|string|max:120',
            'per_page' => 'nullable|integer|min:1|max:50',
        ]);

        $query = WhatsAppBotConversation::query()
            ->withCount('messages');

        $status = $validated['status'] ?? 'all';
        if ($status === 'bot_active') {
            $query->where(function ($q) {
                $q->where('status', WhatsAppBotConversation::STATUS_BOT_ACTIVE)
                  ->orWhere(function ($sub) {
                      $sub->where('status', WhatsAppBotConversation::STATUS_HUMAN_HANDOFF)
                          ->whereNotNull('handoff_until')
                          ->where('handoff_until', '<=', now());
                  });
            });
        } elseif ($status === 'human_handoff') {
            $query->where('status', WhatsAppBotConversation::STATUS_HUMAN_HANDOFF)
                ->where(function ($q) {
                    $q->whereNull('handoff_until')
                      ->orWhere('handoff_until', '>', now());
                });
        }

        if (!empty($validated['search'])) {
            $term = '%' . trim($validated['search']) . '%';
            $query->where(function ($q) use ($term) {
                $q->where('phone', 'LIKE', $term)
                  ->orWhere('contact_name', 'LIKE', $term)
                  ->orWhere('last_message_preview', 'LIKE', $term);
            });
        }

        $perPage = (int) ($validated['per_page'] ?? 12);
        $paginated = $query
            ->orderByDesc('last_inbound_at')
            ->orderByDesc('updated_at')
            ->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => collect($paginated->items())->map(fn (WhatsAppBotConversation $c) => $this->formatConversation($c)),
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
            ],
        ]);
    }

    /**
     * Detalle e historial de mensajes de una conversación específica.
     */
    public function showConversation(int $id): JsonResponse
    {
        $conversation = WhatsAppBotConversation::query()->findOrFail($id);

        if ($conversation->unread_handoff) {
            $conversation->update(['unread_handoff' => false]);
        }

        $messages = $conversation->messages()
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(100)
            ->get()
            ->map(fn (WhatsAppBotMessage $m) => [
                'id' => $m->id,
                'direction' => $m->direction,
                'message_type' => $m->message_type,
                'body' => $m->body,
                'payload' => $m->payload,
                'created_at' => $m->created_at?->toIso8601String(),
                'time_formatted' => $m->created_at?->locale('es')->translatedFormat('d M, h:i A'),
            ]);

        return response()->json([
            'success' => true,
            'data' => [
                'conversation' => $this->formatConversation($conversation),
                'messages' => $messages,
            ],
        ]);
    }

    /**
     * Pausa o reactiva el bot manualmente para una conversación.
     */
    public function togglePause(Request $request, int $id): JsonResponse
    {
        $tenant = $this->resolveActiveTenant($request);
        $settings = WhatsAppBotSetting::forTenant($tenant);
        $conversation = WhatsAppBotConversation::query()->findOrFail($id);

        if ($conversation->isPausedForHuman()) {
            $conversation->update([
                'status' => WhatsAppBotConversation::STATUS_BOT_ACTIVE,
                'handoff_until' => null,
                'unread_handoff' => false,
            ]);
            $msg = 'Bot reactivado para esta conversación.';
        } else {
            $pauseMinutes = max(5, (int) ($settings->handoff_pause_minutes ?: 720));
            $conversation->update([
                'status' => WhatsAppBotConversation::STATUS_HUMAN_HANDOFF,
                'handoff_until' => now()->addMinutes($pauseMinutes),
                'unread_handoff' => false,
            ]);
            $msg = 'Bot pausado para que puedas atender al cliente manualmente.';
        }

        return response()->json([
            'success' => true,
            'message' => $msg,
            'data' => $this->formatConversation($conversation->fresh()),
        ]);
    }

    protected function formatConversation(WhatsAppBotConversation $c): array
    {
        $isPaused = $c->isPausedForHuman();

        return [
            'id' => $c->id,
            'phone' => $c->phone,
            'contact_name' => $c->contact_name ?: 'Cliente WhatsApp',
            'whatsapp_url' => 'https://wa.me/' . preg_replace('/\D/', '', (string) $c->phone),
            'status' => $isPaused ? WhatsAppBotConversation::STATUS_HUMAN_HANDOFF : WhatsAppBotConversation::STATUS_BOT_ACTIVE,
            'is_paused' => $isPaused,
            'handoff_until' => $isPaused ? $c->handoff_until?->toIso8601String() : null,
            'handoff_until_formatted' => $isPaused && $c->handoff_until
                ? $c->handoff_until->locale('es')->translatedFormat('d M, h:i A')
                : null,
            'unread_handoff' => (bool) $c->unread_handoff,
            'last_message_preview' => $c->last_message_preview,
            'messages_count' => (int) ($c->messages_count ?? 0),
            'last_inbound_at' => $c->last_inbound_at?->toIso8601String(),
            'last_activity_formatted' => ($c->last_inbound_at ?? $c->updated_at)?->locale('es')->translatedFormat('d M, h:i A'),
        ];
    }
}
