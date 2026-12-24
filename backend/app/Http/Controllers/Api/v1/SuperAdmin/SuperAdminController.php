<?php

namespace App\Http\Controllers\Api\v1\SuperAdmin;

use App\Enums\AppointmentStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Mail\AppointmentBookedAdminMail;
use App\Mail\AppointmentBookedClientMail;
use App\Mail\AppointmentPaymentConfirmedClientMail;
use App\Mail\AppointmentReminder24hClientMail;
use App\Models\Appointment;
use App\Models\ReminderJobRun;
use App\Models\ReminderJobRunLog;
use App\Models\Service;
use App\Models\SystemSetting;
use App\Models\Tenant;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class SuperAdminController extends Controller
{
    /**
     * Verificar que el usuario tenga rol SUPER_ADMIN.
     */
    protected function ensureSuperAdmin(Request $request): void
    {
        if ($request->user()->role !== UserRole::SUPER_ADMIN) {
            abort(403, 'Acceso denegado. Se requieren permisos de Super Administrador Nuvex.');
        }
    }

    /**
     * Analíticas globales de toda la plataforma Nuvex.
     */
    public function analytics(Request $request): JsonResponse
    {
        $this->ensureSuperAdmin($request);

        $tenantsCount = Tenant::count();
        $activeTenantsCount = Tenant::where('is_active', true)->count();
        $usersCount = User::count();
        $totalAppointments = Appointment::withoutGlobalScopes()->count();
        $confirmedAppointmentsCount = Appointment::withoutGlobalScopes()
            ->whereIn('status', [AppointmentStatus::CONFIRMED, AppointmentStatus::COMPLETED])
            ->count();

        $totalDeposits = (float) Appointment::withoutGlobalScopes()
            ->whereIn('status', [AppointmentStatus::CONFIRMED, AppointmentStatus::COMPLETED])
            ->sum('deposit_paid');

        $totalRevenue = (float) Appointment::withoutGlobalScopes()
            ->whereNotIn('status', [AppointmentStatus::CANCELLED])
            ->sum('total_amount');

        $totalServices = Service::withoutGlobalScopes()->count();

        // Estado de Infraestructura & Conectividad
        $dbConnected = true;
        try {
            \Illuminate\Support\Facades\DB::connection()->getPdo();
        } catch (\Throwable $e) {
            $dbConnected = false;
        }

        $activeGateway = config('whatsapp.driver', 'meta_cloud');
        $serverTime = Carbon::now('America/Bogota')->locale('es')->isoFormat('D [de] MMMM Y, h:mm A');

        // Directorio de Salones destacados con conteo de citas
        $topTenants = Tenant::withCount([
            'appointments' => fn ($q) => $q->withoutGlobalScopes()
        ])->latest('id')->take(4)->get();

        // Feed global de las últimas citas de toda la red
        $recentAppointments = Appointment::withoutGlobalScopes()
            ->with(['service:id,name', 'tenant:id,name,slug,city,primary_color'])
            ->latest('id')
            ->take(6)
            ->get()
            ->map(function ($apt) {
                return [
                    'id' => $apt->id,
                    'appointment_number' => $apt->appointment_number,
                    'client_name' => $apt->client_name,
                    'client_phone' => $apt->client_phone,
                    'appointment_date' => $apt->appointment_date,
                    'start_time' => $apt->start_time,
                    'status' => $apt->status instanceof \BackedEnum ? $apt->status->value : (string) $apt->status,
                    'status_label' => method_exists($apt->status, 'label') ? $apt->status->label() : (string) $apt->status,
                    'deposit_paid' => (float) $apt->deposit_paid,
                    'total_amount' => (float) $apt->total_amount,
                    'balance_due' => (float) $apt->balance_due,
                    'payment_method' => $apt->payment_method instanceof \BackedEnum ? $apt->payment_method->value : (string) $apt->payment_method,
                    'service' => $apt->service,
                    'tenant' => $apt->tenant,
                ];
            });

        return response()->json([
            'success' => true,
            'data' => [
                'tenants_count' => $tenantsCount,
                'active_tenants_count' => $activeTenantsCount,
                'users_count' => $usersCount,
                'total_appointments' => $totalAppointments,
                'confirmed_appointments_count' => $confirmedAppointmentsCount,
                'total_deposits' => $totalDeposits,
                'total_revenue' => $totalRevenue,
                'total_services' => $totalServices,
                'infrastructure' => [
                    'db_connected' => $dbConnected,
                    'whatsapp_gateway' => $activeGateway,
                    'server_time' => $serverTime,
                    'environment' => app()->environment(),
                ],
                'top_tenants' => $topTenants,
                'recent_appointments' => $recentAppointments,
            ],
        ]);
    }

    /**
     * Listado de todos los salones / tenants registrados.
     */
    public function tenants(Request $request): JsonResponse
    {
        $this->ensureSuperAdmin($request);

        $tenants = Tenant::withCount([
            'appointments' => fn ($q) => $q->withoutGlobalScopes(),
            'users'
        ])->orderBy('created_at', 'desc')->get();

        return response()->json([
            'success' => true,
            'data' => $tenants,
        ]);
    }

    /**
     * Detalle de un salón / tenant específico.
     */
    public function showTenant(Request $request, int $id): JsonResponse
    {
        $this->ensureSuperAdmin($request);

        $tenant = Tenant::withCount([
            'appointments' => fn ($q) => $q->withoutGlobalScopes(),
            'users'
        ])->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $tenant,
        ]);
    }

    /**
     * Crear un nuevo salón / tenant.
     */
    public function createTenant(Request $request): JsonResponse
    {
        $this->ensureSuperAdmin($request);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'short_name' => 'nullable|string|max:100',
            'business_type' => 'nullable|string|max:100',
            'slug' => 'nullable|string|max:100|unique:tenants,slug',
            'domain' => 'nullable|string|max:255',
            'logo_path' => 'nullable|string|max:255',
            'primary_color' => 'nullable|string|max:20',
            'phone' => 'nullable|string|max:50',
            'whatsapp_number' => 'nullable|string|max:50',
            'email' => 'nullable|email|max:255',
            'city' => 'nullable|string|max:100',
            'address' => 'nullable|string|max:255',
            'schedule_summary' => 'nullable|string|max:255',
            'specialties' => 'nullable|string|max:255',
            'nequi_phone' => 'nullable|string|max:50',
            'nequi_account_holder' => 'nullable|string|max:255',
            'nequi_account_type' => 'nullable|string|max:50',
            'bold_api_key' => 'nullable|string|max:255',
            'bold_secret_key' => 'nullable|string|max:255',
            'whatsapp_driver' => 'nullable|string|in:meta,evolution,log',
            'meta_phone_number_id' => 'nullable|string|max:100',
            'meta_waba_id' => 'nullable|string|max:100',
            'meta_verify_token' => 'nullable|string|max:150',
            'meta_access_token' => 'nullable|string',
            'plan_name' => 'nullable|string|max:100',
            'subscription_status' => 'nullable|string|max:50',
            'max_appointments_per_month' => 'nullable|integer|min:1',
            'max_concurrent_slots' => 'nullable|integer|min:1|max:50',
            'max_daily_capacity' => 'nullable|integer|min:1|max:200',
            'require_deposit' => 'nullable|boolean',
            'is_active' => 'nullable|boolean',
        ]);

        $slug = ! empty($validated['slug']) ? Str::slug($validated['slug']) : Str::slug($validated['name']);
        $originalSlug = $slug;
        $counter = 1;
        while (Tenant::where('slug', $slug)->exists()) {
            $slug = "{$originalSlug}-{$counter}";
            $counter++;
        }

        $tenant = Tenant::create([
            'name' => trim($validated['name']),
            'short_name' => $validated['short_name'] ?? null,
            'business_type' => $validated['business_type'] ?? 'LAVADO DE CASCOS',
            'slug' => $slug,
            'domain' => $validated['domain'] ?? null,
            'logo_path' => $validated['logo_path'] ?? null,
            'primary_color' => $validated['primary_color'] ?? '#0284c7',
            'phone' => $validated['phone'] ?? null,
            'whatsapp_number' => $validated['whatsapp_number'] ?? ($validated['phone'] ?? null),
            'email' => ! empty($validated['email']) ? trim($validated['email']) : null,
            'city' => $validated['city'] ?? 'Bogotá',
            'address' => $validated['address'] ?? null,
            'schedule_summary' => $validated['schedule_summary'] ?? 'Lunes a Sábado 8:00 AM - 6:00 PM',
            'specialties' => $validated['specialties'] ?? null,
            'nequi_phone' => $validated['nequi_phone'] ?? null,
            'nequi_account_holder' => $validated['nequi_account_holder'] ?? null,
            'nequi_account_type' => $validated['nequi_account_type'] ?? 'Personal',
            'bold_api_key' => $validated['bold_api_key'] ?? null,
            'bold_secret_key' => $validated['bold_secret_key'] ?? null,
            'whatsapp_driver' => $validated['whatsapp_driver'] ?? null,
            'meta_phone_number_id' => $validated['meta_phone_number_id'] ?? null,
            'meta_waba_id' => $validated['meta_waba_id'] ?? null,
            'meta_verify_token' => $validated['meta_verify_token'] ?? null,
            'meta_access_token' => $validated['meta_access_token'] ?? null,
            'plan_name' => $validated['plan_name'] ?? 'Pro Salon',
            'subscription_status' => $validated['subscription_status'] ?? 'active',
            'max_appointments_per_month' => $validated['max_appointments_per_month'] ?? 500,
            'max_concurrent_slots' => $validated['max_concurrent_slots'] ?? 3,
            'max_daily_capacity' => array_key_exists('max_daily_capacity', $validated) ? $validated['max_daily_capacity'] : 12,
            'require_deposit' => $validated['require_deposit'] ?? false,
            'is_active' => $validated['is_active'] ?? true,
        ]);

        $tenant->loadCount([
            'appointments' => fn ($q) => $q->withoutGlobalScopes(),
            'users'
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Centro creado exitosamente.',
            'data' => $tenant,
        ], 201);
    }

    /**
     * Actualizar datos de un centro / tenant.
     */
    public function updateTenant(Request $request, int $id): JsonResponse
    {
        $this->ensureSuperAdmin($request);
        $tenant = Tenant::findOrFail($id);

        $validated = $request->validate([
            'name' => 'nullable|string|max:255',
            'short_name' => 'nullable|string|max:100',
            'business_type' => 'nullable|string|max:100',
            'slug' => "nullable|string|max:100|unique:tenants,slug,{$id}",
            'domain' => 'nullable|string|max:255',
            'logo_path' => 'nullable|string|max:255',
            'primary_color' => 'nullable|string|max:20',
            'phone' => 'nullable|string|max:50',
            'whatsapp_number' => 'nullable|string|max:50',
            'email' => 'nullable|email|max:255',
            'city' => 'nullable|string|max:100',
            'address' => 'nullable|string|max:255',
            'schedule_summary' => 'nullable|string|max:255',
            'specialties' => 'nullable|string|max:255',
            'nequi_phone' => 'nullable|string|max:50',
            'nequi_account_holder' => 'nullable|string|max:255',
            'nequi_account_type' => 'nullable|string|max:50',
            'bold_api_key' => 'nullable|string|max:255',
            'bold_secret_key' => 'nullable|string|max:255',
            'whatsapp_driver' => 'nullable|string|in:meta,evolution,log',
            'meta_phone_number_id' => 'nullable|string|max:100',
            'meta_waba_id' => 'nullable|string|max:100',
            'meta_verify_token' => 'nullable|string|max:150',
            'meta_access_token' => 'nullable|string',
            'plan_name' => 'nullable|string|max:100',
            'subscription_status' => 'nullable|string|max:50',
            'max_appointments_per_month' => 'nullable|integer|min:1',
            'max_concurrent_slots' => 'nullable|integer|min:1|max:50',
            'max_daily_capacity' => 'nullable|integer|min:1|max:200',
            'require_deposit' => 'nullable|boolean',
            'is_active' => 'nullable|boolean',
        ]);

        if (array_key_exists('email', $validated)) {
            $email = ! empty($validated['email']) ? trim($validated['email']) : null;
            if ($email === 'contacto@labellenailsbog.com') {
                $email = null;
            }
            $tenant->email = $email;
            unset($validated['email']);
        }

        if (array_key_exists('slug', $validated) && ! empty($validated['slug'])) {
            $validated['slug'] = Str::slug($validated['slug']);
        }

        foreach ($validated as $key => $value) {
            $tenant->{$key} = $value;
        }
        $tenant->save();

        $tenant->loadCount([
            'appointments' => fn ($q) => $q->withoutGlobalScopes(),
            'users'
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Salón actualizado exitosamente.',
            'data' => $tenant,
        ]);
    }

    /**
     * Listado de usuarios de plataforma.
     */
    public function users(Request $request): JsonResponse
    {
        $this->ensureSuperAdmin($request);

        $users = User::with('tenant:id,name,slug')->orderBy('created_at', 'desc')->get();

        return response()->json([
            'success' => true,
            'data' => $users->map(function ($u) {
                return [
                    'id' => $u->id,
                    'name' => $u->name,
                    'email' => $u->email,
                    'role' => $u->role->value,
                    'role_label' => $u->role->label(),
                    'phone' => $u->phone,
                    'is_active' => (bool) $u->is_active,
                    'tenant' => $u->tenant,
                    'created_at' => $u->created_at?->toIso8601String(),
                ];
            }),
        ]);
    }

    /**
     * Crear un usuario administrativo.
     */
    public function createUser(Request $request): JsonResponse
    {
        $this->ensureSuperAdmin($request);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            'password' => 'required|string|min:8',
            'role' => 'required|string|in:SUPER_ADMIN,ADMIN,CLIENT',
            'tenant_id' => 'nullable|integer|exists:tenants,id',
            'phone' => 'nullable|string|max:50',
            'is_active' => 'nullable|boolean',
        ]);

        $user = User::create([
            'name' => trim($validated['name']),
            'email' => trim($validated['email']),
            'password' => Hash::make($validated['password']),
            'role' => UserRole::from($validated['role']),
            'tenant_id' => $validated['tenant_id'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'is_active' => $validated['is_active'] ?? true,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Usuario creado exitosamente.',
            'data' => $user,
        ], 201);
    }

    /**
     * Actualizar usuario.
     */
    public function updateUser(Request $request, int $id): JsonResponse
    {
        $this->ensureSuperAdmin($request);
        $user = User::findOrFail($id);

        $validated = $request->validate([
            'name' => 'nullable|string|max:255',
            'email' => "nullable|email|unique:users,email,{$id}",
            'password' => 'nullable|string|min:8',
            'role' => 'nullable|string|in:SUPER_ADMIN,ADMIN,CLIENT',
            'tenant_id' => 'nullable|integer|exists:tenants,id',
            'phone' => 'nullable|string|max:50',
            'is_active' => 'nullable|boolean',
        ]);

        if (! empty($validated['name'])) $user->name = trim($validated['name']);
        if (! empty($validated['email'])) $user->email = trim($validated['email']);
        if (! empty($validated['password'])) $user->password = Hash::make($validated['password']);
        if (! empty($validated['role'])) $user->role = UserRole::from($validated['role']);
        if (array_key_exists('tenant_id', $validated)) $user->tenant_id = $validated['tenant_id'];
        if (array_key_exists('phone', $validated)) $user->phone = $validated['phone'];
        if (isset($validated['is_active'])) $user->is_active = (bool) $validated['is_active'];

        $user->save();

        return response()->json([
            'success' => true,
            'message' => 'Usuario actualizado correctamente.',
            'data' => $user,
        ]);
    }

    /**
     * Eliminar usuario.
     */
    public function deleteUser(Request $request, int $id): JsonResponse
    {
        $this->ensureSuperAdmin($request);
        $user = User::findOrFail($id);

        if ($user->id === $request->user()->id) {
            return response()->json(['success' => false, 'message' => 'No puedes eliminar tu propia cuenta.'], 422);
        }

        $user->delete();

        return response()->json([
            'success' => true,
            'message' => 'Usuario eliminado correctamente.',
        ]);
    }

    /**
     * Obtener configuración actual del programador de recordatorios.
     */
    public function getReminderSettings(Request $request): JsonResponse
    {
        $this->ensureSuperAdmin($request);

        $reminderTime = SystemSetting::get('appointment_reminder_time', '10:00');
        $rawEnabled = SystemSetting::get('appointment_reminder_enabled', '1');
        $isEnabled = filter_var($rawEnabled, FILTER_VALIDATE_BOOLEAN);
        $timezone = 'America/Bogota';
        $now = Carbon::now($timezone);

        $tomorrowStr = Carbon::tomorrow($timezone)->toDateString();

        $pendingTomorrowCount = Appointment::withoutGlobalScopes()
            ->whereIn('status', \App\Console\Commands\SendAppointmentRemindersCommand::ELIGIBLE_STATUSES)
            ->whereDate('appointment_date', $tomorrowStr)
            ->whereNull('reminder_24h_sent_at')
            ->count();

        $totalTomorrowCount = Appointment::withoutGlobalScopes()
            ->whereIn('status', \App\Console\Commands\SendAppointmentRemindersCommand::ELIGIBLE_STATUSES)
            ->whereDate('appointment_date', $tomorrowStr)
            ->count();

        // Cálculo de siguiente día hábil (Ley Emiliani para fines de semana y festivos)
        $holidayService = app(\App\Services\ColombianHolidayService::class);
        $nextBusinessDay = $holidayService->getNextBusinessDay($now);
        $nextBusinessDayStr = $nextBusinessDay->toDateString();

        $nextMonday = $now->copy()->next(Carbon::MONDAY);
        $isMondayHoliday = $holidayService->isHoliday($nextMonday);
        $holidayName = $isMondayHoliday ? $holidayService->getHolidayName($nextMonday) : null;

        $pendingNextBusinessDayCount = Appointment::withoutGlobalScopes()
            ->whereIn('status', \App\Console\Commands\SendAppointmentRemindersCommand::ELIGIBLE_STATUSES)
            ->whereDate('appointment_date', $nextBusinessDayStr)
            ->whereNull('reminder_24h_sent_at')
            ->count();

        $totalNextBusinessDayCount = Appointment::withoutGlobalScopes()
            ->whereIn('status', \App\Console\Commands\SendAppointmentRemindersCommand::ELIGIBLE_STATUSES)
            ->whereDate('appointment_date', $nextBusinessDayStr)
            ->count();

        $recentReminders = Appointment::withoutGlobalScopes()
            ->with(['tenant:id,name', 'service:id,name'])
            ->whereNotNull('reminder_24h_sent_at')
            ->latest('reminder_24h_sent_at')
            ->limit(10)
            ->get()
            ->map(function (Appointment $apt) {
                return [
                    'id' => $apt->id,
                    'appointment_number' => $apt->appointment_number,
                    'client_name' => $apt->client_name,
                    'client_phone' => $apt->client_phone,
                    'appointment_date' => $apt->appointment_date ? $apt->appointment_date->toDateString() : '',
                    'start_time' => (string) $apt->start_time,
                    'reminder_24h_sent_at' => $apt->reminder_24h_sent_at ? $apt->reminder_24h_sent_at->toDateTimeString() : null,
                    'attendance_confirmed_at' => $apt->attendance_confirmed_at ? $apt->attendance_confirmed_at->toDateTimeString() : null,
                    'reminder_whatsapp_status' => $apt->effective_reminder_whats_app_status,
                    'reminder_whatsapp_error' => $apt->reminder_whatsapp_error,
                    'tenant' => $apt->tenant ? ['id' => $apt->tenant->id, 'name' => $apt->tenant->name] : null,
                    'service' => $apt->service ? ['id' => $apt->service->id, 'name' => $apt->service->name] : null,
                ];
            });

        $dbMailEnabled = SystemSetting::get('mail_notifications_enabled');
        $mailNotificationsEnabled = $dbMailEnabled !== null
            ? filter_var($dbMailEnabled, FILTER_VALIDATE_BOOLEAN)
            : (bool) config('mail.notifications_enabled', false);

        return response()->json([
            'success' => true,
            'data' => [
                'reminder_time' => $reminderTime,
                'is_enabled' => $isEnabled,
                'mail_notifications_enabled' => $mailNotificationsEnabled,
                'timezone' => $timezone,
                'pending_tomorrow_count' => $pendingTomorrowCount,
                'total_tomorrow_count' => $totalTomorrowCount,
                'next_business_day_info' => [
                    'date' => $nextBusinessDayStr,
                    'day_name' => $nextBusinessDay->locale('es')->isoFormat('dddd D [de] MMMM'),
                    'is_monday_holiday' => $isMondayHoliday,
                    'holiday_name' => $holidayName,
                    'pending_count' => $pendingNextBusinessDayCount,
                    'total_count' => $totalNextBusinessDayCount,
                ],
                'schedules' => [
                    [
                        'name' => 'Lunes a Viernes',
                        'command' => 'appointments:send-reminders --target=tomorrow',
                        'frequency' => 'Lunes, Martes, Miércoles, Jueves, Viernes a las ' . $reminderTime,
                        'scope' => 'Citas del día siguiente (Martes a Sábado)',
                        'type' => 'weekday',
                    ],
                    [
                        'name' => 'Solo Sábados',
                        'command' => 'appointments:send-reminders --target=next-business-day',
                        'frequency' => 'Sábados a las ' . $reminderTime,
                        'scope' => 'Citas del siguiente día hábil (Lunes o Martes si es festivo)',
                        'type' => 'saturday',
                    ],
                ],
                'recent_reminders' => $recentReminders,
            ],
        ]);
    }

    /**
     * Guardar nueva hora y estado de los recordatorios y canal de email.
     */
    public function updateReminderSettings(Request $request): JsonResponse
    {
        $this->ensureSuperAdmin($request);

        $validated = $request->validate([
            'reminder_time' => ['required', 'regex:/^(?:[01]\d|2[0-3]):[0-5]\d$/'],
            'is_enabled' => ['required', 'boolean'],
            'mail_notifications_enabled' => ['nullable', 'boolean'],
        ], [
            'reminder_time.required' => 'Debes ingresar una hora de ejecución.',
            'reminder_time.regex' => 'El formato debe ser HH:mm (por ejemplo 10:00 o 08:30).',
        ]);

        SystemSetting::set('appointment_reminder_time', $validated['reminder_time'], 'Hora diaria de recordatorios', 'scheduler');
        SystemSetting::set('appointment_reminder_enabled', $validated['is_enabled'] ? '1' : '0', 'Estado del cron de recordatorios', 'scheduler');

        if (array_key_exists('mail_notifications_enabled', $validated)) {
            SystemSetting::set('mail_notifications_enabled', $validated['mail_notifications_enabled'] ? '1' : '0', 'Notificaciones transaccionales por email', 'mail');
        }

        $mailEnabled = array_key_exists('mail_notifications_enabled', $validated)
            ? (bool) $validated['mail_notifications_enabled']
            : (bool) config('mail.notifications_enabled', false);

        return response()->json([
            'success' => true,
            'message' => "Configuración actualizada. Recordatorios a las {$validated['reminder_time']} (Hora Colombia).",
            'data' => [
                'reminder_time' => $validated['reminder_time'],
                'is_enabled' => (bool) $validated['is_enabled'],
                'mail_notifications_enabled' => $mailEnabled,
            ],
        ]);
    }

    /**
     * Disparar ejecución manual de recordatorios bajo demanda.
     */
    public function triggerManualReminders(Request $request): JsonResponse
    {
        $this->ensureSuperAdmin($request);

        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'force' => ['nullable', 'boolean'],
        ]);

        $timezone = 'America/Bogota';
        $targetDate = !empty($validated['date']) ? $validated['date'] : Carbon::tomorrow($timezone)->toDateString();
        $force = !empty($validated['force']);

        try {
            $params = [
                '--date' => $targetDate,
                '--source' => 'manual',
            ];

            if ($request->user()?->id) {
                $params['--triggered-by'] = (string) ((int) $request->user()->id);
            }

            if ($force) {
                $params['--force'] = true;
            }

            Artisan::call('appointments:send-reminders', $params);
            $output = Artisan::output();

            return response()->json([
                'success' => true,
                'message' => "Ejecución completada para la fecha {$targetDate}.",
                'output' => $output,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al ejecutar recordatorios: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Listar historial paginado de ejecuciones del job de recordatorios.
     */
    public function getReminderJobRuns(Request $request): JsonResponse
    {
        $this->ensureSuperAdmin($request);

        $perPage = max(1, min(50, (int) $request->query('per_page', 10)));
        $page = max(1, (int) $request->query('page', 1));
        $sourceFilter = trim((string) $request->query('source', ''));

        if (!Schema::hasTable('reminder_job_runs')) {
            return response()->json([
                'success' => true,
                'data' => [],
                'meta' => [
                    'current_page' => 1,
                    'last_page' => 1,
                    'per_page' => $perPage,
                    'total' => 0,
                    'from' => null,
                    'to' => null,
                ],
            ]);
        }

        $query = ReminderJobRun::query()
            ->with(['triggeredBy:id,name,email'])
            ->withCount('logs')
            ->orderByDesc('started_at')
            ->orderByDesc('id');

        if (in_array($sourceFilter, ['cron', 'manual', 'cli'], true)) {
            $query->where('trigger_source', $sourceFilter);
        }

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);

        $items = collect($paginator->items())
            ->map(fn (ReminderJobRun $run) => $this->formatReminderJobRun($run))
            ->values();

        return response()->json([
            'success' => true,
            'data' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ]);
    }

    /**
     * Listar notificaciones paginadas enviadas durante una ejecución específica del job.
     */
    public function getReminderJobRunNotifications(Request $request, int $runId): JsonResponse
    {
        $this->ensureSuperAdmin($request);

        $runId = (int) $runId;
        $perPage = max(1, min(50, (int) $request->query('per_page', 10)));
        $page = max(1, (int) $request->query('page', 1));

        if (!Schema::hasTable('reminder_job_runs') || !Schema::hasTable('reminder_job_run_logs')) {
            return response()->json([
                'success' => false,
                'message' => 'Historial de ejecuciones aún no disponible.',
            ], 404);
        }

        $run = ReminderJobRun::query()
            ->with(['triggeredBy:id,name,email'])
            ->withCount('logs')
            ->find($runId);

        if (!$run) {
            return response()->json([
                'success' => false,
                'message' => 'Ejecución del job no encontrada.',
            ], 404);
        }

        $paginator = ReminderJobRunLog::query()
            ->where('reminder_job_run_id', $run->id)
            ->with([
                'appointment' => function ($q) {
                    $q->withoutGlobalScopes()->select([
                        'id',
                        'attendance_confirmed_at',
                        'reminder_whatsapp_status',
                        'reminder_whatsapp_error',
                    ]);
                },
            ])
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);

        $tz = config('app.timezone', 'America/Bogota');

        $items = collect($paginator->items())
            ->map(function (ReminderJobRunLog $log) use ($tz) {
                $confirmedAt = $log->appointment?->attendance_confirmed_at;
                $effectiveWhatsappStatus = $confirmedAt ? 'confirmed' : $log->whatsapp_status;

                return [
                    'id' => $log->id,
                    'appointment_id' => $log->appointment_id,
                    'appointment_number' => $log->appointment_number,
                    'client_name' => $log->client_name,
                    'client_phone' => $log->client_phone,
                    'client_email' => $log->client_email,
                    'service_name' => $log->service_name,
                    'tenant_name' => $log->tenant_name,
                    'appointment_date' => $log->appointment_date ? $log->appointment_date->toDateString() : '',
                    'start_time' => (string) ($log->start_time ?? ''),
                    'whatsapp_status' => $effectiveWhatsappStatus,
                    'raw_whatsapp_status' => $log->whatsapp_status,
                    'whatsapp_error' => $log->whatsapp_error,
                    'whatsapp_message_id' => $log->whatsapp_message_id ?? null,
                    'whatsapp_delivered_at' => $log->whatsapp_delivered_at
                        ? $log->whatsapp_delivered_at->copy()->setTimezone($tz)->toDateTimeString()
                        : null,
                    'mail_sent' => (bool) $log->mail_sent,
                    'notified_at' => $log->notified_at ? $log->notified_at->copy()->setTimezone($tz)->toDateTimeString() : null,
                    'attendance_confirmed_at' => $confirmedAt ? $confirmedAt->copy()->setTimezone($tz)->toDateTimeString() : null,
                ];
            })
            ->values();

        return response()->json([
            'success' => true,
            'run' => $this->formatReminderJobRun($run),
            'data' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ]);
    }

    /**
     * Reenvía manualmente el recordatorio 24h de un registro específico del historial del job.
     */
    public function resendReminderLog(Request $request, int $logId): JsonResponse
    {
        if ($resp = $this->ensureSuperAdmin($request)) {
            return $resp;
        }

        if (!Schema::hasTable('reminder_job_run_logs')) {
            return response()->json(['success' => false, 'message' => 'Tabla de logs no disponible.'], 404);
        }

        $log = ReminderJobRunLog::find($logId);
        if (!$log || !$log->appointment_id) {
            return response()->json(['success' => false, 'message' => 'Registro de notificación no encontrado.'], 404);
        }

        $appointment = Appointment::withoutGlobalScopes()
            ->with(['tenant', 'service', 'customer'])
            ->find($log->appointment_id);

        if (!$appointment) {
            return response()->json(['success' => false, 'message' => 'Cita asociada no encontrada.'], 404);
        }

        $whatsAppService = app(\App\Services\WhatsAppNotificationService::class);
        $sent = $whatsAppService->sendReminder24h($appointment, persistTracking: true);
        $wamid = $whatsAppService->getLastDispatchMessageId();
        $error = $whatsAppService->getLastDispatchError();

        $updatePayload = [
            'whatsapp_status' => $sent ? 'sent' : 'failed',
            'whatsapp_error' => $sent ? null : mb_substr($error ?: 'Fallo al reenviar recordatorio por WhatsApp', 0, 250),
            'notified_at' => $sent ? now() : $log->notified_at,
        ];
        if (Schema::hasColumn('reminder_job_run_logs', 'whatsapp_message_id') && $sent) {
            $updatePayload['whatsapp_message_id'] = $wamid;
            $updatePayload['whatsapp_delivered_at'] = null;
        }
        $log->update($updatePayload);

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

        if (!$sent) {
            return response()->json([
                'success' => false,
                'message' => $error ?: 'No se pudo reenviar el recordatorio por WhatsApp.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => "Recordatorio reenviado a {$appointment->client_name}" . ($wamid ? " (wamid: {$wamid})." : '.'),
            'whatsapp_message_id' => $wamid,
        ]);
    }

    /**
     * Formatear una ejecución del job de recordatorios para la API.
     */
    protected function formatReminderJobRun(ReminderJobRun $run): array
    {
        $tz = config('app.timezone', 'America/Bogota');

        return [
            'id' => $run->id,
            'trigger_source' => $run->trigger_source,
            'target_mode' => $run->target_mode,
            'target_date' => $run->target_date ? $run->target_date->toDateString() : null,
            'criterion' => $run->criterion,
            'forced' => (bool) $run->forced,
            'status' => $run->status,
            'total_found' => (int) $run->total_found,
            'sent_count' => (int) $run->sent_count,
            'failed_count' => (int) $run->failed_count,
            'skipped_count' => (int) $run->skipped_count,
            'notifications_count' => (int) ($run->logs_count ?? $run->total_found),
            'output_summary' => $run->output_summary,
            'error_message' => $run->error_message,
            'started_at' => $run->started_at ? $run->started_at->copy()->setTimezone($tz)->toDateTimeString() : null,
            'finished_at' => $run->finished_at ? $run->finished_at->copy()->setTimezone($tz)->toDateTimeString() : null,
            'duration_ms' => $run->duration_ms !== null ? (int) $run->duration_ms : null,
            'triggered_by' => $run->triggeredBy ? [
                'id' => $run->triggeredBy->id,
                'name' => $run->triggeredBy->name,
                'email' => $run->triggeredBy->email,
            ] : null,
        ];
    }

    /**
     * Catálogo de plantillas de correo y estado SMTP.
     */
    public function getEmailTemplates(Request $request): JsonResponse
    {
        $this->ensureSuperAdmin($request);

        $templatesCatalog = [
            'reminder-24h' => [
                'id' => 'reminder-24h',
                'title' => 'Recordatorio 24 Horas Antes',
                'badge' => 'CRON DIARIO 24H',
                'badge_color' => 'amber',
                'recipient' => 'Clienta que agendó',
                'trigger' => 'Ejecutado por el cron diario (appointments:send-reminders) 24h antes de la cita.',
                'subject_example' => '⏰ Recordatorio: Tu cita es mañana a las 08:00 en {Salón} — Confirma tu asistencia',
                'description' => 'Notifica a la clienta el día previo a su cita. Cuenta con una caja destacada con el horario exacto, saldo pendiente a pagar en local y un botón directo a WhatsApp de la dueña con mensaje precargado para confirmar asistencia en 1 clic.',
                'variables' => [
                    '$appointment' => 'Cita (código, fecha, hora, saldo restante, clienta)',
                    '$tenant' => 'Datos del salón (nombre comercial, dirección física, WhatsApp)',
                    '$service' => 'Servicio a realizar (nombre, duración, precio total)',
                    '$ownerName' => 'Nombre de la dueña o especialista del salón',
                    '$confirmWhatsappUrl' => 'Enlace prearmado para confirmación directa por WhatsApp',
                    '$voucherUrl' => 'Enlace directo a los detalles y resumen en línea de la cita',
                ],
            ],
            'booked-admin' => [
                'id' => 'booked-admin',
                'title' => 'Nueva Cita Agendada (Dueña / Admin)',
                'badge' => 'INSTANTÁNEO',
                'badge_color' => 'teal',
                'recipient' => 'Dueña / Administradora del salón',
                'trigger' => 'Inmediato cuando cualquier clienta completa una reserva en el portal web.',
                'subject_example' => '🔔 Nueva Cita Agendada: {Clienta} — {Servicio}',
                'description' => 'Avisa al equipo del salón de una nueva solicitud de servicio. Incluye datos completos de la clienta, notas, servicio, hora, anticipo y un botón directo para abrir WhatsApp con la clienta o gestionar la cita en el panel.',
                'variables' => [
                    '$appointment' => 'Datos completos de la reserva y clienta',
                    '$tenant' => 'Salón asociado',
                    '$service' => 'Servicio contratado',
                    '$adminPanelUrl' => 'Enlace al panel de administración para gestionar la cita',
                    '$clientWhatsappUrl' => 'Enlace rápido para abrir WhatsApp con la clienta',
                ],
            ],
            'booked-client' => [
                'id' => 'booked-client',
                'title' => 'Reserva Recibida (Clienta)',
                'badge' => 'INSTANTÁNEO',
                'badge_color' => 'blue',
                'recipient' => 'Clienta que agendó',
                'trigger' => 'Inmediato al completar el formulario de agendamiento y registrar el comprobante.',
                'subject_example' => '✨ Reserva Recibida: {Servicio} en {Salón} — Cita #{Código}',
                'description' => 'Comprobante digital para la clienta confirmando que la solicitud de turno fue recibida y está en proceso de verificación. Contiene resumen de la cita e instrucciones para consultar su estado en vivo.',
                'variables' => [
                    '$appointment' => 'Cita creada con código único de reserva (#PA-...)',
                    '$tenant' => 'Datos y dirección física del salón',
                    '$service' => 'Tratamiento agendado',
                    '$voucherUrl' => 'Enlace público para consultar el comprobante en vivo',
                    '$whatsappUrl' => 'Enlace de WhatsApp para dudas con el negocio',
                ],
            ],
            'payment-confirmed' => [
                'id' => 'payment-confirmed',
                'title' => 'Pago Validado & Cita Confirmada (Clienta)',
                'badge' => 'APROBACIÓN VIP',
                'badge_color' => 'emerald',
                'recipient' => 'Clienta',
                'trigger' => 'Al verificar el comprobante Nequi en el panel administrativo o confirmación automática de Bold.',
                'subject_example' => '🎉 ¡Pago verificado y cita confirmada! — {Servicio} en {Salón}',
                'description' => 'Notifica a la clienta que su anticipo fue aprobado y su turno está 100% garantizado en la agenda. Incluye botón para descargar archivo de calendario (.ics para Google / Apple Calendar) y ubicación física.',
                'variables' => [
                    '$appointment' => 'Cita en estado Confirmada con verificación registrada',
                    '$tenant' => 'Ubicación y contacto de la empresa',
                    '$service' => 'Servicio confirmado',
                    '$voucherUrl' => 'Comprobante oficial',
                    '$calendarIcsUrl' => 'Descarga directa de archivo .ics para el calendario de la clienta',
                ],
            ],
        ];

        $mailer = config('mail.default', 'smtp');
        $host = config('mail.mailers.smtp.host', 'smtp.gmail.com');
        $port = config('mail.mailers.smtp.port', 587);
        $encryption = config('mail.mailers.smtp.encryption', 'tls');
        $username = config('mail.mailers.smtp.username');
        $fromAddress = config('mail.from.address', 'notificaciones@nuvex-tecnologia.com');
        $isConfigured = ! empty($username) && ! empty(config('mail.mailers.smtp.password'));

        $smtpStatus = [
            'mailer' => $mailer,
            'host' => $host,
            'port' => $port,
            'encryption' => $encryption,
            'from_address' => $fromAddress,
            'username' => $username,
            'is_configured' => $isConfigured,
        ];

        $recentAppointments = Appointment::withoutGlobalScopes()
            ->with(['service', 'tenant'])
            ->latest('id')
            ->limit(10)
            ->get()
            ->map(fn (Appointment $apt) => [
                'id' => $apt->id,
                'appointment_number' => $apt->appointment_number,
                'client_name' => $apt->client_name,
                'service_name' => $apt->service?->name,
                'tenant_name' => $apt->tenant?->name,
                'label' => "#{$apt->appointment_number} — {$apt->client_name} ({$apt->service?->name})",
            ]);

        return response()->json([
            'success' => true,
            'data' => [
                'templates' => array_values($templatesCatalog),
                'smtp' => $smtpStatus,
                'recent_appointments' => $recentAppointments,
            ],
        ]);
    }

    /**
     * Previsualizar HTML renderizado de una plantilla de correo específica.
     */
    public function previewEmailTemplate(Request $request, string $key): JsonResponse
    {
        $this->ensureSuperAdmin($request);

        $mailablesMap = [
            'reminder-24h' => AppointmentReminder24hClientMail::class,
            'booked-admin' => AppointmentBookedAdminMail::class,
            'booked-client' => AppointmentBookedClientMail::class,
            'payment-confirmed' => AppointmentPaymentConfirmedClientMail::class,
        ];

        if (! array_key_exists($key, $mailablesMap)) {
            return response()->json(['success' => false, 'message' => "Plantilla '{$key}' no encontrada."], 404);
        }

        $appointmentId = $request->query('appointment_id');
        $appointment = null;
        if ($appointmentId) {
            $appointment = Appointment::withoutGlobalScopes()->with(['tenant', 'service'])->find($appointmentId);
        }
        if (! $appointment) {
            $appointment = Appointment::withoutGlobalScopes()->with(['tenant', 'service'])->latest('id')->first();
        }

        if (! $appointment) {
            $tenant = Tenant::first() ?? new Tenant([
                'name' => 'La Belle Nails Bogotá',
                'short_name' => 'Paola Aguilera',
                'business_type' => 'ESTUDIO DE BELLEZA',
                'slug' => 'pao-aguilera',
                'whatsapp_number' => '3103248385',
                'address' => 'Carrera 15 # 93-75, Chicó, Bogotá',
            ]);
            $service = Service::withoutGlobalScopes()->first() ?? new Service([
                'name' => 'Pestañas Volumen Ruso',
                'duration_minutes' => 120,
                'base_price' => 120000,
                'deposit_amount' => 50000,
            ]);
            $appointment = new Appointment([
                'appointment_number' => 'PA-DEMO-2026',
                'client_name' => 'Alejandra Pérez',
                'client_phone' => '3187756857',
                'client_email' => 'clienta@ejemplo.com',
                'appointment_date' => now()->addDay()->toDateString(),
                'start_time' => '08:00:00',
                'end_time' => '10:00:00',
                'total_amount' => 120000,
                'deposit_amount' => 50000,
                'deposit_paid' => 50000,
                'balance_due' => 70000,
            ]);
            $appointment->setRelation('tenant', $tenant);
            $appointment->setRelation('service', $service);
        }

        try {
            $mailableClass = $mailablesMap[$key];
            /** @var \Illuminate\Mail\Mailable $mailable */
            $mailable = new $mailableClass($appointment);
            $html = $mailable->render();
            $subject = $mailable->envelope()->subject ?? 'Asunto del Correo';

            return response()->json([
                'success' => true,
                'data' => [
                    'key' => $key,
                    'subject' => $subject,
                    'appointment_id' => $appointment->id,
                    'html' => $html,
                ],
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al renderizar plantilla: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Enviar correo de prueba con la plantilla seleccionada.
     */
    public function sendTestEmail(Request $request, string $key): JsonResponse
    {
        $this->ensureSuperAdmin($request);

        $validated = $request->validate([
            'email' => 'required|email',
            'appointment_id' => 'nullable|integer',
        ]);

        $mailablesMap = [
            'reminder-24h' => AppointmentReminder24hClientMail::class,
            'booked-admin' => AppointmentBookedAdminMail::class,
            'booked-client' => AppointmentBookedClientMail::class,
            'payment-confirmed' => AppointmentPaymentConfirmedClientMail::class,
        ];

        if (! array_key_exists($key, $mailablesMap)) {
            return response()->json(['success' => false, 'message' => "Plantilla '{$key}' no válida."], 404);
        }

        $appointment = null;
        if (! empty($validated['appointment_id'])) {
            $appointment = Appointment::withoutGlobalScopes()->with(['tenant', 'service'])->find($validated['appointment_id']);
        }
        if (! $appointment) {
            $appointment = Appointment::withoutGlobalScopes()->with(['tenant', 'service'])->latest('id')->first();
        }

        if (! $appointment) {
            return response()->json(['success' => false, 'message' => 'No existen citas en el sistema para generar la plantilla de prueba.'], 422);
        }

        try {
            $mailableClass = $mailablesMap[$key];
            Mail::to($validated['email'])->send(new $mailableClass($appointment));

            return response()->json([
                'success' => true,
                'message' => "El correo de prueba ha sido despachado exitosamente a {$validated['email']}.",
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Fallo en el servidor SMTP: ' . $e->getMessage(),
            ], 500);
        }
    }
}
