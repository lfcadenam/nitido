<?php

namespace Tests\Feature;

use App\Enums\AppointmentStatus;
use App\Jobs\RetryAppointmentReminderJob;
use App\Models\Appointment;
use App\Models\ReminderJobRun;
use App\Models\ReminderJobRunLog;
use App\Models\Service;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MetaWhatsAppWebhookDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private function createAppointmentWithReminderLog(string $wamid): array
    {
        Http::fake();
        config(['whatsapp.enabled' => false, 'whatsapp.driver' => 'log']);

        $tenant = Tenant::create([
            'name' => 'Salon Test',
            'slug' => 'salon-test-' . uniqid(),
            'is_active' => true,
            'whatsapp_driver' => 'log',
        ]);

        $service = Service::create([
            'tenant_id' => $tenant->id,
            'name' => 'Manicura Rusa',
            'slug' => 'manicura-rusa-' . uniqid(),
            'category' => 'MANICURA',
            'base_price' => 80000,
            'deposit_amount' => 30000,
            'duration_minutes' => 90,
            'is_active' => true,
        ]);

        $appointment = Appointment::withoutEvents(function () use ($tenant, $service, $wamid) {
            return Appointment::create([
                'tenant_id' => $tenant->id,
                'service_id' => $service->id,
                'appointment_number' => 'PA-TEST-' . rand(1000, 9999),
                'client_name' => 'Clienta Prueba',
                'client_phone' => '573000000000',
                'appointment_date' => now()->addDay()->toDateString(),
                'start_time' => '09:00',
                'end_time' => '10:30',
                'status' => AppointmentStatus::CONFIRMED,
                'total_amount' => 80000,
                'deposit_amount' => 30000,
                'deposit_paid' => 30000,
                'balance_due' => 50000,
                'reminder_24h_sent_at' => now(),
                'reminder_whatsapp_status' => 'sent',
                'reminder_whatsapp_message_id' => $wamid,
            ]);
        });

        $run = ReminderJobRun::create([
            'trigger_source' => 'cron',
            'target_mode' => 'tomorrow',
            'target_date' => now()->addDay()->toDateString(),
            'status' => 'completed',
            'total_found' => 1,
            'sent_count' => 1,
            'failed_count' => 0,
            'skipped_count' => 0,
            'started_at' => now(),
            'finished_at' => now(),
        ]);

        $log = ReminderJobRunLog::create([
            'reminder_job_run_id' => $run->id,
            'appointment_id' => $appointment->id,
            'tenant_id' => $tenant->id,
            'appointment_number' => $appointment->appointment_number,
            'client_name' => $appointment->client_name,
            'client_phone' => $appointment->client_phone,
            'service_name' => $service->name,
            'tenant_name' => $tenant->name,
            'appointment_date' => $appointment->appointment_date->toDateString(),
            'start_time' => '09:00',
            'whatsapp_status' => 'sent',
            'whatsapp_message_id' => $wamid,
            'notified_at' => now(),
        ]);

        return [$appointment, $run, $log];
    }

    public function test_webhook_updates_status_to_delivered_and_read_without_downgrading(): void
    {
        config(['whatsapp.meta.app_secret' => '']);
        $wamid = 'wamid.TEST_DELIVERED_0000000000001';
        [$appointment, , $log] = $this->createAppointmentWithReminderLog($wamid);

        $this->postJson('/api/v1/webhooks/whatsapp', [
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'statuses' => [[
                            'id' => $wamid,
                            'status' => 'delivered',
                            'recipient_id' => '573000000000',
                            'timestamp' => (string) time(),
                        ]],
                    ],
                ]],
            ]],
        ])->assertOk();

        $appointment->refresh();
        $log->refresh();

        $this->assertSame('delivered', $appointment->reminder_whatsapp_status);
        $this->assertNotNull($appointment->reminder_whatsapp_delivered_at);
        $this->assertSame('delivered', $log->whatsapp_status);
        $this->assertNotNull($log->whatsapp_delivered_at);

        // Un evento tardío 'sent' no debe degradar 'delivered'
        $this->postJson('/api/v1/webhooks/whatsapp', [
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'statuses' => [[
                            'id' => $wamid,
                            'status' => 'sent',
                            'recipient_id' => '573000000000',
                            'timestamp' => (string) time(),
                        ]],
                    ],
                ]],
            ]],
        ])->assertOk();

        $this->assertSame('delivered', $appointment->fresh()->reminder_whatsapp_status);
    }

    public function test_webhook_marks_failed_and_queues_retry_on_transient_meta_error(): void
    {
        config(['whatsapp.meta.app_secret' => '']);
        Queue::fake();

        $wamid = 'wamid.TEST_FAILED_0000000000002';
        [$appointment, $run, $log] = $this->createAppointmentWithReminderLog($wamid);

        $this->postJson('/api/v1/webhooks/whatsapp', [
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'statuses' => [[
                            'id' => $wamid,
                            'status' => 'failed',
                            'recipient_id' => '573000000000',
                            'timestamp' => (string) time(),
                            'errors' => [[
                                'code' => 130429,
                                'title' => 'Rate limit hit',
                                'message' => 'Too many requests',
                            ]],
                        ]],
                    ],
                ]],
            ]],
        ])->assertOk();

        $appointment->refresh();
        $log->refresh();
        $run->refresh();

        $this->assertSame('failed', $appointment->reminder_whatsapp_status);
        $this->assertStringContainsString('#130429', (string) $appointment->reminder_whatsapp_error);
        $this->assertSame('failed', $log->whatsapp_status);
        $this->assertSame(0, $run->sent_count);
        $this->assertSame(1, $run->failed_count);

        Queue::assertPushed(RetryAppointmentReminderJob::class, function (RetryAppointmentReminderJob $job) use ($appointment) {
            return $job->appointmentId === $appointment->id;
        });
    }
}
