<?php

namespace App\Jobs;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\ReminderJobRun;
use App\Models\ReminderJobRunLog;
use App\Services\WhatsAppNotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class RetryAppointmentReminderJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [120, 300, 900];

    public function __construct(
        public int $appointmentId,
        public ?int $reminderLogId = null,
        public string $triggerReason = 'Reintento automático tras fallo temporal'
    ) {}

    public function handle(WhatsAppNotificationService $whatsAppService): void
    {
        $appointment = Appointment::withoutGlobalScopes()
            ->with(['tenant', 'service', 'customer'])
            ->find($this->appointmentId);

        if (!$appointment) {
            return;
        }

        // No reenviar si la cita ya fue cancelada, completada o confirmada/entregada
        if (!in_array($appointment->status, [AppointmentStatus::CONFIRMED, AppointmentStatus::PENDING_CONFIRMATION], true)) {
            return;
        }

        if ($appointment->attendance_confirmed_at !== null) {
            return;
        }

        if (in_array($appointment->reminder_whatsapp_status, ['delivered', 'read', 'confirmed'], true)) {
            return;
        }

        Log::info("[WhatsApp RetryJob] Reintentando recordatorio 24h para cita #{$appointment->appointment_number} (Intento {$this->attempts()}/{$this->tries}). Motivo: {$this->triggerReason}");

        $sent = $whatsAppService->sendReminder24h($appointment, persistTracking: true);
        $wamid = $whatsAppService->getLastDispatchMessageId();
        $error = $whatsAppService->getLastDispatchError();

        $this->syncLogRecord($sent, $wamid, $error);

        if ($sent) {
            Log::info("[WhatsApp RetryJob] Reintento exitoso para cita #{$appointment->appointment_number} (wamid: " . ($wamid ?: 'OK') . ").");
            return;
        }

        $finalError = $error ?: 'Fallo al reintentar envío de recordatorio por WhatsApp';
        Log::warning("[WhatsApp RetryJob] Intento {$this->attempts()}/{$this->tries} falló para cita #{$appointment->appointment_number}: {$finalError}");

        if ($this->attempts() < $this->tries) {
            $delay = $this->backoff[$this->attempts() - 1] ?? 300;
            $this->release($delay);
            return;
        }

        // Último intento agotado: alertar a la administradora del salón con enlace directo wa.me
        $whatsAppService->sendAdminReminderFailureAlert($appointment, $finalError);
    }

    protected function syncLogRecord(bool $sent, ?string $wamid, ?string $error): void
    {
        if (!Schema::hasTable('reminder_job_run_logs')) {
            return;
        }

        $log = $this->reminderLogId
            ? ReminderJobRunLog::find($this->reminderLogId)
            : ReminderJobRunLog::where('appointment_id', $this->appointmentId)->latest('id')->first();

        if (!$log) {
            return;
        }

        $payload = [
            'whatsapp_status' => $sent ? 'sent' : 'failed',
            'whatsapp_error' => $sent ? null : mb_substr($error ?: 'Fallo al reintentar WhatsApp', 0, 250),
            'notified_at' => $sent ? now() : $log->notified_at,
        ];

        if (Schema::hasColumn('reminder_job_run_logs', 'whatsapp_message_id') && $sent) {
            $payload['whatsapp_message_id'] = $wamid;
            $payload['whatsapp_delivered_at'] = null;
        }

        $log->update($payload);

        // Recalcular contadores del run asociado
        if ($log->reminder_job_run_id && Schema::hasTable('reminder_job_runs')) {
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
}
