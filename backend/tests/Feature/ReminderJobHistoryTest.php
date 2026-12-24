<?php

namespace Tests\Feature;

use App\Enums\AppointmentStatus;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\ReminderJobRun;
use App\Models\ReminderJobRunLog;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReminderJobHistoryTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected Service $service;
    protected User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\SuperAdminSeeder::class);
        $this->seed(\Database\Seeders\DemoDataSeeder::class);

        $this->tenant = Tenant::first();
        $this->service = Service::first();
        $this->superAdmin = User::where('role', UserRole::SUPER_ADMIN)->firstOrFail();

        config([
            'app.timezone' => 'America/Bogota',
            'mail.notifications_enabled' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function createConfirmedAppointment(string $date, int $index): Appointment
    {
        return Appointment::create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => "Clienta Prueba {$index}",
            'client_phone' => '31200011' . str_pad((string) $index, 2, '0', STR_PAD_LEFT),
            'client_email' => "clienta{$index}@example.com",
            'appointment_date' => $date,
            'start_time' => sprintf('%02d:00:00', 8 + $index),
            'end_time' => sprintf('%02d:00:00', 9 + $index),
            'total_amount' => 70000,
            'deposit_amount' => 20000,
            'deposit_paid' => 20000,
            'balance_due' => 50000,
            'status' => AppointmentStatus::CONFIRMED,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
            'reminder_24h_sent_at' => null,
        ]);
    }

    public function test_command_records_job_run_and_notification_logs_even_when_empty(): void
    {
        Mail::fake();
        Carbon::setTestNow('2026-10-21 10:00:00');

        // 1. Ejecución sin citas pendientes
        $this->artisan('appointments:send-reminders --target=tomorrow')
            ->assertExitCode(0);

        $emptyRun = ReminderJobRun::latest('id')->first();
        $this->assertNotNull($emptyRun);
        $this->assertEquals('cron', $emptyRun->trigger_source);
        $this->assertEquals('completed', $emptyRun->status);
        $this->assertEquals(0, $emptyRun->total_found);
        $this->assertEquals(0, $emptyRun->sent_count);
        $this->assertEquals(0, ReminderJobRunLog::where('reminder_job_run_id', $emptyRun->id)->count());

        // 2. Ejecución con 3 citas pendientes
        $tomorrow = '2026-10-22';
        $this->createConfirmedAppointment($tomorrow, 1);
        $this->createConfirmedAppointment($tomorrow, 2);
        $this->createConfirmedAppointment($tomorrow, 3);

        Carbon::setTestNow('2026-10-21 10:05:00');
        $this->artisan('appointments:send-reminders --target=tomorrow')
            ->assertExitCode(0);

        $populatedRun = ReminderJobRun::latest('id')->first();
        $this->assertNotNull($populatedRun);
        $this->assertNotEquals($emptyRun->id, $populatedRun->id);
        $this->assertEquals('completed', $populatedRun->status);
        $this->assertEquals(3, $populatedRun->total_found);
        $this->assertEquals(3, $populatedRun->sent_count);
        $this->assertEquals(3, ReminderJobRunLog::where('reminder_job_run_id', $populatedRun->id)->count());
    }

    public function test_manual_trigger_and_paginated_runs_and_notifications_endpoints(): void
    {
        Mail::fake();
        Sanctum::actingAs($this->superAdmin);

        // Creamos 3 corridas cron previas
        Carbon::setTestNow('2026-10-20 10:00:00');
        $this->artisan('appointments:send-reminders --target=tomorrow')->assertExitCode(0);

        Carbon::setTestNow('2026-10-21 10:00:00');
        $this->artisan('appointments:send-reminders --target=tomorrow')->assertExitCode(0);

        // Disparo manual con 3 citas para probar paginación de notificaciones
        $targetDate = '2026-10-25';
        $apt1 = $this->createConfirmedAppointment($targetDate, 1);
        $this->createConfirmedAppointment($targetDate, 2);
        $this->createConfirmedAppointment($targetDate, 3);

        Carbon::setTestNow('2026-10-22 11:30:00');
        $triggerResponse = $this->postJson('/api/v1/super-admin/reminder-settings/trigger-manual', [
            'date' => $targetDate,
            'force' => false,
        ]);

        $triggerResponse->assertOk()->assertJsonPath('success', true);

        // Simulamos confirmación posterior de la clienta en la cita #1
        $apt1->update(['attendance_confirmed_at' => Carbon::now('America/Bogota')]);

        // 1. Verificar paginación de historial de ejecuciones (page=1, per_page=2)
        $runsPage1 = $this->getJson('/api/v1/super-admin/reminder-runs?page=1&per_page=2');
        $runsPage1->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonCount(2, 'data');

        // La más reciente debe ser la manual
        $latestRunId = $runsPage1->json('data.0.id');
        $this->assertEquals('manual', $runsPage1->json('data.0.trigger_source'));
        $this->assertEquals($this->superAdmin->id, $runsPage1->json('data.0.triggered_by.id'));
        $this->assertEquals(3, $runsPage1->json('data.0.notifications_count'));

        // Filtro por origen manual
        $manualOnly = $this->getJson('/api/v1/super-admin/reminder-runs?source=manual');
        $manualOnly->assertOk()->assertJsonPath('meta.total', 1);

        // 2. Verificar paginación de notificaciones dentro de la ejecución manual (page=1 & page=2 con per_page=2)
        $notifPage1 = $this->getJson("/api/v1/super-admin/reminder-runs/{$latestRunId}/notifications?page=1&per_page=2");
        $notifPage1->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('run.id', $latestRunId)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonCount(2, 'data');

        $notifPage2 = $this->getJson("/api/v1/super-admin/reminder-runs/{$latestRunId}/notifications?page=2&per_page=2");
        $notifPage2->assertOk()
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonCount(1, 'data');

        // La cita #1 fue la primera insertada, así que en orden descendente aparece en la página 2 y debe reflejar confirmación en vivo
        $this->assertEquals($apt1->appointment_number, $notifPage2->json('data.0.appointment_number'));
        $this->assertEquals('confirmed', $notifPage2->json('data.0.whatsapp_status'));
        $this->assertNotNull($notifPage2->json('data.0.attendance_confirmed_at'));
    }

    public function test_non_superadmin_cannot_access_reminder_runs_endpoints(): void
    {
        $regularAdmin = User::where('role', '!=', UserRole::SUPER_ADMIN)->firstOrFail();
        Sanctum::actingAs($regularAdmin);

        $this->getJson('/api/v1/super-admin/reminder-runs')->assertStatus(403);
        $this->getJson('/api/v1/super-admin/reminder-runs/1/notifications')->assertStatus(403);
    }
}
