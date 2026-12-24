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
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SuperAdminMultiTenantTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenantPaola;
    protected User $superAdmin;
    protected User $salonAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $this->tenantPaola = Tenant::where('slug', 'paola-aguilera')->first();
        $this->superAdmin = User::where('email', 'admin@nuvex-tecnologia.com')->first();
        $this->salonAdmin = User::where('email', 'paola@nuvex-belleza.com')->first();
    }

    public function test_super_admin_can_access_superadmin_panel(): void
    {
        $this->actingAs($this->superAdmin);

        $response = $this->get('/superadmin');
        $response->assertSuccessful();

        $responseTenants = $this->get('/superadmin/tenants');
        $responseTenants->assertSuccessful();

        $responseEdit = $this->get("/superadmin/tenants/{$this->tenantPaola->id}/edit");
        $responseEdit->assertSuccessful();

        $responseUsers = $this->get('/superadmin/super-admin-users');
        $responseUsers->assertSuccessful();
    }

    public function test_salon_admin_cannot_access_superadmin_panel(): void
    {
        $this->actingAs($this->salonAdmin);

        $response = $this->get('/superadmin');
        $response->assertForbidden();

        $responseTenants = $this->get('/superadmin/tenants');
        $responseTenants->assertForbidden();
    }

    public function test_super_admin_can_create_new_tenant(): void
    {
        $this->actingAs($this->superAdmin);

        $newTenant = Tenant::create([
            'name' => 'Studio Glamour Bogota',
            'slug' => 'studio-glamour',
            'domain' => 'glamour.salonesgo.com',
            'phone' => '3118889900',
            'email' => 'contacto@studioglamour.co',
            'address' => 'Calle 85 # 12-40, Zona Rosa',
            'city' => 'Bogota',
            'primary_color' => '#6366f1',
            'nequi_phone' => '3118889900',
            'nequi_account_holder' => 'Studio Glamour SAS',
            'nequi_account_type' => 'Ahorros Nequi',
            'subscription_status' => 'active',
            'plan_name' => 'SaaS Pro SalonesGO',
            'max_appointments_per_month' => 500,
            'is_active' => true,
        ]);

        $this->assertDatabaseHas('tenants', [
            'slug' => 'studio-glamour',
            'name' => 'Studio Glamour Bogota',
        ]);

        $glamourAdmin = User::create([
            'tenant_id' => $newTenant->id,
            'name' => 'Directora Glamour',
            'email' => 'admin@studioglamour.co',
            'password' => Hash::make('Glamour2026!*'),
            'role' => UserRole::ADMIN,
            'phone' => '3118889900',
            'is_active' => true,
        ]);

        $this->assertTrue($glamourAdmin->canAccessTenant($newTenant));
        $this->assertFalse($glamourAdmin->canAccessTenant($this->tenantPaola));
    }

    public function test_multi_tenant_data_isolation(): void
    {
        $tenantGlamour = Tenant::create([
            'name' => 'Studio Glamour',
            'slug' => 'studio-glamour',
            'phone' => '3118889900',
            'email' => 'info@glamour.co',
            'address' => 'Calle 85 # 12-40',
            'city' => 'Bogota',
            'subscription_status' => 'active',
            'plan_name' => 'Pro',
            'is_active' => true,
        ]);

        $glamourService = Service::create([
            'tenant_id' => $tenantGlamour->id,
            'name' => 'Balayage Deluxe Glamour',
            'slug' => 'balayage-deluxe',
            'category' => ServiceCategory::CORPORAL_MASAJES,
            'description' => 'Diseno de color premium',
            'duration_minutes' => 180,
            'base_price' => 350000,
            'deposit_amount' => 100000,
            'is_active' => true,
        ]);

        $glamourAppointment = Appointment::create([
            'tenant_id' => $tenantGlamour->id,
            'service_id' => $glamourService->id,
            'client_name' => 'Sofia Vergara',
            'client_phone' => '3109990011',
            'appointment_date' => now()->addDays(2)->toDateString(),
            'start_time' => '10:00:00',
            'end_time' => '13:00:00',
            'total_amount' => 350000,
            'deposit_amount' => 100000,
            'deposit_paid' => 100000,
            'balance_due' => 250000,
            'payment_method' => PaymentMethod::BOLD_ONLINE,
            'status' => AppointmentStatus::CONFIRMED,
        ]);

        // 1. Paola's context
        $this->actingAs($this->salonAdmin);
        Filament::setTenant($this->tenantPaola);

        $paolaServices = Service::all()->pluck('name')->toArray();
        $paolaAppointments = Appointment::all()->pluck('client_name')->toArray();

        $this->assertNotContains('Balayage Deluxe Glamour', $paolaServices);
        $this->assertNotContains('Sofia Vergara', $paolaAppointments);
        $this->assertContains('Limpieza Facial Profunda con Vapor de Ozono e Hidratacion', $paolaServices);

        // 2. Glamour's context
        $glamourAdmin = User::create([
            'tenant_id' => $tenantGlamour->id,
            'name' => 'Directora Glamour',
            'email' => 'admin@studioglamour.co',
            'password' => Hash::make('Glamour2026!*'),
            'role' => UserRole::ADMIN,
            'phone' => '3118889900',
            'is_active' => true,
        ]);

        $this->actingAs($glamourAdmin);
        Filament::setTenant($tenantGlamour);

        $glamourServices = Service::all()->pluck('name')->toArray();
        $glamourAppointments = Appointment::all()->pluck('client_name')->toArray();

        $this->assertContains('Balayage Deluxe Glamour', $glamourServices);
        $this->assertContains('Sofia Vergara', $glamourAppointments);
        $this->assertNotContains('Limpieza Facial Profunda con Vapor de Ozono e Hidratacion', $glamourServices);
    }

    public function test_super_admin_can_access_email_templates_page(): void
    {
        $this->actingAs($this->superAdmin);

        $response = $this->get('/superadmin/plantillas-correo');
        $response->assertSuccessful();
        $response->assertSee('Plantillas de Correo');
        $response->assertSee('Recordatorio 24 Horas Antes');
    }

    public function test_email_preview_endpoint_renders_templates(): void
    {
        $this->actingAs($this->superAdmin);

        $templates = ['reminder-24h', 'booked-admin', 'booked-client', 'payment-confirmed'];

        foreach ($templates as $tpl) {
            $response = $this->get("/superadmin/email-preview/{$tpl}");
            $response->assertSuccessful();
            $response->assertHeader('Content-Type', 'text/html; charset=UTF-8');
        }
    }

    public function test_super_admin_can_update_user_password(): void
    {
        $this->actingAs($this->superAdmin);
        Filament::setCurrentPanel(Filament::getPanel('superadmin'));

        \Livewire\Livewire::test(
            \App\Filament\SuperAdmin\Resources\SuperAdminUserResource\Pages\EditSuperAdminUser::class,
            ['record' => $this->salonAdmin->getRouteKey()]
        )
            ->assertSchemaStateSet([
                'password' => null, // Verified: password must be empty on load!
            ])
            ->fillForm([
                'name' => 'Paola Andrea Updated',
                'password' => 'NuevaClave2026!*',
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertRedirect(\App\Filament\SuperAdmin\Resources\SuperAdminUserResource::getUrl('index'));

        $this->salonAdmin->refresh();
        $this->assertEquals('Paola Andrea Updated', $this->salonAdmin->name);
        $this->assertTrue(Hash::check('NuevaClave2026!*', $this->salonAdmin->password));
    }

    public function test_super_admin_updating_user_without_password_keeps_existing_password(): void
    {
        $this->actingAs($this->superAdmin);
        Filament::setCurrentPanel(Filament::getPanel('superadmin'));
        $originalHash = $this->salonAdmin->password;

        \Livewire\Livewire::test(
            \App\Filament\SuperAdmin\Resources\SuperAdminUserResource\Pages\EditSuperAdminUser::class,
            ['record' => $this->salonAdmin->getRouteKey()]
        )
            ->fillForm([
                'name' => 'Paola Name Only',
                'password' => '',
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertRedirect(\App\Filament\SuperAdmin\Resources\SuperAdminUserResource::getUrl('index'));

        $this->salonAdmin->refresh();
        $this->assertEquals('Paola Name Only', $this->salonAdmin->name);
        $this->assertEquals($originalHash, $this->salonAdmin->password);
    }

    public function test_super_admin_can_delete_user_from_table(): void
    {
        $this->actingAs($this->superAdmin);
        Filament::setCurrentPanel(Filament::getPanel('superadmin'));

        $userToDelete = User::create([
            'tenant_id' => $this->tenantPaola->id,
            'name' => 'Usuario Temporal',
            'email' => 'temporal@nuvex.co',
            'password' => Hash::make('ClaveTemp123!'),
            'role' => UserRole::CLIENT,
            'is_active' => true,
        ]);

        \Livewire\Livewire::test(
            \App\Filament\SuperAdmin\Resources\SuperAdminUserResource\Pages\ListSuperAdminUsers::class
        )
            ->callTableAction('delete', $userToDelete)
            ->assertHasNoTableActionErrors();

        $this->assertDatabaseMissing('users', [
            'id' => $userToDelete->id,
        ]);
    }

    public function test_super_admin_can_view_and_update_full_tenant_via_api(): void
    {
        $this->actingAs($this->superAdmin, 'sanctum');

        // Test showTenant
        $response = $this->getJson("/api/v1/super-admin/tenants/{$this->tenantPaola->id}");
        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', $this->tenantPaola->name)
            ->assertJsonStructure(['data' => ['appointments_count', 'users_count']]);

        // Test updateTenant with full suite of fields
        $payload = [
            'name' => 'Paola Aguilera Premium Studio',
            'short_name' => 'Paola Studio',
            'business_type' => 'SPA & ESTÉTICA AVANZADA',
            'primary_color' => '#10B981',
            'whatsapp_number' => '3103248385',
            'phone' => '6017654321',
            'city' => 'Medellín',
            'address' => 'El Poblado Cra 43A # 1-50',
            'schedule_summary' => 'Lun - Sáb 9:00 AM - 7:00 PM',
            'specialties' => 'Cejas y Pestañas VIP',
            'nequi_phone' => '3103248385',
            'nequi_account_holder' => 'Paola Andrea Aguilera',
            'nequi_account_type' => 'Personal',
            'bold_api_key' => 'test_bold_key_123',
            'bold_secret_key' => 'test_bold_secret_456',
            'whatsapp_driver' => 'meta',
            'meta_phone_number_id' => '109988776655443',
            'meta_waba_id' => '209988776655443',
            'meta_verify_token' => 'nuvex_verify_custom',
            'meta_access_token' => 'EAAG_test_access_token_super_admin',
            'plan_name' => 'SaaS Enterprise Nuvex',
            'subscription_status' => 'active',
            'max_appointments_per_month' => 1000,
            'is_active' => true,
        ];

        $updateResponse = $this->putJson("/api/v1/super-admin/tenants/{$this->tenantPaola->id}", $payload);
        $updateResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'Paola Aguilera Premium Studio')
            ->assertJsonPath('data.nequi_phone', '3103248385')
            ->assertJsonPath('data.meta_phone_number_id', '109988776655443')
            ->assertJsonPath('data.plan_name', 'SaaS Enterprise Nuvex')
            ->assertJsonPath('data.max_appointments_per_month', 1000);

        $this->tenantPaola->refresh();
        $this->assertEquals('Paola Aguilera Premium Studio', $this->tenantPaola->name);
        $this->assertEquals('3103248385', $this->tenantPaola->nequi_phone);
        $this->assertEquals('meta', $this->tenantPaola->whatsapp_driver);
        $this->assertEquals('SaaS Enterprise Nuvex', $this->tenantPaola->plan_name);
        $this->assertEquals(1000, $this->tenantPaola->max_appointments_per_month);
    }

    public function test_super_admin_can_access_email_templates_api_endpoints(): void
    {
        $this->actingAs($this->superAdmin, 'sanctum');
        \Illuminate\Support\Facades\Mail::fake();

        // 1. Get templates catalog and SMTP status
        $catalogResponse = $this->getJson('/api/v1/super-admin/email-templates');
        $catalogResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'data' => [
                    'templates',
                    'smtp',
                    'recent_appointments',
                ]
            ]);

        // 2. Preview rendered HTML
        $previewResponse = $this->getJson('/api/v1/super-admin/email-templates/reminder-24h/preview');
        $previewResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.key', 'reminder-24h')
            ->assertJsonStructure(['data' => ['html', 'subject', 'appointment_id']]);

        // 3. Send test email
        $sendResponse = $this->postJson('/api/v1/super-admin/email-templates/reminder-24h/send-test', [
            'email' => 'test_admin@nuvex-tecnologia.com',
        ]);
        $sendResponse->assertOk()
            ->assertJsonPath('success', true);

        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\AppointmentReminder24hClientMail::class);
    }
}