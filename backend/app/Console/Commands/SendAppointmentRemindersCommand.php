<?php

namespace App\Console\Commands;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\ReminderJobRun;
use App\Models\ReminderJobRunLog;
use App\Services\AppointmentMailNotificationService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class SendAppointmentRemindersCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'appointments:send-reminders
        {--date= : Fecha específica a recordar (Y-m-d)}
        {--target=auto : Modo de cálculo (auto, tomorrow, next-day, next-business-day)}
        {--force : Enviar incluso si ya se envió}
        {--source=cron : Origen de la ejecución (cron, manual, cli)}
        {--triggered-by= : ID del usuario que disparó la ejecución manual}';

    /**
     * Estados de cita elegibles para recibir recordatorios programados.
     *
     * @var array<int, AppointmentStatus>
     */
    public const ELIGIBLE_STATUSES = [
        AppointmentStatus::CONFIRMED,
        AppointmentStatus::PENDING_CONFIRMATION,
    ];

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Envía recordatorios (WhatsApp y Email) a clientas con citas confirmadas o pendientes de confirmación (Lunes a Viernes para día siguiente, Sábados para siguiente día hábil)';

    public function __construct(
        protected AppointmentMailNotificationService $mailService,
        protected \App\Services\WhatsAppNotificationService $whatsAppService,
        protected \App\Services\ColombianHolidayService $holidayService
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $startedMicrotime = microtime(true);
        $tz = config('app.timezone', 'America/Bogota');
        $now = Carbon::now($tz);
        $targetMode = strtolower((string) ($this->option('target') ?: 'auto'));
        $explicitDate = $this->option('date');
        $rawSource = strtolower((string) ($this->option('source') ?: 'cron'));
        $triggerSource = in_array($rawSource, ['cron', 'manual', 'cli'], true) ? $rawSource : 'cron';
        $rawTriggeredBy = $this->option('triggered-by');
        $triggeredByUserId = is_numeric($rawTriggeredBy) && (int) $rawTriggeredBy > 0 ? (int) $rawTriggeredBy : null;

        $rangeStartDateStr = null;

        if (!empty($explicitDate)) {
            $targetDate = Carbon::parse($explicitDate, $tz);
            $effectiveMode = 'date';
            $reasonDesc = "Fecha explícita proporcionada por parámetro: {$explicitDate}";
        } elseif ($targetMode === 'next-business-day' || ($targetMode === 'auto' && $now->isSaturday())) {
            $tomorrow = $now->copy()->addDay();
            $targetDate = $this->holidayService->getNextBusinessDay($now);
            $effectiveMode = 'next-business-day';
            $holidayNote = '';
            $nextMonday = $now->copy()->next(Carbon::MONDAY);
            if ($this->holidayService->isHoliday($nextMonday)) {
                $hName = $this->holidayService->getHolidayName($nextMonday);
                $holidayNote = " (El lunes {$nextMonday->toDateString()} es festivo: '{$hName}')";
            }
            if ($tomorrow->lt($targetDate)) {
                $rangeStartDateStr = $tomorrow->toDateString();
                $reasonDesc = "Citas desde {$rangeStartDateStr} (domingo/festivos) hasta {$targetDate->toDateString()} (siguiente día hábil){$holidayNote}";
            } else {
                $reasonDesc = "Siguiente día hábil tras fin de semana{$holidayNote}";
            }
        } else {
            // tomorrow / next-day / auto (Lunes a Viernes)
            $targetDate = Carbon::tomorrow($tz);
            $effectiveMode = 'tomorrow';
            $reasonDesc = "Día siguiente inmediato (mañana)";
        }

        $targetDateStr = $targetDate->toDateString();
        $targetDayName = $targetDate->locale('es')->isoFormat('dddd D [de] MMMM [de] YYYY');
        $force = (bool) $this->option('force');

        $canPersistRuns = Schema::hasTable('reminder_job_runs');
        $canPersistLogs = $canPersistRuns && Schema::hasTable('reminder_job_run_logs');
        $jobRun = null;

        if ($canPersistRuns) {
            $jobRun = ReminderJobRun::create([
                'trigger_source' => $triggerSource,
                'target_mode' => $effectiveMode,
                'target_date' => $targetDateStr,
                'criterion' => mb_substr($reasonDesc, 0, 250),
                'forced' => $force,
                'status' => 'running',
                'total_found' => 0,
                'sent_count' => 0,
                'failed_count' => 0,
                'skipped_count' => 0,
                'triggered_by_user_id' => $triggeredByUserId,
                'started_at' => $now,
            ]);
        }

        $this->info("=== Enrutador de Recordatorios de Citas CitaClave ===");
        $this->info("Fecha de ejecución: {$now->toDateTimeString()} ({$now->locale('es')->isoFormat('dddd')})");
        $this->info("Origen: {$triggerSource} | Criterio: {$reasonDesc}");
        if ($rangeStartDateStr) {
            $this->info("Buscando citas elegibles desde {$rangeStartDateStr} hasta {$targetDateStr} ({$targetDayName})...");
        } else {
            $this->info("Buscando citas elegibles para: {$targetDateStr} ({$targetDayName})...");
        }

        try {
            $query = Appointment::withoutGlobalScopes()
                ->with(['tenant', 'service', 'customer'])
                ->whereIn('status', self::ELIGIBLE_STATUSES)
                ->where(function ($q) {
                    $q->where(function ($sub) {
                        $sub->whereNotNull('client_email')->where('client_email', '!=', '');
                    })->orWhere(function ($sub) {
                        $sub->whereNotNull('client_phone')->where('client_phone', '!=', '');
                    });
                });

            if ($rangeStartDateStr) {
                $query->whereDate('appointment_date', '>=', $rangeStartDateStr)
                    ->whereDate('appointment_date', '<=', $targetDateStr)
                    ->orderBy('appointment_date')
                    ->orderBy('start_time');
            } else {
                $query->whereDate('appointment_date', $targetDateStr)
                    ->orderBy('start_time');
            }

            if (!$force) {
                $query->whereNull('reminder_24h_sent_at');
            }

            $appointments = $query->get();

            if ($appointments->isEmpty()) {
                $emptyMessage = $rangeStartDateStr
                    ? "No se encontraron citas pendientes de recordatorio entre {$rangeStartDateStr} y {$targetDateStr}."
                    : "No se encontraron citas pendientes de recordatorio para {$targetDateStr}.";
                $this->info($emptyMessage);

                if ($jobRun) {
                    $jobRun->update([
                        'status' => 'completed',
                        'total_found' => 0,
                        'sent_count' => 0,
                        'failed_count' => 0,
                        'skipped_count' => 0,
                        'output_summary' => $emptyMessage,
                        'finished_at' => Carbon::now($tz),
                        'duration_ms' => (int) round((microtime(true) - $startedMicrotime) * 1000),
                    ]);
                }

                return self::SUCCESS;
            }

            $this->info("Se encontraron {$appointments->count()} citas para procesar.");

            $sentCount = 0;
            $failedCount = 0;
            $skippedCount = 0;
            $mailEnabled = $this->mailService->isEnabled();

            // Despacho optimizado por lotes con concurrencia controlada (evita ráfagas contra Meta)
            $waBatchResults = $this->whatsAppService->sendReminders24hBatch($appointments, concurrency: 2);
            $hasAptWamidCol = Schema::hasColumn('appointments', 'reminder_whatsapp_message_id');
            $hasLogWamidCol = $canPersistLogs && Schema::hasColumn('reminder_job_run_logs', 'whatsapp_message_id');
            $failedForRetry = [];
            $logsToInsert = [];

            foreach ($appointments as $appointment) {
                $this->line("-> Enviando recordatorio para cita #{$appointment->appointment_number} ({$appointment->client_name} - Tel: {$appointment->client_phone})...");

                $mailSent = false;
                if ($mailEnabled && !empty($appointment->client_email)) {
                    $mailSent = $this->mailService->sendReminder24hEmail($appointment);
                }

                $waResult = $waBatchResults[$appointment->id] ?? [
                    'sent' => false,
                    'status' => empty($appointment->client_phone) ? 'missing_phone' : 'failed',
                    'error' => empty($appointment->client_phone) ? 'Sin teléfono registrado' : 'Sin respuesta del servicio WhatsApp',
                    'message_id' => null,
                ];

                $waSent = (bool) $waResult['sent'];
                $waStatus = (string) $waResult['status'];
                $waError = $waResult['error'] ? mb_substr((string) $waResult['error'], 0, 250) : null;
                $waMessageId = !empty($waResult['message_id']) ? (string) $waResult['message_id'] : null;

                $processedAt = Carbon::now($tz);
                $updatePayload = [
                    'reminder_whatsapp_status' => $waStatus,
                    'reminder_whatsapp_error' => $waError,
                ];
                if ($hasAptWamidCol) {
                    $updatePayload['reminder_whatsapp_message_id'] = $waMessageId;
                    if ($waSent) {
                        $updatePayload['reminder_whatsapp_delivered_at'] = null;
                    }
                }

                if ($mailSent || $waSent) {
                    $sentCount++;
                    $updatePayload['reminder_24h_sent_at'] = $processedAt;
                    $appointment->updateQuietly($updatePayload);
                    $mailStatus = $mailEnabled ? ($mailSent ? 'Sí' : 'No') : 'Desactivado';
                    $this->info("   [OK] Recordatorio despachado (Email: {$mailStatus} | WhatsApp: " . ($waSent ? 'Sí' : 'No') . ($waMessageId ? " | wamid: {$waMessageId}" : '') . ").");
                } else {
                    if ($waStatus === 'missing_phone' && empty($appointment->client_email)) {
                        $skippedCount++;
                    } else {
                        $failedCount++;
                        if ($waStatus === 'failed' && !empty($appointment->client_phone)) {
                            $failedForRetry[] = [
                                'appointment_id' => $appointment->id,
                                'reason' => $waError ?: 'Fallo en envío inicial del cron',
                            ];
                        }
                    }
                    $appointment->updateQuietly($updatePayload);
                    $this->warn("   [ERROR] No se pudo enviar el recordatorio para #{$appointment->appointment_number}.");
                }

                if ($jobRun && $canPersistLogs) {
                    $aptDate = $appointment->appointment_date instanceof Carbon
                        ? $appointment->appointment_date->toDateString()
                        : ($appointment->appointment_date ? (string) $appointment->appointment_date : null);

                    $logRow = [
                        'reminder_job_run_id' => $jobRun->id,
                        'appointment_id' => $appointment->id,
                        'tenant_id' => $appointment->tenant_id,
                        'appointment_number' => (string) $appointment->appointment_number,
                        'client_name' => (string) $appointment->client_name,
                        'client_phone' => $appointment->client_phone ?: null,
                        'client_email' => $appointment->client_email ?: null,
                        'service_name' => $appointment->service?->name,
                        'tenant_name' => $appointment->tenant?->name,
                        'appointment_date' => $aptDate,
                        'start_time' => $appointment->start_time ? mb_substr((string) $appointment->start_time, 0, 16) : null,
                        'whatsapp_status' => $waStatus,
                        'whatsapp_error' => $waError,
                        'mail_sent' => $mailSent,
                        'notified_at' => $processedAt,
                        'created_at' => $processedAt,
                        'updated_at' => $processedAt,
                    ];

                    if ($hasLogWamidCol) {
                        $logRow['whatsapp_message_id'] = $waMessageId;
                        $logRow['whatsapp_delivered_at'] = null;
                    }

                    $logsToInsert[] = $logRow;
                }
            }

            if (!empty($logsToInsert)) {
                foreach (array_chunk($logsToInsert, 200) as $logChunk) {
                    ReminderJobRunLog::insert($logChunk);
                }
            }

            // Encolar reintentos automáticos en segundo plano para cualquier envío fallido
            foreach ($failedForRetry as $idx => $retryItem) {
                \App\Jobs\RetryAppointmentReminderJob::dispatch(
                    appointmentId: $retryItem['appointment_id'],
                    reminderLogId: null,
                    triggerReason: $retryItem['reason']
                )->delay(now()->addSeconds(120 + ($idx * 15)));
            }

            $summary = "Proceso completado. Recordatorios enviados: {$sentCount}/{$appointments->count()}" . ($failedCount > 0 ? " (Fallidos: {$failedCount})" : '') . '.';
            $this->info($summary);

            if ($jobRun) {
                $jobRun->update([
                    'status' => 'completed',
                    'total_found' => $appointments->count(),
                    'sent_count' => $sentCount,
                    'failed_count' => $failedCount,
                    'skipped_count' => $skippedCount,
                    'output_summary' => $summary,
                    'finished_at' => Carbon::now($tz),
                    'duration_ms' => (int) round((microtime(true) - $startedMicrotime) * 1000),
                ]);
            }

            return self::SUCCESS;
        } catch (\Throwable $e) {
            if ($jobRun) {
                $jobRun->update([
                    'status' => 'failed',
                    'error_message' => mb_substr($e->getMessage(), 0, 1000),
                    'finished_at' => Carbon::now($tz),
                    'duration_ms' => (int) round((microtime(true) - $startedMicrotime) * 1000),
                ]);
            }

            $this->error('Error crítico al ejecutar recordatorios: ' . $e->getMessage());
            return self::FAILURE;
        }
    }
}
