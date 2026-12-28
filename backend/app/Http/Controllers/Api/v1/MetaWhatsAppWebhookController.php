<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessIncomingWhatsAppMessageJob;
use App\Jobs\RetryAppointmentReminderJob;
use App\Models\Appointment;
use App\Models\ReminderJobRun;
use App\Models\ReminderJobRunLog;
use App\Models\Tenant;
use App\Services\WhatsAppNotificationService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Webhook oficial de Meta WhatsApp Cloud API.
 *
 * GET  /api/v1/webhooks/whatsapp  -> Verificación (hub.challenge) al registrar el webhook en Meta.
 * POST /api/v1/webhooks/whatsapp  -> Recepción de estados (sent/delivered/read/failed) y mensajes entrantes.
 */
class MetaWhatsAppWebhookController extends Controller
{
    /**
     * Códigos de error transitorios de Meta que ameritan reintento automático en cola.
     */
    protected const RETRYABLE_META_ERROR_CODES = [
        130429, // Rate limit hit
        131000, // Something went wrong (transient)
        131016, // Service temporarily unavailable
        131056, // Pair rate limit hit
    ];

    /**
     * Jerarquía de estados de entrega para no degradar un estado ya avanzado.
     *
     * @var array<string, int>
     */
    protected const STATUS_PRIORITY = [
        'pending' => 0,
        'failed' => 1,
        'sent' => 2,
        'delivered' => 3,
        'read' => 4,
        'confirmed' => 5,
    ];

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
     * Recepción de eventos enviados por Meta.
     */
    public function handle(Request $request): JsonResponse
    {
        if (! $this->hasValidSignature($request)) {
            Log::warning('[WhatsApp Meta Webhook] Firma X-Hub-Signature-256 inválida.');
            return response()->json(['success' => false], 401);
        }

        $payload = $request->json()->all();

        try {
            foreach ($payload['entry'] ?? [] as $entry) {
                foreach ($entry['changes'] ?? [] as $change) {
                    $value = $change['value'] ?? [];

                    // Estados de entrega de mensajes enviados por el sistema
                    foreach ($value['statuses'] ?? [] as $status) {
                        $state = strtolower((string) ($status['status'] ?? 'unknown'));
                        $recipient = (string) ($status['recipient_id'] ?? '');
                        $wamid = (string) ($status['id'] ?? '');
                        $timestamp = isset($status['timestamp']) && is_numeric($status['timestamp'])
                            ? Carbon::createFromTimestamp((int) $status['timestamp'])
                            : now();

                        if ($state === 'failed') {
                            $error = $status['errors'][0] ?? [];
                            $errorCode = isset($error['code']) ? (int) $error['code'] : 0;
                            $errorDetail = $error['error_data']['details']
                                ?? $error['message']
                                ?? $error['title']
                                ?? 'Sin detalle de Meta';
                            $formattedError = "(#" . ($errorCode ?: '?') . ') ' . $errorDetail;

                            Log::warning("[WhatsApp Meta Webhook] Mensaje {$wamid} a +{$recipient} FALLÓ: {$formattedError}");
                            $this->syncDeliveryStatus($wamid, 'failed', $formattedError, $errorCode, $timestamp);
                        } else {
                            Log::info("[WhatsApp Meta Webhook] Mensaje {$wamid} a +{$recipient}: {$state}");
                            if (in_array($state, ['sent', 'delivered', 'read'], true)) {
                                $this->syncDeliveryStatus($wamid, $state, null, 0, $timestamp);
                            }
                        }
                    }

                    // Mensajes entrantes (abren la ventana de servicio gratuita de 24h)
                    $inboundMessages = $value['messages'] ?? [];
                    if (!empty($inboundMessages)) {
                        $phoneNumberId = trim((string) ($value['metadata']['phone_number_id'] ?? ''));
                        $tenant = $this->resolveTenantByPhoneNumberId($phoneNumberId);
                        $contactName = $value['contacts'][0]['profile']['name'] ?? null;

                        foreach ($inboundMessages as $message) {
                            $from = trim((string) ($message['from'] ?? ''));
                            $wamid = trim((string) ($message['id'] ?? ''));
                            $type = (string) ($message['type'] ?? 'text');
                            $interactiveId = $message['interactive']['button_reply']['id']
                                ?? $message['interactive']['list_reply']['id']
                                ?? $message['button']['payload']
                                ?? null;

                            $text = $message['text']['body']
                                ?? $message['button']['text']
                                ?? $message['interactive']['button_reply']['title']
                                ?? $message['interactive']['list_reply']['title']
                                ?? "[{$type}]";

                            Log::info("[WhatsApp Meta Webhook] Mensaje entrante de +{$from}: {$text}");

                            if ($tenant && $from !== '') {
                                ProcessIncomingWhatsAppMessageJob::dispatch(
                                    tenantId: $tenant->id,
                                    fromPhone: $from,
                                    text: (string) $text,
                                    interactiveId: $interactiveId ? (string) $interactiveId : null,
                                    wamid: $wamid ?: null,
                                    contactName: $contactName ? (string) $contactName : null,
                                    messageType: $type
                                );
                            }
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            // Nunca devolver error a Meta para evitar reintentos masivos
            Log::error('[WhatsApp Meta Webhook] Error procesando payload: ' . $e->getMessage());
        }

        return response()->json(['success' => true]);
    }

    /**
     * Sincroniza el estado real reportado por Meta (delivered/read/failed) con appointments y reminder_job_run_logs.
     */
    protected function syncDeliveryStatus(
        string $wamid,
        string $newState,
        ?string $errorMessage,
        int $errorCode,
        Carbon $eventAt
    ): void {
        if ($wamid === '') {
            return;
        }

        $appointment = null;
        if (Schema::hasColumn('appointments', 'reminder_whatsapp_message_id')) {
            $appointment = Appointment::withoutGlobalScopes()
                ->where('reminder_whatsapp_message_id', $wamid)
                ->first();
        }

        $log = null;
        if (Schema::hasTable('reminder_job_run_logs') && Schema::hasColumn('reminder_job_run_logs', 'whatsapp_message_id')) {
            $log = ReminderJobRunLog::where('whatsapp_message_id', $wamid)
                ->latest('id')
                ->first();
        }

        if (!$appointment && $log && $log->appointment_id) {
            $appointment = Appointment::withoutGlobalScopes()->find($log->appointment_id);
        }

        if (!$appointment && !$log) {
            return;
        }

        $shortError = $errorMessage ? mb_substr($errorMessage, 0, 250) : null;

        if ($appointment && $this->shouldApplyStatus($appointment->reminder_whatsapp_status, $newState)) {
            $aptUpdate = [
                'reminder_whatsapp_status' => $newState,
                'reminder_whatsapp_error' => $newState === 'failed' ? $shortError : null,
            ];
            if (in_array($newState, ['delivered', 'read'], true) && Schema::hasColumn('appointments', 'reminder_whatsapp_delivered_at')) {
                $aptUpdate['reminder_whatsapp_delivered_at'] = $appointment->reminder_whatsapp_delivered_at ?? $eventAt;
            }
            $appointment->updateQuietly($aptUpdate);
        }

        if ($log && $this->shouldApplyStatus($log->whatsapp_status, $newState)) {
            $logUpdate = [
                'whatsapp_status' => $newState,
                'whatsapp_error' => $newState === 'failed' ? $shortError : null,
            ];
            if (in_array($newState, ['delivered', 'read'], true) && Schema::hasColumn('reminder_job_run_logs', 'whatsapp_delivered_at')) {
                $logUpdate['whatsapp_delivered_at'] = $log->whatsapp_delivered_at ?? $eventAt;
            }
            $log->update($logUpdate);

            // Actualizar contadores del run si cambió a failed
            if ($newState === 'failed' && $log->reminder_job_run_id && Schema::hasTable('reminder_job_runs')) {
                $run = ReminderJobRun::find($log->reminder_job_run_id);
                if ($run) {
                    $sentTotal = ReminderJobRunLog::where('reminder_job_run_id', $run->id)
                        ->whereIn('whatsapp_status', ['sent', 'delivered', 'read', 'confirmed'])
                        ->count();
                    $failedTotal = ReminderJobRunLog::where('reminder_job_run_id', $run->id)
                        ->where('whatsapp_status', 'failed')
                        ->count();
                    $run->update([
                        'sent_count' => $sentTotal,
                        'failed_count' => $failedTotal,
                    ]);
                }
            }
        }

        // Si Meta reportó fallo real en entrega: reintentar si es transitorio o alertar a la administradora
        if ($newState === 'failed' && $appointment) {
            if (in_array($errorCode, self::RETRYABLE_META_ERROR_CODES, true)) {
                RetryAppointmentReminderJob::dispatch(
                    appointmentId: $appointment->id,
                    reminderLogId: $log?->id,
                    triggerReason: "Webhook Meta reportó fallo transitorio {$shortError}"
                )->delay(now()->addMinutes(2));
            } else {
                app(WhatsAppNotificationService::class)
                    ->sendAdminReminderFailureAlert($appointment, $shortError ?: 'Fallo de entrega reportado por Meta');
            }
        }
    }

    /**
     * Determina si la transición de estado es válida sin degradar entregas ya confirmadas.
     */
    protected function shouldApplyStatus(?string $currentState, string $newState): bool
    {
        $current = strtolower((string) ($currentState ?: 'pending'));
        if ($newState === 'failed') {
            return !in_array($current, ['delivered', 'read', 'confirmed'], true);
        }

        $currentRank = self::STATUS_PRIORITY[$current] ?? 0;
        $newRank = self::STATUS_PRIORITY[$newState] ?? 0;

        return $newRank >= $currentRank;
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

    /**
     * Resuelve el Tenant dueño del phone_number_id reportado por Meta Cloud API.
     */
    protected function resolveTenantByPhoneNumberId(string $phoneNumberId): ?Tenant
    {
        if ($phoneNumberId !== '') {
            $tenant = Tenant::query()
                ->where('meta_phone_number_id', $phoneNumberId)
                ->where('is_active', true)
                ->first();

            if ($tenant) {
                return $tenant;
            }
        }

        return Tenant::query()->where('is_active', true)->orderBy('id')->first();
    }
}
