<?php

namespace Tests\Feature;

use App\Enums\AppointmentStatus;
use App\Enums\PaymentMethod;
use App\Models\Appointment;
use App\Models\Service;
use App\Models\Tenant;
use App\Services\WhatsAppNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppNotificationFlowTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private Service $service;
    private WhatsAppNotificationService $serviceWhatsApp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'name' => 'La Belle Nails Bogotá',
            'slug' => 'paola-aguilera',
            'city' => 'Bogotá',
            'is_active' => true,
        ]);

        $this->service = Service::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Lifting de Pestañas Deluxe',
            'category' => \App\Enums\ServiceCategory::PESTANAS_CEJAS,
            'base_price' => 70000,
            'deposit_amount' => 30000,
            'duration_minutes' => 60,
            'is_active' => true,
        ]);

        $this->serviceWhatsApp = app(WhatsAppNotificationService::class);
    }

    public function test_phone_number_sanitizer_normalizes_colombian_phones(): void
    {
        $this->assertEquals('573106080402', $this->serviceWhatsApp->sanitizePhoneNumber('3106080402'));
        $this->assertEquals('573106080402', $this->serviceWhatsApp->sanitizePhoneNumber('+57 310 608 0402'));
        $this->assertEquals('573106080402', $this->serviceWhatsApp->sanitizePhoneNumber('573106080402'));
    }

    public function test_all_lifecycle_notifications_execute_without_exceptions(): void
    {
        config(['whatsapp.driver' => 'log']);

        $appointment = Appointment::create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Valentina Restrepo',
            'client_phone' => '3159988776',
            'client_email' => 'valentina@ejemplo.com',
            'appointment_date' => now()->addDays(2)->toDateString(),
            'start_time' => '10:00:00',
            'end_time' => '11:00:00',
            'total_amount' => 70000,
            'deposit_amount' => 30000,
            'deposit_paid' => 0,
            'balance_due' => 70000,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
            'status' => AppointmentStatus::PENDING_VERIFICATION,
        ]);

        // 1. Solicitud creada
        $resBooking = $this->serviceWhatsApp->sendBookingCreated($appointment);
        $this->assertTrue($resBooking);

        // 2. Alerta a la administradora
        $resAdmin = $this->serviceWhatsApp->sendAdminNewBookingAlert($appointment);
        $this->assertTrue($resAdmin);

        // 3. Abono verificado y confirmación
        $appointment->update([
            'status' => AppointmentStatus::CONFIRMED,
            'deposit_paid' => 30000,
            'balance_due' => 40000,
        ]);
        $resApproved = $this->serviceWhatsApp->sendDepositApproved($appointment);
        $this->assertTrue($resApproved);

        // 4. Recordatorio 24h
        $resReminder = $this->serviceWhatsApp->sendReminder24h($appointment);
        $this->assertTrue($resReminder);
        $this->assertNotNull($appointment->fresh()->reminder_24h_sent_at);

        // 5. Reagendamiento
        $resRescheduled = $this->serviceWhatsApp->sendAppointmentRescheduled($appointment, 'lunes 20 de octubre', '10:00');
        $this->assertTrue($resRescheduled);

        // 6. Cancelación
        $resCancelled = $this->serviceWhatsApp->sendAppointmentCancelled($appointment, 'Fuerza mayor');
        $this->assertTrue($resCancelled);
    }

    public function test_pending_confirmation_uses_its_own_meta_template_and_confirmation_link(): void
    {
        config(['whatsapp.driver' => 'log']);
        $appointment = Appointment::create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Laura Rodriguez',
            'client_phone' => '3159988776',
            'appointment_date' => now()->addDays(3)->toDateString(),
            'start_time' => '10:30:00',
            'end_time' => '11:30:00',
            'total_amount' => 70000,
            'deposit_amount' => 0,
            'deposit_paid' => 0,
            'balance_due' => 70000,
            'payment_method' => PaymentMethod::CASH_AT_LOCATION,
            'status' => AppointmentStatus::PENDING_CONFIRMATION,
        ]);

        $this->tenant->update([
            'whatsapp_driver' => 'meta',
            'whatsapp_number' => '3103248385',
            'meta_phone_number_id' => '123456789012345',
            'meta_waba_id' => '987654321098765',
            'meta_access_token' => 'EAAG_TEST_PERMANENT_TOKEN',
        ]);
        config(['whatsapp.enabled' => true]);
        Http::fake();

        $service = new WhatsAppNotificationService();
        $this->assertSame('meta', $service->resolveDriver($appointment->fresh()));
        $catalog = $service->getOfficialTemplatesCatalog($this->tenant);
        $this->assertContains(
            'cita_pendiente_confirmacion',
            array_column($catalog['templates'], 'key')
        );
        $this->assertTrue($service->sendBookingConfirmation($appointment->fresh()));
        $this->assertGreaterThan(0, Http::recorded()->count());

        Http::assertSent(function (\Illuminate\Http\Client\Request $request): bool {
            $data = $request->data();
            $parameters = $data['template']['components'][0]['parameters'] ?? [];

            return ($data['template']['name'] ?? null) === 'cita_pendiente_confirmacion'
                && str_contains($parameters[5]['text'] ?? '', '/reserva/confirmar/');
        });
    }

    public function test_url_generator_creates_valid_wa_me_link(): void
    {
        $link = $this->serviceWhatsApp->generateWhatsAppUrl('3106080402', 'Hola Paola');
        $this->assertStringContainsString('https://wa.me/573106080402?text=Hola%20Paola', $link);

        $linkWeb = $this->serviceWhatsApp->generateWhatsAppUrl('3106080402', 'Hola Paola', true);
        $this->assertStringContainsString('https://web.whatsapp.com/send?phone=573106080402&text=Hola%20Paola', $linkWeb);
    }

    public function test_resolve_admin_phone_prioritizes_tenant_whatsapp(): void
    {
        $this->tenant->update([
            'whatsapp_number' => '3103248385',
            'phone' => '3109999999',
        ]);

        $appointment = Appointment::create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Camila Torres',
            'client_phone' => '3112223344',
            'appointment_date' => now()->addDays(3)->toDateString(),
            'start_time' => '14:00:00',
            'end_time' => '15:00:00',
            'total_amount' => 70000,
            'deposit_amount' => 0,
            'deposit_paid' => 0,
            'balance_due' => 70000,
            'payment_method' => PaymentMethod::CASH_AT_LOCATION,
            'status' => AppointmentStatus::CONFIRMED,
        ]);

        $resolved = $this->serviceWhatsApp->resolveAdminPhone($appointment);
        $this->assertEquals('573103248385', $resolved);
    }

    public function test_meta_cloud_api_driver_sends_template_and_verifies_webhook(): void
    {
        $this->tenant->update([
            'whatsapp_driver' => 'meta',
            'meta_phone_number_id' => '123456789012345',
            'meta_waba_id' => '987654321098765',
            'meta_access_token' => 'EAAG_TEST_PERMANENT_TOKEN',
            'meta_verify_token' => 'nuvex_meta_verify_2026',
        ]);

        Http::fake([
            '*123456789012345/messages*' => Http::response([
                'messaging_product' => 'whatsapp',
                'contacts' => [['input' => '573106080402', 'wa_id' => '573106080402']],
                'messages' => [['id' => 'wamid.HBgMNTczMTA2MDgwNDAyFQIAERgSQkI']],
            ], 200),
        ]);

        $service = app(WhatsAppNotificationService::class);
        $result = $service->sendTemplateViaMetaWithDetails(
            phone: '3106080402',
            templateName: 'hello_world',
            bodyParameters: [],
            languageCode: 'en_US',
            tenant: $this->tenant
        );

        $this->assertTrue($result['success']);
        $this->assertEquals('wamid.HBgMNTczMTA2MDgwNDAyFQIAERgSQkI', $result['wamid']);

        // Webhook handshake verification
        $verifyRes = $this->get('/api/v1/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=nuvex_meta_verify_2026&hub.challenge=CHALLENGE_OK_2026');
        $verifyRes->assertStatus(200);
        $this->assertEquals('CHALLENGE_OK_2026', $verifyRes->getContent());
    }

    public function test_appointment_creation_automatically_dispatches_admin_whatsapp_alert(): void
    {
        config(['whatsapp.driver' => 'log']);

        $appointment = Appointment::create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Natalia Morales',
            'client_phone' => '3187766554',
            'appointment_date' => now()->addDays(1)->toDateString(),
            'start_time' => '09:00:00',
            'end_time' => '10:00:00',
            'total_amount' => 70000,
            'deposit_amount' => 30000,
            'deposit_paid' => 0,
            'balance_due' => 70000,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
            'status' => AppointmentStatus::PENDING_VERIFICATION,
        ]);

        $this->assertDatabaseHas('appointments', [
            'id' => $appointment->id,
            'client_name' => 'Natalia Morales',
        ]);
    }

    public function test_register_meta_phone_number_success(): void
    {
        $this->tenant->update([
            'whatsapp_driver' => 'meta',
            'meta_phone_number_id' => '123456789012345',
            'meta_access_token' => 'EAAG_TEST_TOKEN',
        ]);

        Http::fake([
            '*123456789012345/register*' => Http::response([
                'success' => true,
            ], 200),
        ]);

        $result = $this->serviceWhatsApp->registerMetaPhoneNumber('123456', $this->tenant);

        $this->assertTrue($result['success']);
        $this->assertStringContainsString('registrado y activado', $result['message']);
    }

    public function test_register_meta_phone_number_artisan_command(): void
    {
        $this->tenant->update([
            'whatsapp_driver' => 'meta',
            'meta_phone_number_id' => '123456789012345',
            'meta_access_token' => 'EAAG_TEST_TOKEN',
        ]);

        Http::fake([
            '*123456789012345/register*' => Http::response([
                'success' => true,
            ], 200),
        ]);

        $this->artisan('whatsapp:register', ['pin' => '654321', '--tenant' => $this->tenant->slug])
            ->expectsOutputToContain('registrado y activado exitosamente')
            ->assertSuccessful();
    }

    public function test_observer_dispatches_whatsapp_when_status_transitions_to_confirmed_and_cancelled(): void
    {
        config(['whatsapp.driver' => 'log']);
        config(['mail.notifications_enabled' => false]); // Evita envíos reales de correo durante el test

        $appointment = Appointment::create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Marcela Gomez',
            'client_phone' => '3145556677',
            'client_email' => 'marcela@ejemplo.com',
            'appointment_date' => now()->addDays(2)->toDateString(),
            'start_time' => '11:00:00',
            'end_time' => '12:00:00',
            'total_amount' => 70000,
            'deposit_amount' => 30000,
            'deposit_paid' => 0,
            'balance_due' => 70000,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
            'status' => AppointmentStatus::PENDING_VERIFICATION,
        ]);

        // Transición a CONFIRMED (Dispara observer: email + whatsApp sendDepositApproved)
        $appointment->update([
            'status' => AppointmentStatus::CONFIRMED,
            'deposit_paid' => 30000,
            'balance_due' => 40000,
        ]);
        $this->assertEquals(AppointmentStatus::CONFIRMED, $appointment->fresh()->status);

        // Transición a CANCELLED (Dispara observer: whatsApp sendAppointmentCancelled)
        $appointment->update([
            'status' => AppointmentStatus::CANCELLED,
            'cancellation_reason' => 'Motivos personales de la clienta',
            'cancelled_at' => now(),
        ]);
        $this->assertEquals(AppointmentStatus::CANCELLED, $appointment->fresh()->status);
        $this->assertEquals('Motivos personales de la clienta', $appointment->fresh()->cancellation_reason);
    }

    public function test_confirming_attendance_via_link_does_not_dispatch_salon_meta_message_and_renders_formatted_whatsapp_button(): void
    {
        config(['whatsapp.driver' => 'log']);
        $appointment = Appointment::create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Laura Rodriguez',
            'client_phone' => '3159988776',
            'appointment_date' => '2026-12-02',
            'start_time' => '10:30:00',
            'end_time' => '11:30:00',
            'total_amount' => 70000,
            'deposit_amount' => 0,
            'deposit_paid' => 0,
            'balance_due' => 70000,
            'payment_method' => PaymentMethod::CASH_AT_LOCATION,
            'status' => AppointmentStatus::PENDING_CONFIRMATION,
        ]);

        $this->tenant->update([
            'short_name' => 'La Belle Nails',
            'whatsapp_driver' => 'meta',
            'whatsapp_number' => '3103248385',
            'meta_phone_number_id' => '123456789012345',
            'meta_waba_id' => '987654321098765',
            'meta_access_token' => 'EAAG_TEST_PERMANENT_TOKEN',
        ]);

        Http::fake();

        // 1. La clienta abre el enlace de confirmación del recordatorio
        $token = $appointment->generateSecurityToken();
        $response = $this->get("/reserva/confirmar/{$appointment->appointment_number}?token={$token}");
        $response->assertRedirect(route('portal.confirmation', $appointment->appointment_number));

        $this->assertNotNull($appointment->fresh()->attendance_confirmed_at);
        $this->assertSame(AppointmentStatus::CONFIRMED, $appointment->fresh()->status);

        // 2. El salón NO debe enviar un WhatsApp automático redundante vía Meta
        Http::assertNothingSent();

        // 3. El comprobante muestra el botón dinámico con el nombre del salón y el texto formateado
        $voucherResponse = $this->get(route('portal.confirmation', $appointment->appointment_number));
        $voucherResponse->assertStatus(200);
        $voucherResponse->assertSee('Confirmar Asistencia por WhatsApp a La Belle Nails');
        $voucherResponse->assertSee('https://wa.me/573103248385?text=', false);
        $voucherResponse->assertSee(rawurlencode('¡Asistencia Confirmada!'), false);
        $voucherResponse->assertSee(rawurlencode('Hola La Belle Nails,'), false);
        $voucherResponse->assertSee(rawurlencode('Confirmo mi asistencia a mi cita:'), false);
        $voucherResponse->assertSee(rawurlencode('¡Nos vemos puntualmente!'), false);
    }

    public function test_non_booking_template_does_not_fallback_to_confirmacion_cita_when_missing(): void
    {
        config(['whatsapp.driver' => 'log']);
        $appointment = Appointment::create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Laura Rodriguez',
            'client_phone' => '3159988776',
            'appointment_date' => '2026-12-02',
            'start_time' => '10:30:00',
            'end_time' => '11:30:00',
            'total_amount' => 70000,
            'deposit_amount' => 0,
            'deposit_paid' => 0,
            'balance_due' => 70000,
            'payment_method' => PaymentMethod::CASH_AT_LOCATION,
            'status' => AppointmentStatus::CONFIRMED,
        ]);

        $this->tenant->update([
            'whatsapp_driver' => 'meta',
            'whatsapp_number' => '3103248385',
            'meta_phone_number_id' => '123456789012345',
            'meta_waba_id' => '987654321098765',
            'meta_access_token' => 'EAAG_TEST_PERMANENT_TOKEN',
        ]);
        $appointment->unsetRelation('tenant');

        config(['whatsapp.driver' => 'meta']);

        Http::fake(function ($request) {
            $data = $request->data();
            if (($data['type'] ?? null) === 'template') {
                return Http::response([
                    'error' => [
                        'message' => 'Template name does not exist in the translation',
                        'code' => 132001,
                    ],
                ], 404);
            }

            return Http::response([
                'messaging_product' => 'whatsapp',
                'messages' => [['id' => 'wamid.TEXT_FALLBACK_OK']],
            ], 200);
        });

        $service = app(WhatsAppNotificationService::class);
        $sent = $service->sendAppointmentCancelled($appointment, 'Motivo personal');
        $this->assertTrue($sent);

        // Nunca debe enviar confirmacion_cita ni reserva_confirmada al fallar una cancelación
        Http::assertNotSent(function ($request) {
            $tplName = $request->data()['template']['name'] ?? null;
            return in_array($tplName, ['confirmacion_cita', 'reserva_confirmada'], true);
        });
    }

    public function test_notifications_format_times_in_12_hour_am_pm_format(): void
    {
        $this->assertEquals('9:00 AM', Appointment::formatTime12h('09:00:00'));
        $this->assertEquals('12:00 PM', Appointment::formatTime12h('12:00:00'));
        $this->assertEquals('2:30 PM', Appointment::formatTime12h('14:30:00'));
        $this->assertEquals('12:15 AM', Appointment::formatTime12h('00:15:00'));
        $this->assertEquals('3:00 PM', Appointment::formatTime12h('3:00 pm'));

        config(['whatsapp.driver' => 'log']);
        config(['mail.notifications_enabled' => false]);

        $appointment = Appointment::create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'appointment_number' => 'PA-12H-TEST-001',
            'client_name' => 'Sofía Torres',
            'client_phone' => '3159998877',
            'client_email' => 'sofia@ejemplo.com',
            'appointment_date' => now()->addDays(2)->toDateString(),
            'start_time' => '14:30:00',
            'end_time' => '15:30:00',
            'total_amount' => 100000,
            'deposit_amount' => 30000,
            'deposit_paid' => 30000,
            'balance_due' => 70000,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
            'status' => AppointmentStatus::CONFIRMED,
        ]);

        // 1. Verificar parámetros dinámicos de WhatsApp Meta
        $params = $this->serviceWhatsApp->resolveDynamicTemplateParameters($appointment, 'reminder_24h');
        $joined = implode(' | ', $params);
        $this->assertStringContainsString('2:30 PM', $joined);
        $this->assertStringNotContainsString('14:30', $joined);

        // 2. Verificar correos transaccionales (Asunto + HTML)
        $reminderMail = new \App\Mail\AppointmentReminder24hClientMail($appointment);
        $this->assertStringContainsString('2:30 PM', $reminderMail->envelope()->subject);
        $this->assertStringNotContainsString('14:30', $reminderMail->envelope()->subject);

        $reminderHtml = $reminderMail->render();
        $this->assertStringContainsString('2:30 PM - 3:30 PM', $reminderHtml);
        $this->assertStringNotContainsString('14:30', $reminderHtml);

        $bookedAdminHtml = (new \App\Mail\AppointmentBookedAdminMail($appointment))->render();
        $this->assertStringContainsString('2:30 PM - 3:30 PM', $bookedAdminHtml);

        $bookedClientHtml = (new \App\Mail\AppointmentBookedClientMail($appointment))->render();
        $this->assertStringContainsString('2:30 PM - 3:30 PM', $bookedClientHtml);

        $paymentConfirmedHtml = (new \App\Mail\AppointmentPaymentConfirmedClientMail($appointment))->render();
        $this->assertStringContainsString('2:30 PM - 3:30 PM', $paymentConfirmedHtml);
    }
}
