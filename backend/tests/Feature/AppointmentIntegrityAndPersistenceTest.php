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
use App\Services\BookingAvailabilityService;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AppointmentIntegrityAndPersistenceTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected User $admin;
    protected string $token;
    protected Service $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $this->tenant = Tenant::where('slug', 'paola-aguilera')->firstOrFail();
        $this->admin = User::where('email', 'paola@nuvex-belleza.com')->firstOrFail();
        $this->token = $this->admin->createToken('integrity-test', [$this->admin->role->value])->plainTextToken;
        $this->service = Service::where('tenant_id', $this->tenant->id)->where('is_active', true)->firstOrFail();
    }

    protected function authHeaders(array $extra = []): array
    {
        return array_merge([
            'Authorization' => "Bearer {$this->token}",
            'Accept' => 'application/json',
            'X-Tenant-Slug' => $this->tenant->slug,
        ], $extra);
    }

    public function test_deleting_service_with_appointments_deactivates_it_and_preserves_appointments(): void
    {
        $targetDate = Carbon::now()->addDays(4)->format('Y-m-d');

        $createRes = $this->postJson('/api/v1/admin/appointments', [
            'service_id' => $this->service->id,
            'appointment_date' => $targetDate,
            'start_time' => '15:30',
            'end_time' => '17:00',
            'client_name' => 'Laura Rodriguez',
            'client_phone' => '3159988776',
            'status' => AppointmentStatus::CONFIRMED->value,
        ], $this->authHeaders());

        $createRes->assertCreated();
        $appointmentId = $createRes->json('data.id');
        $appointmentNumber = $createRes->json('data.appointment_number');

        // Intentar dar de baja / eliminar el servicio desde administración
        $deleteRes = $this->deleteJson("/api/v1/admin/services/{$this->service->id}", [], $this->authHeaders());

        $deleteRes->assertOk()
            ->assertJson([
                'success' => true,
                'action' => 'deactivated',
            ]);

        // El servicio debe seguir existiendo en BD pero inactivo
        $this->assertDatabaseHas('services', [
            'id' => $this->service->id,
            'is_active' => false,
        ]);

        // La cita NO debe haberse perdido ni borrado en cascada
        $this->assertDatabaseHas('appointments', [
            'id' => $appointmentId,
            'appointment_number' => $appointmentNumber,
        ]);

        // El comprobante público debe seguir respondiendo 200 (nunca 404)
        $this->get("/reserva/confirmacion/{$appointmentNumber}")
            ->assertStatus(200);

        // El horario sigue protegido contra traslapes
        $otherService = Service::where('tenant_id', $this->tenant->id)
            ->where('id', '!=', $this->service->id)
            ->firstOrFail();

        $overlapRes = $this->postJson('/api/v1/admin/appointments', [
            'service_id' => $otherService->id,
            'appointment_date' => $targetDate,
            'start_time' => '15:30',
            'end_time' => '16:30',
            'client_name' => 'Otra Clienta',
            'client_phone' => '3101112233',
        ], $this->authHeaders());

        $overlapRes->assertStatus(422)
            ->assertJson(['success' => false]);
    }

    public function test_deleting_service_without_appointments_removes_it_permanently(): void
    {
        $unusedService = Service::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Tratamiento Temporal Sin Citas',
            'slug' => 'tratamiento-temporal-sin-citas',
            'category' => ServiceCategory::MANICURA,
            'duration_minutes' => 30,
            'base_price' => 30000,
            'deposit_amount' => 0,
            'is_active' => true,
        ]);

        $res = $this->deleteJson("/api/v1/admin/services/{$unusedService->id}", [], $this->authHeaders());

        $res->assertOk()
            ->assertJson([
                'success' => true,
                'action' => 'deleted',
            ]);

        $this->assertDatabaseMissing('services', ['id' => $unusedService->id]);
    }

    public function test_direct_eloquent_delete_of_service_with_appointments_is_blocked(): void
    {
        Appointment::create([
            'tenant_id' => $this->tenant->id,
            'service_id' => $this->service->id,
            'client_name' => 'Clienta Protegida',
            'client_phone' => '3123334455',
            'appointment_date' => Carbon::now()->addDays(5)->toDateString(),
            'start_time' => '10:00:00',
            'end_time' => '11:00:00',
            'status' => AppointmentStatus::CONFIRMED,
            'total_amount' => 60000,
            'deposit_amount' => 0,
            'deposit_paid' => 0,
            'balance_due' => 60000,
        ]);

        $this->expectException(\DomainException::class);
        $this->service->delete();
    }

    public function test_admin_cannot_create_or_update_appointment_with_end_time_before_or_equal_start_time(): void
    {
        $targetDate = Carbon::now()->addDays(4)->format('Y-m-d');

        // 1. Duración 0 (ej. servicio 5 min mal redondeado a 10:00 - 10:00)
        $zeroDurRes = $this->postJson('/api/v1/admin/appointments', [
            'service_id' => $this->service->id,
            'appointment_date' => $targetDate,
            'start_time' => '10:00',
            'end_time' => '10:00',
            'client_name' => 'Zero Duration Client',
            'client_phone' => '3101234567',
        ], $this->authHeaders());

        $zeroDurRes->assertStatus(422)
            ->assertJson(['success' => false]);

        $this->assertDatabaseMissing('appointments', [
            'client_name' => 'Zero Duration Client',
        ]);

        // 2. Cruce de medianoche / hora fin menor a inicio (23:00 - 00:00)
        $negativeDurRes = $this->postJson('/api/v1/admin/appointments', [
            'service_id' => $this->service->id,
            'appointment_date' => $targetDate,
            'start_time' => '23:00',
            'end_time' => '00:00',
            'client_name' => 'Midnight Wrap Client',
            'client_phone' => '3107654321',
        ], $this->authHeaders());

        $negativeDurRes->assertStatus(422)
            ->assertJson(['success' => false]);

        // 3. Crear cita válida y validar que update tampoco acepte end_time <= start_time
        $validRes = $this->postJson('/api/v1/admin/appointments', [
            'service_id' => $this->service->id,
            'appointment_date' => $targetDate,
            'start_time' => '10:00',
            'end_time' => '11:00',
            'client_name' => 'Valid Client',
            'client_phone' => '3109998888',
        ], $this->authHeaders());

        $validRes->assertCreated();
        $id = $validRes->json('data.id');

        $invalidUpdate = $this->putJson("/api/v1/admin/appointments/{$id}", [
            'start_time' => '11:00',
            'end_time' => '11:00',
        ], $this->authHeaders());

        $invalidUpdate->assertStatus(422)
            ->assertJson(['success' => false]);
    }

    public function test_admin_pending_deposit_appointment_blocks_slot_after_15_minutes_while_public_hold_expires(): void
    {
        $targetDate = Carbon::now()->next(Carbon::THURSDAY)->toDateString();

        // 1. Cita creada por administrador (user_id != null) en PENDING_DEPOSIT hace 45 minutos
        $adminAppt = Appointment::create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->admin->id,
            'service_id' => $this->service->id,
            'client_name' => 'Admin Pending Deposit',
            'client_phone' => '3112223344',
            'appointment_date' => $targetDate,
            'start_time' => '09:00:00',
            'end_time' => '10:00:00',
            'status' => AppointmentStatus::PENDING_DEPOSIT,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
            'total_amount' => 60000,
            'deposit_amount' => 50000,
            'deposit_paid' => 0,
            'balance_due' => 60000,
        ]);
        Appointment::where('id', $adminAppt->id)->update(['created_at' => Carbon::now()->subMinutes(45)]);

        // Debe seguir bloqueando conflictos y disponibilidad
        $this->assertNotNull(Appointment::findConflicting($targetDate, '09:00:00', '10:00:00'));

        $overlapRes = $this->postJson('/api/v1/admin/appointments', [
            'service_id' => $this->service->id,
            'appointment_date' => $targetDate,
            'start_time' => '09:00',
            'end_time' => '10:00',
            'client_name' => 'Duplicate Attempt',
            'client_phone' => '3115556677',
        ], $this->authHeaders());

        $overlapRes->assertStatus(422);

        $slots = app(BookingAvailabilityService::class)->getAvailableSlots($this->service, $targetDate, false, null, true);
        $this->assertFalse(collect($slots)->contains('start_time', '09:00'));

        // 2. Hold temporal del portal público (user_id == null) en PENDING_DEPOSIT hace 45 minutos -> SÍ debe expirar
        $publicHold = Appointment::create([
            'tenant_id' => $this->tenant->id,
            'user_id' => null,
            'service_id' => $this->service->id,
            'client_name' => 'Expired Public Hold',
            'client_phone' => '3118889900',
            'appointment_date' => $targetDate,
            'start_time' => '11:00:00',
            'end_time' => '12:00:00',
            'status' => AppointmentStatus::PENDING_DEPOSIT,
            'payment_method' => PaymentMethod::NEQUI_TRANSFER,
            'total_amount' => 60000,
            'deposit_amount' => 50000,
            'deposit_paid' => 0,
            'balance_due' => 60000,
        ]);
        Appointment::where('id', $publicHold->id)->update(['created_at' => Carbon::now()->subMinutes(45)]);

        $this->assertNull(Appointment::findConflicting($targetDate, '11:00:00', '12:00:00'));
    }

    public function test_whatsapp_is_not_sent_when_admin_booking_fails_conflict_and_is_sent_after_commit(): void
    {
        $this->tenant->update([
            'whatsapp_driver' => 'meta',
            'whatsapp_number' => '3103248385',
            'meta_phone_number_id' => '123456789012345',
            'meta_waba_id' => '987654321098765',
            'meta_access_token' => 'EAAG_TEST_TOKEN',
        ]);
        config(['whatsapp.enabled' => true, 'whatsapp.driver' => 'meta']);

        Http::fake([
            '*' => Http::response(['messages' => [['id' => 'wamid.test']]], 200),
        ]);

        $targetDate = Carbon::now()->addDays(6)->format('Y-m-d');

        // 1. Primera cita exitosa: guarda en BD y envía WhatsApp
        $first = $this->postJson('/api/v1/admin/appointments', [
            'service_id' => $this->service->id,
            'appointment_date' => $targetDate,
            'start_time' => '15:30',
            'end_time' => '17:00',
            'client_name' => 'Laura Primera',
            'client_phone' => '3151112233',
        ], $this->authHeaders());

        $first->assertCreated();
        $this->assertDatabaseHas('appointments', [
            'id' => $first->json('data.id'),
            'appointment_date' => $targetDate . ' 00:00:00',
        ]);
        $sentAfterFirst = count(Http::recorded());
        $this->assertGreaterThan(0, $sentAfterFirst);

        // 2. Segunda cita en el mismo horario: falla 422 y NO debe disparar ninguna petición a Meta
        $second = $this->postJson('/api/v1/admin/appointments', [
            'service_id' => $this->service->id,
            'appointment_date' => $targetDate,
            'start_time' => '15:30',
            'end_time' => '17:00',
            'client_name' => 'Laura Duplicada',
            'client_phone' => '3154445566',
        ], $this->authHeaders());

        $second->assertStatus(422);
        $this->assertCount($sentAfterFirst, Http::recorded());
    }

    public function test_authenticated_admin_without_tenant_header_uses_own_tenant_even_with_multiple_tenants(): void
    {
        // Crear un segundo salón activo (con ID más reciente)
        $otherTenant = Tenant::create([
            'name' => 'Otro Salon Demo',
            'slug' => 'otro-salon-demo',
            'domain' => 'otro-salon.test',
            'is_active' => true,
        ]);

        $targetDate = Carbon::now()->addDays(5)->format('Y-m-d');

        // Petición SIN encabezado X-Tenant-Slug (solo Bearer token del admin del tenant 1)
        $headersWithoutTenant = [
            'Authorization' => "Bearer {$this->token}",
            'Accept' => 'application/json',
        ];

        $createRes = $this->postJson('/api/v1/admin/appointments', [
            'service_id' => $this->service->id,
            'appointment_date' => $targetDate,
            'start_time' => '14:00',
            'end_time' => '15:00',
            'client_name' => 'Clienta Tenant Uno',
            'client_phone' => '3190001122',
        ], $headersWithoutTenant);

        $createRes->assertCreated();
        $this->assertDatabaseHas('appointments', [
            'id' => $createRes->json('data.id'),
            'tenant_id' => $this->tenant->id,
        ]);
        $this->assertNotEquals($otherTenant->id, Appointment::withoutGlobalScopes()->find($createRes->json('data.id'))->tenant_id);

        // Al consultar las citas sin header X-Tenant-Slug también debe devolver la cita del tenant del admin
        $listRes = $this->getJson("/api/v1/admin/appointments?date={$targetDate}&all=1", $headersWithoutTenant);
        $listRes->assertOk();
        $this->assertTrue(collect($listRes->json('data'))->contains('id', $createRes->json('data.id')));
    }
}
