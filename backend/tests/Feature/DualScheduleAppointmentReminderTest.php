<?php

namespace Tests\Feature;

use App\Enums\AppointmentStatus;
use App\Enums\PaymentMethod;
use App\Models\Appointment;
use App\Models\Category;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class DualScheduleAppointmentReminderTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected Service $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\SuperAdminSeeder::class);
        $this->seed(\Database\Seeders\DemoDataSeeder::class);

        $this->tenant = Tenant::first();
        $this->service = Service::first();

        config([
            'app.timezone' => 'America/Bogota',
            'mail.notifications_enabled' => true,
        ]);
    }

    public function test_weekday_schedule_processes_tomorrow_appointments(): void
    {
        Mail::fake();

        // Simulamos un miércoles (ej. 2026-10-21)
        Carbon::setTestNow('2026-10-21 10:00:00');

        $tomorrow = '2026-10-22'; // Jueves

        $appointment = Appointment::create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Valentina Gomez',
            'client_phone' => '3120001122',
            'client_email' => 'valentina@example.com',
            'appointment_date' => $tomorrow,
            'start_time' => '10:00:00',
            'end_time' => '11:00:00',
            'total_amount' => 70000,
            'deposit_amount' => 20000,
            'deposit_paid' => 20000,
            'balance_due' => 50000,
            'status' => AppointmentStatus::CONFIRMED,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
            'reminder_24h_sent_at' => null,
        ]);

        // Ejecutar comando con target=tomorrow (o auto en miércoles)
        $this->artisan('appointments:send-reminders --target=tomorrow')
            ->expectsOutputToContain('Día siguiente inmediato (mañana)')
            ->expectsOutputToContain("Buscando citas confirmadas para: {$tomorrow}")
            ->expectsOutputToContain('Recordatorios enviados: 1/1')
            ->assertExitCode(0);

        $this->assertNotNull($appointment->fresh()->reminder_24h_sent_at);
    }

    public function test_saturday_schedule_processes_monday_when_monday_is_not_holiday(): void
    {
        Mail::fake();

        // Simulamos el Sábado 24 de Octubre de 2026 (El lunes 26 de Octubre NO es festivo)
        Carbon::setTestNow('2026-10-24 10:00:00');

        $monday = '2026-10-26';

        $appointment = Appointment::create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Catalina Restrepo',
            'client_phone' => '3157778899',
            'client_email' => 'catalina@example.com',
            'appointment_date' => $monday,
            'start_time' => '14:00:00',
            'end_time' => '15:00:00',
            'total_amount' => 70000,
            'deposit_amount' => 20000,
            'deposit_paid' => 20000,
            'balance_due' => 50000,
            'status' => AppointmentStatus::CONFIRMED,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
            'reminder_24h_sent_at' => null,
        ]);

        // Ejecutar comando con target=next-business-day (o auto en sábado)
        $this->artisan('appointments:send-reminders --target=next-business-day')
            ->expectsOutputToContain('Siguiente día hábil tras fin de semana')
            ->expectsOutputToContain("Buscando citas confirmadas para: {$monday}")
            ->expectsOutputToContain('Recordatorios enviados: 1/1')
            ->assertExitCode(0);

        $this->assertNotNull($appointment->fresh()->reminder_24h_sent_at);
    }

    public function test_saturday_schedule_processes_tuesday_when_monday_is_holiday(): void
    {
        Mail::fake();

        // Simulamos el Sábado 31 de Octubre de 2026:
        // Domingo 1 de Nov: Fin de semana
        // Lunes 2 de Nov: Festivo oficial en Colombia (Todos los Santos)
        // -> Siguiente día hábil: Martes 3 de Noviembre de 2026
        Carbon::setTestNow('2026-10-31 10:00:00');

        $tuesday = '2026-11-03';

        // Cita para el Martes 3 de Noviembre
        $appointment = Appointment::create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Daniela Morales',
            'client_phone' => '3189991122',
            'client_email' => 'daniela@example.com',
            'appointment_date' => $tuesday,
            'start_time' => '11:00:00',
            'end_time' => '12:00:00',
            'total_amount' => 70000,
            'deposit_amount' => 20000,
            'deposit_paid' => 20000,
            'balance_due' => 50000,
            'status' => AppointmentStatus::CONFIRMED,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
            'reminder_24h_sent_at' => null,
        ]);

        // Ejecutar comando en auto (al ser sábado, salta al martes por el puente festivo)
        $this->artisan('appointments:send-reminders')
            ->expectsOutputToContain('Todos los Santos')
            ->expectsOutputToContain("Buscando citas confirmadas para: {$tuesday}")
            ->expectsOutputToContain('Recordatorios enviados: 1/1')
            ->assertExitCode(0);

        $this->assertNotNull($appointment->fresh()->reminder_24h_sent_at);
    }

    public function test_command_includes_pending_confirmation_and_excludes_ineligible_statuses(): void
    {
        Mail::fake();
        Carbon::setTestNow('2026-10-21 10:00:00');
        $tomorrow = '2026-10-22';

        $confirmed = Appointment::create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Laura Confirmada',
            'client_phone' => '3120001101',
            'client_email' => 'confirmada@example.com',
            'appointment_date' => $tomorrow,
            'start_time' => '09:00:00',
            'end_time' => '10:00:00',
            'total_amount' => 70000,
            'deposit_amount' => 20000,
            'deposit_paid' => 20000,
            'balance_due' => 50000,
            'status' => AppointmentStatus::CONFIRMED,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
            'reminder_24h_sent_at' => null,
        ]);

        $pendingConfirmation = Appointment::create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Sofia Pendiente',
            'client_phone' => '3120001102',
            'client_email' => 'pendiente@example.com',
            'appointment_date' => $tomorrow,
            'start_time' => '10:30:00',
            'end_time' => '11:30:00',
            'total_amount' => 70000,
            'deposit_amount' => 20000,
            'deposit_paid' => 0,
            'balance_due' => 70000,
            'status' => AppointmentStatus::PENDING_CONFIRMATION,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
            'reminder_24h_sent_at' => null,
        ]);

        $cancelled = Appointment::create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Camila Cancelada',
            'client_phone' => '3120001103',
            'client_email' => 'cancelada@example.com',
            'appointment_date' => $tomorrow,
            'start_time' => '12:00:00',
            'end_time' => '13:00:00',
            'total_amount' => 70000,
            'deposit_amount' => 20000,
            'deposit_paid' => 0,
            'balance_due' => 70000,
            'status' => AppointmentStatus::CANCELLED,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
            'reminder_24h_sent_at' => null,
        ]);

        $pendingVerification = Appointment::create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Paula Verificacion',
            'client_phone' => '3120001104',
            'client_email' => 'verificacion@example.com',
            'appointment_date' => $tomorrow,
            'start_time' => '14:00:00',
            'end_time' => '15:00:00',
            'total_amount' => 70000,
            'deposit_amount' => 20000,
            'deposit_paid' => 0,
            'balance_due' => 70000,
            'status' => AppointmentStatus::PENDING_VERIFICATION,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
            'reminder_24h_sent_at' => null,
        ]);

        $this->artisan('appointments:send-reminders --target=tomorrow')
            ->expectsOutputToContain('Recordatorios enviados: 2/2')
            ->assertExitCode(0);

        $this->assertNotNull($confirmed->fresh()->reminder_24h_sent_at);
        $this->assertNotNull($pendingConfirmation->fresh()->reminder_24h_sent_at);
        $this->assertNull($cancelled->fresh()->reminder_24h_sent_at);
        $this->assertNull($pendingVerification->fresh()->reminder_24h_sent_at);
    }

    public function test_meta_batch_caches_winning_language_and_short_circuits_non_language_errors(): void
    {
        Mail::fake();
        Carbon::setTestNow('2026-10-21 10:00:00');
        $tomorrow = '2026-10-22';

        $this->tenant->update([
            'whatsapp_driver' => 'meta',
            'meta_phone_number_id' => '999888777',
            'meta_access_token' => 'test_token_123',
        ]);

        config([
            'whatsapp.driver' => 'meta',
            'whatsapp.meta.language' => 'es',
            'whatsapp.meta.use_templates' => true,
            'mail.notifications_enabled' => false,
        ]);

        app()->forgetInstance(\App\Services\WhatsAppNotificationService::class);

        $sentRequests = [];
        \Illuminate\Support\Facades\Http::fake(function (\Illuminate\Http\Client\Request $request) use (&$sentRequests) {
            $body = $request->data();
            $lang = $body['template']['language']['code'] ?? null;
            $to = $body['to'] ?? '';
            $sentRequests[] = ['to' => $to, 'lang' => $lang, 'type' => $body['type'] ?? null];

            // Simular error de sandbox #131030 para la clienta 3 (no debe reintentar otros idiomas ni texto)
            if (str_ends_with($to, '3120002203')) {
                return \Illuminate\Support\Facades\Http::response([
                    'error' => [
                        'code' => 131030,
                        'message' => 'Recipient phone number not in allowed list',
                    ],
                ], 400);
            }

            // Solo es_ES está aprobado; los idiomas previos ('es_CO' / 'es') devuelven #132001
            if ($lang === 'es_ES') {
                return \Illuminate\Support\Facades\Http::response([
                    'messages' => [['id' => 'wamid.test_' . $to]],
                ], 200);
            }

            return \Illuminate\Support\Facades\Http::response([
                'error' => [
                    'code' => 132001,
                    'message' => 'Template name does not exist in the translation',
                ],
            ], 404);
        });

        foreach ([1, 2, 3, 4] as $i) {
            Appointment::create([
                'tenant_id' => $this->tenant->id,
                'service_id' => $this->service->id,
                'client_name' => "Clienta Batch {$i}",
                'client_phone' => "312000220{$i}",
                'client_email' => null,
                'appointment_date' => $tomorrow,
                'start_time' => sprintf('%02d:00:00', 8 + $i),
                'end_time' => sprintf('%02d:00:00', 9 + $i),
                'total_amount' => 70000,
                'deposit_amount' => 20000,
                'deposit_paid' => 20000,
                'balance_due' => 50000,
                'status' => $i === 2 ? AppointmentStatus::PENDING_CONFIRMATION : AppointmentStatus::CONFIRMED,
                'payment_method' => PaymentMethod::NEQUI_TRANSFER,
                'reminder_24h_sent_at' => null,
            ]);
        }

        // Limpiar requests disparados por AppointmentObserver::created al crear las citas de prueba
        $sentRequests = [];

        $this->artisan('appointments:send-reminders --target=tomorrow')
            ->expectsOutputToContain('Recordatorios enviados: 3/4 (Fallidos: 1)')
            ->assertExitCode(0);

        // Citas 2, 3 y 4 (pool concurrente con 'es_ES' cacheado tras warm-up de Cita 1):
        // cada una debe hacer exactamente 1 request directo en 'es_ES' (incluyendo Cita 3 con error #131030)
        foreach (['3120002202', '3120002203', '3120002204'] as $suffix) {
            $perClient = array_values(array_filter($sentRequests, fn ($r) => str_ends_with($r['to'], $suffix)));
            $this->assertCount(1, $perClient);
            $this->assertSame('es_ES', $perClient[0]['lang']);
        }
    }
}
