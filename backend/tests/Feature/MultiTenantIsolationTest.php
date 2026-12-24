<?php

namespace Tests\Feature;

use App\Enums\AppointmentStatus;
use App\Enums\PaymentMethod;
use App\Enums\ServiceCategory;
use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkingSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MultiTenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Mail::fake();
        Queue::fake();
    }

    private function createFictitiousTenant(array $overrides = []): Tenant
    {
        return Tenant::create(array_merge([
            'name' => 'Salon Alfa Test',
            'short_name' => 'Salon Alfa',
            'business_type' => 'ESTUDIO DE BELLEZA',
            'slug' => 'salon-alfa-test',
            'domain' => 'alfa.example.test',
            'phone' => '3000000001',
            'whatsapp_number' => '3000000001',
            'email' => 'alfa@example.test',
            'city' => 'Bogotá',
            'address' => 'Calle Ficticia 100 # 10-20',
            'specialties' => 'Servicios Alfa de Prueba',
            'schedule_summary' => 'Lunes a Sábado 8:00 AM - 6:00 PM',
            'primary_color' => '#112233',
            'logo_path' => 'logos/alfa.png',
            'nequi_phone' => '3000000001',
            'nequi_account_holder' => 'Titular Alfa Test',
            'nequi_account_type' => 'Personal',
            'nequi_qr_image' => 'qr/alfa.png',
            'bold_api_key' => null,
            'bold_secret_key' => null,
            'is_active' => true,
        ], $overrides));
    }

    public function test_creating_tenant_automatically_provisions_seven_default_working_schedules(): void
    {
        $tenant = $this->createFictitiousTenant();

        $schedules = WorkingSchedule::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->orderBy('day_of_week')
            ->get();

        $this->assertCount(7, $schedules);
        $this->assertEquals([0, 1, 2, 3, 4, 5, 6], $schedules->pluck('day_of_week')->all());
        $this->assertFalse((bool) $schedules->firstWhere('day_of_week', 0)->is_working_day);
        $this->assertTrue((bool) $schedules->firstWhere('day_of_week', 1)->is_working_day);
        $this->assertTrue((bool) $schedules->firstWhere('day_of_week', 6)->is_working_day);

        // Verificar idempotencia (no crea duplicados si se invoca de nuevo)
        $tenant->provisionDefaultSchedules();
        $this->assertSame(
            7,
            WorkingSchedule::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count()
        );
    }

    public function test_tenant_profile_endpoint_returns_isolated_branding_whatsapp_bold_and_working_days(): void
    {
        config([
            'payment.bold.api_key' => '',
            'payment.bold.secret_key' => '',
        ]);

        $salonA = $this->createFictitiousTenant();
        $salonB = $this->createFictitiousTenant([
            'name' => 'Salon Beta Test',
            'short_name' => 'Salon Beta',
            'slug' => 'salon-beta-test',
            'domain' => 'beta.example.test',
            'phone' => '3000000002',
            'whatsapp_number' => '3000000002',
            'email' => 'beta@example.test',
            'primary_color' => '#445566',
            'logo_path' => 'logos/beta.png',
            'bold_api_key' => 'test_beta_key',
            'bold_secret_key' => 'test_beta_secret',
        ]);

        // Habilitar domingo únicamente en Salón B para comprobar working_days dinámico
        WorkingSchedule::withoutGlobalScopes()
            ->where('tenant_id', $salonB->id)
            ->where('day_of_week', 0)
            ->update(['is_working_day' => true]);

        $responseA = $this->withHeaders(['X-Tenant-Slug' => $salonA->slug])
            ->getJson('/api/v1/tenant/profile');

        $responseA->assertOk()
            ->assertJsonPath('data.slug', 'salon-alfa-test')
            ->assertJsonPath('data.whatsapp_number', '3000000001')
            ->assertJsonPath('data.whatsapp_url', 'https://wa.me/573000000001')
            ->assertJsonPath('data.primary_color', '#112233')
            ->assertJsonPath('data.is_bold_enabled', false)
            ->assertJsonPath('data.working_days', [1, 2, 3, 4, 5, 6]);

        $this->assertStringContainsString('storage/logos/alfa.png', (string) $responseA->json('data.logo_url'));

        $responseB = $this->withHeaders(['X-Tenant-Slug' => $salonB->slug])
            ->getJson('/api/v1/tenant/profile');

        $responseB->assertOk()
            ->assertJsonPath('data.slug', 'salon-beta-test')
            ->assertJsonPath('data.whatsapp_number', '3000000002')
            ->assertJsonPath('data.whatsapp_url', 'https://wa.me/573000000002')
            ->assertJsonPath('data.primary_color', '#445566')
            ->assertJsonPath('data.is_bold_enabled', true)
            ->assertJsonPath('data.working_days', [0, 1, 2, 3, 4, 5, 6]);

        $this->assertStringContainsString('storage/logos/beta.png', (string) $responseB->json('data.logo_url'));
    }

    public function test_nequi_info_endpoint_returns_isolated_payment_data_per_tenant(): void
    {
        $salonA = $this->createFictitiousTenant();
        $salonB = $this->createFictitiousTenant([
            'name' => 'Salon Beta Test',
            'short_name' => 'Salon Beta',
            'slug' => 'salon-beta-test',
            'domain' => 'beta.example.test',
            'nequi_phone' => '3000000002',
            'nequi_account_holder' => 'Titular Beta Test',
            'nequi_qr_image' => 'qr/beta.png',
        ]);

        $resA = $this->withHeaders(['X-Tenant-Slug' => $salonA->slug])
            ->getJson('/api/v1/payments/nequi-info');

        $resA->assertOk()
            ->assertJsonPath('data.account_holder', 'Titular Alfa Test')
            ->assertJsonPath('data.raw_account_number', '3000000001');
        $this->assertStringContainsString('storage/qr/alfa.png', (string) $resA->json('data.qr_image_url'));

        $resB = $this->withHeaders(['X-Tenant-Slug' => $salonB->slug])
            ->getJson('/api/v1/payments/nequi-info');

        $resB->assertOk()
            ->assertJsonPath('data.account_holder', 'Titular Beta Test')
            ->assertJsonPath('data.raw_account_number', '3000000002');
        $this->assertStringContainsString('storage/qr/beta.png', (string) $resB->json('data.qr_image_url'));
    }

    public function test_appointment_number_uses_dynamic_tenant_code_prefix(): void
    {
        $salonA = $this->createFictitiousTenant([
            'name' => 'Salon Alfa Test',
            'short_name' => 'Salon Alfa',
            'slug' => 'salon-alfa-test',
        ]);
        $salonB = $this->createFictitiousTenant([
            'name' => 'Glamour Studio Test',
            'short_name' => 'Glamour Studio',
            'slug' => 'glamour-studio-test',
            'domain' => 'glamour.example.test',
        ]);

        $serviceA = Service::withoutGlobalScopes()->create([
            'tenant_id' => $salonA->id,
            'name' => 'Servicio Alfa',
            'slug' => 'servicio-alfa',
            'category' => ServiceCategory::MANICURA->value,
            'duration_minutes' => 60,
            'base_price' => 50000,
            'deposit_amount' => 15000,
            'is_active' => true,
        ]);

        $serviceB = Service::withoutGlobalScopes()->create([
            'tenant_id' => $salonB->id,
            'name' => 'Servicio Glamour',
            'slug' => 'servicio-glamour',
            'category' => ServiceCategory::PEDICURA->value,
            'duration_minutes' => 60,
            'base_price' => 60000,
            'deposit_amount' => 20000,
            'is_active' => true,
        ]);

        $apptA = Appointment::withoutGlobalScopes()->create([
            'tenant_id' => $salonA->id,
            'service_id' => $serviceA->id,
            'client_name' => 'Clienta Prueba Uno',
            'client_phone' => '3000000011',
            'client_email' => 'clienta1@example.test',
            'appointment_date' => now()->addDays(2)->toDateString(),
            'start_time' => '10:00:00',
            'end_time' => '11:00:00',
            'status' => AppointmentStatus::CONFIRMED,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
            'total_amount' => 50000,
            'deposit_amount' => 15000,
            'deposit_paid' => 15000,
            'balance_due' => 35000,
        ]);

        $apptB = Appointment::withoutGlobalScopes()->create([
            'tenant_id' => $salonB->id,
            'service_id' => $serviceB->id,
            'client_name' => 'Clienta Prueba Dos',
            'client_phone' => '3000000012',
            'client_email' => 'clienta2@example.test',
            'appointment_date' => now()->addDays(2)->toDateString(),
            'start_time' => '11:00:00',
            'end_time' => '12:00:00',
            'status' => AppointmentStatus::CONFIRMED,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
            'total_amount' => 60000,
            'deposit_amount' => 20000,
            'deposit_paid' => 20000,
            'balance_due' => 40000,
        ]);

        $this->assertStringStartsWith('SA-', $apptA->appointment_number);
        $this->assertStringStartsWith('GS-', $apptB->appointment_number);
    }

    public function test_services_are_strictly_isolated_between_tenants(): void
    {
        $salonA = $this->createFictitiousTenant();
        $salonB = $this->createFictitiousTenant([
            'name' => 'Salon Beta Test',
            'short_name' => 'Salon Beta',
            'slug' => 'salon-beta-test',
            'domain' => 'beta.example.test',
        ]);

        Service::withoutGlobalScopes()->create([
            'tenant_id' => $salonA->id,
            'name' => 'Servicio Exclusivo Alfa',
            'slug' => 'servicio-exclusivo-alfa',
            'category' => ServiceCategory::MANICURA->value,
            'duration_minutes' => 45,
            'base_price' => 45000,
            'deposit_amount' => 15000,
            'is_active' => true,
        ]);

        Service::withoutGlobalScopes()->create([
            'tenant_id' => $salonB->id,
            'name' => 'Servicio Exclusivo Beta',
            'slug' => 'servicio-exclusivo-beta',
            'category' => ServiceCategory::PEDICURA->value,
            'duration_minutes' => 60,
            'base_price' => 55000,
            'deposit_amount' => 20000,
            'is_active' => true,
        ]);

        $resA = $this->withHeaders(['X-Tenant-Slug' => $salonA->slug])
            ->getJson('/api/v1/services');

        $resA->assertOk();
        $namesA = collect($resA->json('data'))->pluck('name')->all();
        $this->assertSame(['Servicio Exclusivo Alfa'], $namesA);

        $resB = $this->withHeaders(['X-Tenant-Slug' => $salonB->slug])
            ->getJson('/api/v1/services');

        $resB->assertOk();
        $namesB = collect($resB->json('data'))->pluck('name')->all();
        $this->assertSame(['Servicio Exclusivo Beta'], $namesB);
    }

    public function test_working_schedule_admin_endpoint_auto_repairs_missing_schedules(): void
    {
        $tenant = $this->createFictitiousTenant([
            'name' => 'Salon Legacy Test',
            'short_name' => 'Salon Legacy',
            'slug' => 'salon-legacy-test',
            'domain' => 'legacy.example.test',
        ]);

        // Simular un tenant antiguo sin jornadas creadas
        WorkingSchedule::withoutGlobalScopes()->where('tenant_id', $tenant->id)->delete();
        $this->assertSame(0, WorkingSchedule::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count());

        $admin = User::create([
            'tenant_id' => $tenant->id,
            'name' => 'Admin Legacy Test',
            'email' => 'admin.legacy@example.test',
            'password' => bcrypt('TestPass2026!'),
            'role' => UserRole::ADMIN,
            'phone' => '3000000099',
            'is_active' => true,
        ]);

        Sanctum::actingAs($admin);

        $response = $this->withHeaders(['X-Tenant-Slug' => $tenant->slug])
            ->getJson('/api/v1/admin/working-schedules');

        $response->assertOk()
            ->assertJsonCount(7, 'data');
    }
}
