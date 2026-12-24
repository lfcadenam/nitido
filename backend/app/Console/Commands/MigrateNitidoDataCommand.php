<?php

namespace App\Console\Commands;

use App\Enums\AppointmentStatus;
use App\Enums\PaymentMethod;
use App\Enums\ServiceCategory;
use App\Models\Appointment;
use App\Models\BlockedSlot;
use App\Models\Customer;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\WorkingSchedule;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class MigrateNitidoDataCommand extends Command
{
    protected $signature = 'nitido:migrate-data
        {--with-test-booking : Incluir también el cliente y la cita de prueba del entorno local}';

    protected $description = 'Migra de forma idempotente la configuración y datos base de NÍTIDO (tenant, usuarios, servicios, horarios y bloqueos) a producción.';

    public function handle(): int
    {
        $this->info('Iniciando migración de datos de NÍTIDO...');

        DB::transaction(function () {
            $appUrl = rtrim((string) config('app.url', 'https://nitido.nuvex-tecnologia.com'), '/');
            $domain = parse_url($appUrl, PHP_URL_HOST) ?: 'nitido.nuvex-tecnologia.com';
            $metaToken = (string) config('whatsapp.meta.access_token', '');

            // 1. Tenant NÍTIDO
            $tenantAttributes = [
                'name' => 'NÍTIDO',
                'short_name' => 'NÍTIDO',
                'domain' => $domain,
                'phone' => '3106080402',
                'email' => 'luisferdeveloper@gmail.com',
                'address' => null,
                'city' => 'Bogotá',
                'primary_color' => '#0284c7',
                'nequi_account_type' => 'Personal',
                'subscription_status' => 'active',
                'plan_name' => 'SaaS Enterprise Nuvex',
                'max_appointments_per_month' => 1000,
                'is_active' => true,
                'business_type' => 'LAVADO Y DESINFECCIÓN DE CASCOS',
                'specialties' => 'Sé imparable, con tu casco como nuevo. Desarme completo, lavado profundo y desinfección a vapor.',
                'schedule_summary' => 'Lunes a Sábado 8:00 AM - 6:00 PM',
                'whatsapp_number' => '3106080402',
                'whatsapp_driver' => 'meta',
                'meta_phone_number_id' => (string) (config('whatsapp.meta.phone_number_id') ?: '1095482376978675'),
                'meta_waba_id' => (string) (config('whatsapp.meta.waba_id') ?: '2452356358559542'),
                'meta_verify_token' => (string) (config('whatsapp.meta.verify_token') ?: 'nuvex_meta_verify_2026'),
                'max_concurrent_slots' => 3,
                'max_daily_capacity' => 12,
                'require_deposit' => false,
            ];

            if ($metaToken !== '' && ! str_contains($metaToken, 'PEGA_AQUI')) {
                $tenantAttributes['meta_access_token'] = $metaToken;
            }

            $tenant = Tenant::withoutGlobalScopes()->updateOrCreate(
                ['slug' => 'nitido'],
                $tenantAttributes
            );

            $this->info("  [OK] Tenant: {$tenant->name} (ID {$tenant->id}, dominio: {$tenant->domain})");

            // 2. Usuarios (usando DB::table para conservar el hash bcrypt exacto sin doble hasheo)
            $now = now();
            $users = [
                [
                    'email' => 'luisferdeveloper@gmail.com',
                    'name' => 'Luis Fernando Cadena',
                    'role' => 'SUPER_ADMIN',
                    'phone' => null,
                    'is_active' => 1,
                    'password' => '$2y$12$HrgNl.SHe5MAGd/dQ/odiuTJxhzMA7boM3qNzwPf8QyRiIPBl1DZa',
                    'tenant_id' => $tenant->id,
                ],
                [
                    'email' => 'admin@nitido.com',
                    'name' => 'Administrador Nitido',
                    'role' => 'ADMIN',
                    'phone' => null,
                    'is_active' => 1,
                    'password' => '$2y$12$qca3FxYLVFGvMiOrK1vRAOrDt2dkNgF.tH6s5zF0.nkv.4y0KR1bu',
                    'tenant_id' => $tenant->id,
                ],
            ];

            foreach ($users as $userData) {
                $exists = DB::table('users')->where('email', $userData['email'])->exists();
                if ($exists) {
                    DB::table('users')->where('email', $userData['email'])->update([
                        'name' => $userData['name'],
                        'role' => $userData['role'],
                        'is_active' => $userData['is_active'],
                        'tenant_id' => $userData['tenant_id'],
                        'updated_at' => $now,
                    ]);
                } else {
                    DB::table('users')->insert(array_merge($userData, [
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]));
                }
            }
            $this->info('  [OK] Usuarios migrados: luisferdeveloper@gmail.com (SUPER_ADMIN), admin@nitido.com (ADMIN)');

            // 3. Servicios (con imágenes relativas /assets/services/* incluidas en la imagen Docker del frontend)
            $servicesData = [
                [
                    'slug' => 'lavado-integral-nitido',
                    'name' => 'Lavado Integral Nítido',
                    'category' => ServiceCategory::LAVADO_INTEGRAL,
                    'description' => null,
                    'duration_minutes' => 120,
                    'base_price' => 35000,
                    'deposit_amount' => 0,
                    'image_url' => '/assets/services/lavado-integral.jpg',
                    'is_active' => true,
                    'is_favorite' => true,
                    'sort_order' => 0,
                ],
                [
                    'slug' => 'desinfeccion-express-a-vapor',
                    'name' => 'Desinfección Express a Vapor',
                    'category' => ServiceCategory::VAPOR_DESINFECCION,
                    'description' => null,
                    'duration_minutes' => 60,
                    'base_price' => 18000,
                    'deposit_amount' => 0,
                    'image_url' => '/assets/services/desinfeccion-vapor.jpg',
                    'is_active' => true,
                    'is_favorite' => false,
                    'sort_order' => 0,
                ],
                [
                    'slug' => 'combo-2-cascos-piloto-acompanante',
                    'name' => 'Combo 2 Cascos (Piloto + Acompañante)',
                    'category' => ServiceCategory::COMBOS,
                    'description' => null,
                    'duration_minutes' => 180,
                    'base_price' => 60000,
                    'deposit_amount' => 0,
                    'image_url' => '/assets/services/combo-2-cascos.jpg',
                    'is_active' => true,
                    'is_favorite' => true,
                    'sort_order' => 0,
                ],
            ];

            $firstService = null;
            foreach ($servicesData as $svc) {
                $model = Service::withoutGlobalScopes()->updateOrCreate(
                    ['tenant_id' => $tenant->id, 'slug' => $svc['slug']],
                    array_merge($svc, ['tenant_id' => $tenant->id])
                );
                if (! $firstService) {
                    $firstService = $model;
                }
            }
            $this->info('  [OK] 3 servicios migrados.');

            // 4. Horarios laborales (7 días)
            $schedules = [
                ['day_of_week' => 0, 'day_name' => 'Domingo', 'is_working_day' => false, 'open_time' => '09:00:00', 'close_time' => '17:00:00', 'slot_interval_minutes' => 30],
                ['day_of_week' => 1, 'day_name' => 'Lunes', 'is_working_day' => true, 'open_time' => '08:00:00', 'close_time' => '18:00:00', 'slot_interval_minutes' => 30],
                ['day_of_week' => 2, 'day_name' => 'Martes', 'is_working_day' => true, 'open_time' => '08:00:00', 'close_time' => '18:00:00', 'slot_interval_minutes' => 30],
                ['day_of_week' => 3, 'day_name' => 'Miércoles', 'is_working_day' => true, 'open_time' => '08:00:00', 'close_time' => '18:00:00', 'slot_interval_minutes' => 30],
                ['day_of_week' => 4, 'day_name' => 'Jueves', 'is_working_day' => true, 'open_time' => '08:00:00', 'close_time' => '18:00:00', 'slot_interval_minutes' => 30],
                ['day_of_week' => 5, 'day_name' => 'Viernes', 'is_working_day' => true, 'open_time' => '08:00:00', 'close_time' => '18:00:00', 'slot_interval_minutes' => 30],
                ['day_of_week' => 6, 'day_name' => 'Sábado', 'is_working_day' => true, 'open_time' => '08:00:00', 'close_time' => '18:00:00', 'slot_interval_minutes' => 30],
            ];

            foreach ($schedules as $sch) {
                WorkingSchedule::withoutGlobalScopes()->updateOrCreate(
                    ['tenant_id' => $tenant->id, 'day_of_week' => $sch['day_of_week']],
                    array_merge($sch, ['tenant_id' => $tenant->id])
                );
            }
            $this->info('  [OK] 7 horarios laborales migrados.');

            // 5. Bloqueo recurrente de horario (01:00 - 16:00)
            BlockedSlot::withoutGlobalScopes()->updateOrCreate(
                [
                    'tenant_id' => $tenant->id,
                    'title' => 'Horario no Disponible',
                    'is_recurring' => true,
                ],
                [
                    'tenant_id' => $tenant->id,
                    'title' => 'Horario no Disponible',
                    'blocked_date' => null,
                    'start_time' => '01:00',
                    'end_time' => '16:00',
                    'is_recurring' => true,
                    'reason' => null,
                ]
            );
            $this->info('  [OK] Bloqueo de horario recurrente (01:00 - 16:00) migrado.');

            // 6. Opcional: Cliente y cita de prueba
            if ($this->option('with-test-booking') && $firstService) {
                $customer = Customer::withoutGlobalScopes()->updateOrCreate(
                    ['tenant_id' => $tenant->id, 'phone' => '3106080402'],
                    [
                        'tenant_id' => $tenant->id,
                        'name' => 'Luis Fernando Cadena',
                        'phone' => '3106080402',
                        'registered_at' => '2026-12-26 00:00:00',
                        'is_legacy' => false,
                        'is_active' => true,
                    ]
                );

                Appointment::withoutGlobalScopes()->updateOrCreate(
                    ['appointment_number' => 'NT-261223-RJ4G'],
                    [
                        'tenant_id' => $tenant->id,
                        'service_id' => $firstService->id,
                        'customer_id' => $customer->id,
                        'client_name' => 'Luis Fernando Cadena',
                        'client_phone' => '3106080402',
                        'appointment_date' => '2026-12-26',
                        'start_time' => '17:00:00',
                        'end_time' => '19:00:00',
                        'status' => AppointmentStatus::CONFIRMED,
                        'payment_method' => PaymentMethod::CASH_AT_LOCATION,
                        'total_amount' => 35000,
                        'deposit_amount' => 0,
                        'deposit_paid' => false,
                        'balance_due' => 35000,
                    ]
                );

                $this->info('  [OK] Cliente y cita de prueba (NT-261223-RJ4G) migrados.');
            }
        });

        $this->newLine();
        $this->info('Migración de datos de NÍTIDO completada exitosamente.');

        return self::SUCCESS;
    }
}
