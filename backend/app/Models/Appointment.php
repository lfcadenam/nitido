<?php

namespace App\Models;

use App\Enums\AppointmentStatus;
use App\Enums\PaymentMethod;
use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Observers\AppointmentObserver;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

#[ObservedBy([AppointmentObserver::class])]
class Appointment extends Model
{
    use HasFactory, BelongsToTenant;

    public bool $skipObserverRescheduleWhatsApp = false;
    public bool $skipObserverClientWhatsApp = false;
    public bool $skipObserverAdminWhatsApp = false;
    public bool $skipObserverConfirmWhatsApp = false;
    public bool $skipObserverCancelWhatsApp = false;
    public bool $skipObserverCompletedWhatsApp = false;

    public function setAttribute($key, $value)
    {
        if (in_array($key, [
            'skipObserverClientWhatsApp',
            'skipObserverAdminWhatsApp',
            'skipObserverRescheduleWhatsApp',
            'skipObserverConfirmWhatsApp',
            'skipObserverCancelWhatsApp',
            'skipObserverCompletedWhatsApp',
        ], true)) {
            $this->{$key} = (bool) $value;
            return $this;
        }

        return parent::setAttribute($key, $value);
    }

    public function save(array $options = [])
    {
        unset(
            $this->attributes['skipObserverClientWhatsApp'],
            $this->attributes['skipObserverAdminWhatsApp'],
            $this->attributes['skipObserverRescheduleWhatsApp'],
            $this->attributes['skipObserverConfirmWhatsApp'],
            $this->attributes['skipObserverCancelWhatsApp'],
            $this->attributes['skipObserverCompletedWhatsApp']
        );

        return parent::save($options);
    }

    protected $fillable = [
        'tenant_id',
        'customer_id',
        'appointment_number',
        'user_id',
        'service_id',
        'services_payload',
        'client_name',
        'client_phone',
        'client_email',
        'appointment_date',
        'start_time',
        'end_time',
        'status',
        'payment_method',
        'total_amount',
        'deposit_amount',
        'deposit_paid',
        'balance_due',
        'is_loyalty_reward',
        'deposit_proof_image',
        'verification_notes',
        'verified_at',
        'reminder_24h_sent_at',
        'reminder_whatsapp_status',
        'reminder_whatsapp_error',
        'reminder_whatsapp_message_id',
        'reminder_whatsapp_delivered_at',
        'attendance_confirmed_at',
        'payment_gateway_reference',
        'payment_gateway_payload',
        'cancellation_reason',
        'cancelled_at',
        'client_notes',
        'admin_notes',
    ];

    protected function casts(): array
    {
        return [
            'appointment_date' => 'date',
            'status' => AppointmentStatus::class,
            'payment_method' => PaymentMethod::class,
            'services_payload' => 'array',
            'total_amount' => 'decimal:2',
            'deposit_amount' => 'decimal:2',
            'deposit_paid' => 'decimal:2',
            'balance_due' => 'decimal:2',
            'is_loyalty_reward' => 'boolean',
            'verified_at' => 'datetime',
            'reminder_24h_sent_at' => 'datetime',
            'reminder_whatsapp_delivered_at' => 'datetime',
            'attendance_confirmed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'payment_gateway_payload' => 'array',
        ];
    }

    public function getServicesNamesAttribute(): string
    {
        if (!empty($this->services_payload) && is_array($this->services_payload)) {
            $names = array_filter(array_column($this->services_payload, 'name'));
            if (!empty($names)) {
                return implode(' + ', $names);
            }
        }

        return $this->service?->name ?? 'Servicio';
    }

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($appointment) {
            if (empty($appointment->tenant_id) && !empty($appointment->service_id)) {
                $service = Service::find($appointment->service_id);
                if ($service && $service->tenant_id) {
                    $appointment->tenant_id = $service->tenant_id;
                }
            }
            if (empty($appointment->appointment_number)) {
                $tenantForPrefix = null;
                if (!empty($appointment->tenant_id)) {
                    $tenantForPrefix = Tenant::find($appointment->tenant_id);
                } elseif (app()->has('active_tenant')) {
                    $tenantForPrefix = app('active_tenant');
                }
                $prefix = $tenantForPrefix?->code_prefix ?: 'CC';
                $appointment->appointment_number = $prefix . '-' . now()->format('ymd') . '-' . strtoupper(Str::random(4));
            }
            if (empty($appointment->balance_due)) {
                $appointment->balance_due = $appointment->total_amount - $appointment->deposit_paid;
            }
            if (empty($appointment->customer_id) && !empty($appointment->client_phone)) {
                try {
                    $customer = Customer::syncFromAppointment($appointment);
                    $appointment->customer_id = $customer->id;
                } catch (\Throwable $e) {
                    // Fallback resiliente
                }
            }
        });
    }

    /**
     * Cuenta cuántas citas activas se solapan con el intervalo horario dado.
     */
    public static function countOverlapping(
        string|Carbon $date,
        string $startTime,
        string $endTime,
        ?int $excludeAppointmentId = null,
        ?int $tenantId = null,
        bool $lockForUpdate = false
    ): int {
        $dateString = is_string($date) ? Carbon::parse($date)->toDateString() : $date->toDateString();
        $startFormatted = Carbon::parse($startTime)->format('H:i:s');
        $endFormatted = Carbon::parse($endTime)->format('H:i:s');

        $query = static::query()
            ->whereDate('appointment_date', $dateString)
            ->whereNotIn('status', [AppointmentStatus::CANCELLED->value])
            ->where(function ($q) {
                $q->whereIn('status', [
                    AppointmentStatus::PENDING_CONFIRMATION->value,
                    AppointmentStatus::CONFIRMED->value,
                    AppointmentStatus::PENDING_VERIFICATION->value,
                    AppointmentStatus::IN_PROGRESS->value,
                    AppointmentStatus::COMPLETED->value,
                ])
                ->orWhere(function ($sub) {
                    $sub->where('status', AppointmentStatus::PENDING_DEPOSIT->value)
                        ->where(function ($depositQuery) {
                            $depositQuery->whereNotNull('user_id')
                                ->orWhere('created_at', '>=', Carbon::now()->subMinutes(15));
                        });
                });
            })
            ->where('start_time', '<', $endFormatted)
            ->where('end_time', '>', $startFormatted);

        if ($excludeAppointmentId) {
            $query->where('id', '!=', $excludeAppointmentId);
        }

        if ($tenantId) {
            $query->where('tenant_id', $tenantId);
        }

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->count();
    }

    /**
     * Cuenta el total de citas activas programadas en una fecha (para validar tope diario).
     */
    public static function countActiveForDate(
        string|Carbon $date,
        ?int $excludeAppointmentId = null,
        ?int $tenantId = null,
        bool $lockForUpdate = false
    ): int {
        $dateString = is_string($date) ? Carbon::parse($date)->toDateString() : $date->toDateString();

        $query = static::query()
            ->whereDate('appointment_date', $dateString)
            ->whereNotIn('status', [AppointmentStatus::CANCELLED->value])
            ->where(function ($q) {
                $q->whereIn('status', [
                    AppointmentStatus::PENDING_CONFIRMATION->value,
                    AppointmentStatus::CONFIRMED->value,
                    AppointmentStatus::PENDING_VERIFICATION->value,
                    AppointmentStatus::IN_PROGRESS->value,
                    AppointmentStatus::COMPLETED->value,
                ])
                ->orWhere(function ($sub) {
                    $sub->where('status', AppointmentStatus::PENDING_DEPOSIT->value)
                        ->where(function ($depositQuery) {
                            $depositQuery->whereNotNull('user_id')
                                ->orWhere('created_at', '>=', Carbon::now()->subMinutes(15));
                        });
                });
            });

        if ($excludeAppointmentId) {
            $query->where('id', '!=', $excludeAppointmentId);
        }

        if ($tenantId) {
            $query->where('tenant_id', $tenantId);
        }

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->count();
    }

    /**
     * Buscar si existe una cita activa que se solape con el intervalo horario dado.
     */
    public static function findConflicting(
        string|Carbon $date,
        string $startTime,
        string $endTime,
        ?int $excludeAppointmentId = null,
        ?int $tenantId = null,
        bool $lockForUpdate = false
    ): ?self {
        $dateString = is_string($date) ? Carbon::parse($date)->toDateString() : $date->toDateString();
        $startFormatted = Carbon::parse($startTime)->format('H:i:s');
        $endFormatted = Carbon::parse($endTime)->format('H:i:s');

        $query = static::query()
            ->whereDate('appointment_date', $dateString)
            ->whereNotIn('status', [AppointmentStatus::CANCELLED->value])
            ->where(function ($q) {
                $q->whereIn('status', [
                    AppointmentStatus::PENDING_CONFIRMATION->value,
                    AppointmentStatus::CONFIRMED->value,
                    AppointmentStatus::PENDING_VERIFICATION->value,
                    AppointmentStatus::IN_PROGRESS->value,
                    AppointmentStatus::COMPLETED->value,
                ])
                ->orWhere(function ($sub) {
                    $sub->where('status', AppointmentStatus::PENDING_DEPOSIT->value)
                        ->where(function ($depositQuery) {
                            $depositQuery->whereNotNull('user_id')
                                ->orWhere('created_at', '>=', Carbon::now()->subMinutes(15));
                        });
                });
            })
            ->where('start_time', '<', $endFormatted)
            ->where('end_time', '>', $startFormatted);

        if ($excludeAppointmentId) {
            $query->where('id', '!=', $excludeAppointmentId);
        }

        if ($tenantId) {
            $query->where('tenant_id', $tenantId);
        }

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    /**
     * Determina si el intervalo supera la capacidad simultánea por franja o el tope diario del centro.
     */
    public static function hasConflict(
        string|Carbon $date,
        string $startTime,
        string $endTime,
        ?int $excludeAppointmentId = null,
        ?int $tenantId = null,
        bool $lockForUpdate = false
    ): bool {
        $tenant = $tenantId
            ? Tenant::find($tenantId)
            : (app()->has('active_tenant') ? app('active_tenant') : Tenant::where('is_active', true)->first());

        $maxConcurrent = $tenant ? $tenant->getMaxConcurrentSlots() : 3;
        $maxDaily = $tenant ? $tenant->getMaxDailyCapacity() : null;

        if ($maxDaily !== null) {
            $dailyCount = static::countActiveForDate($date, $excludeAppointmentId, $tenantId, $lockForUpdate);
            if ($dailyCount >= $maxDaily) {
                return true;
            }
        }

        $overlappingCount = static::countOverlapping($date, $startTime, $endTime, $excludeAppointmentId, $tenantId, $lockForUpdate);

        return $overlappingCount >= $maxConcurrent;
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function review(): HasOne
    {
        return $this->hasOne(Review::class);
    }

    /**
     * Determina si la cita corresponde a una clienta nueva (primera cita).
     */
    public function isClientNew(): bool
    {
        if ($this->customer) {
            return $this->customer->isNew();
        }

        $cleanPhone = preg_replace('/[^0-9]/', '', (string) $this->client_phone);
        if (empty($cleanPhone)) {
            return true;
        }

        $count = static::where('client_phone', 'LIKE', "%{$cleanPhone}%")->count();
        return $count <= 1;
    }

    /**
     * Retorna la información de badge de fidelidad de la clienta.
     */
    public function getClientLoyaltyBadge(): array
    {
        if ($this->customer) {
            return $this->customer->getLoyaltyBadge();
        }

        $isNew = $this->isClientNew();

        return [
            'label' => $isNew ? '✨ Nueva' : '⭐ Registrada',
            'description' => $isNew ? 'Primera cita' : 'Cliente frecuente',
            'color' => $isNew ? 'amber' : 'emerald',
            'bg_class' => $isNew
                ? 'bg-amber-50 text-amber-700 dark:bg-amber-950/40 dark:text-amber-300 border-amber-200 dark:border-amber-800'
                : 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950/40 dark:text-emerald-300 border-emerald-200 dark:border-emerald-800',
        ];
    }

    public function scopeConfirmed($query)
    {
        return $query->where('status', AppointmentStatus::CONFIRMED);
    }

    public function scopePendingVerification($query)
    {
        return $query->where('status', AppointmentStatus::PENDING_VERIFICATION);
    }

    /**
     * Determina si la cita puede ser autocancelada por la clienta.
     * Reglas de negocio:
     * 1. La cita no puede estar ya cancelada, completada o marcada como no asistió.
     * 2. Debe faltar estrictamente más de 24 horas para el inicio de la cita.
     */
    public function canBeCancelledByClient(): bool
    {
        if (in_array($this->status, [
            AppointmentStatus::CANCELLED,
            AppointmentStatus::COMPLETED,
            AppointmentStatus::NO_SHOW,
        ])) {
            return false;
        }

        $startDateTime = Carbon::parse($this->appointment_date->toDateString() . ' ' . $this->start_time);

        return now()->diffInSeconds($startDateTime, false) > (24 * 3600);
    }

    /**
     * Retorna las horas restantes para el inicio de la cita.
     */
    public function hoursUntilStart(): float
    {
        $startDateTime = Carbon::parse($this->appointment_date->toDateString() . ' ' . $this->start_time);

        return round(now()->diffInMinutes($startDateTime, false) / 60, 1);
    }

    /**
     * Determina si la cita puede ser reagendada por la clienta.
     * Reglas de negocio:
     * 1. No puede estar completada ni marcada como inasistencia.
     * 2. Si está cancelada, se permite reagendar para reactivarla a una nueva fecha.
     * 3. Si está activa, debe faltar estrictamente más de 24 horas para el inicio.
     */
    public function canBeRescheduledByClient(): bool
    {
        if (in_array($this->status, [
            AppointmentStatus::COMPLETED,
            AppointmentStatus::NO_SHOW,
        ])) {
            return false;
        }

        if ($this->status === AppointmentStatus::CANCELLED) {
            return true;
        }

        $startDateTime = Carbon::parse($this->appointment_date->toDateString() . ' ' . $this->start_time);

        return now()->diffInSeconds($startDateTime, false) > (24 * 3600);
    }

    /**
     * Genera un token HMAC criptográfico único para la cita para autorizar
     * acciones del cliente (confirmar asistencia, autogestión) sin exponer la cita a terceros.
     */
    public function generateSecurityToken(): string
    {
        $appKey = (string) config('app.key', 'nuvex_secret_salt_2026');
        return substr(hash_hmac('sha256', "{$this->appointment_number}|{$this->client_phone}", $appKey), 0, 16);
    }

    public function confirmAttendance(): void
    {
        $attributes = [];
        if (! $this->attendance_confirmed_at) {
            $attributes['attendance_confirmed_at'] = now();
        }

        $skipConfirmationNotification = $this->skipObserverConfirmWhatsApp;
        if ($this->status === AppointmentStatus::PENDING_CONFIRMATION) {
            $attributes['status'] = AppointmentStatus::CONFIRMED;
            $this->skipObserverConfirmWhatsApp = true;
        }

        try {
            if ($attributes) {
                $this->update($attributes);
            }
        } finally {
            $this->skipObserverConfirmWhatsApp = $skipConfirmationNotification;
        }
    }

    /**
     * Valida si un token o identificador provisto autoriza la manipulación de esta cita.
     */
    public function validateSecurityToken(?string $token, ?string $phone = null): bool
    {
        if (! empty($token) && hash_equals($this->generateSecurityToken(), trim($token))) {
            return true;
        }

        if (! empty($phone)) {
            $cleanInputPhone = preg_replace('/\D/', '', $phone);
            $cleanClientPhone = preg_replace('/\D/', '', (string) $this->client_phone);

            if (strlen($cleanInputPhone) >= 7 && (str_ends_with($cleanClientPhone, $cleanInputPhone) || str_ends_with($cleanInputPhone, $cleanClientPhone))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Retorna el apodo preferido de la clienta (si está registrado en su ficha CRM) o su primer nombre para notificaciones.
     */
    public function getNotificationClientName(): string
    {
        $customer = $this->customer;
        if (! $customer && ! empty($this->customer_id)) {
            $customer = $this->customer()->first();
        }
        if (! $customer && ! empty($this->client_phone)) {
            $cleanPhone = preg_replace('/\D/', '', (string) $this->client_phone);
            if (! empty($cleanPhone)) {
                $customer = Customer::where('phone', 'LIKE', "%{$cleanPhone}%")->first();
            }
        }

        if ($customer && ! empty($customer->nickname)) {
            return trim($customer->nickname);
        }

        return explode(' ', trim((string) ($this->client_name ?: 'Clienta')))[0];
    }

    /**
     * Alias explícito para obtener el apodo de la clienta para plantillas de WhatsApp.
     */
    public function getNotificationNickname(): string
    {
        return $this->getNotificationClientName();
    }

    /**
     * Formatea una hora (ej. '15:00:00', '09:30') a formato de 12 horas con AM/PM (ej. '3:00 PM', '9:30 AM').
     */
    public static function formatTime12h(?string $time): string
    {
        if (empty($time)) {
            return '';
        }

        $trimmed = trim($time);
        if (preg_match('/\b(am|pm)\b/i', $trimmed)) {
            return (string) preg_replace_callback('/\b(am|pm)\b/i', fn ($m) => strtoupper($m[1]), $trimmed);
        }

        try {
            return Carbon::parse($trimmed)->format('g:i A');
        } catch (\Throwable $e) {
            return substr($trimmed, 0, 5);
        }
    }

    public function getFormattedStartTimeAttribute(): string
    {
        return self::formatTime12h($this->start_time);
    }

    public function getFormattedEndTimeAttribute(): string
    {
        return self::formatTime12h($this->end_time);
    }

    public function getFormattedTimeRangeAttribute(): string
    {
        $start = $this->formatted_start_time;
        $end = $this->formatted_end_time;

        if ($start && $end) {
            return "{$start} - {$end}";
        }

        return $start ?: $end;
    }

    /**
     * Estado efectivo de la notificación de recordatorio por WhatsApp.
     * Retorna: 'confirmed' | 'sent' | 'failed' | 'missing_phone' | 'pending'
     */
    public function getEffectiveReminderWhatsAppStatusAttribute(): string
    {
        if (!empty($this->attendance_confirmed_at)) {
            return 'confirmed';
        }

        if (!empty($this->reminder_whatsapp_status)) {
            return $this->reminder_whatsapp_status;
        }

        if (!empty($this->reminder_24h_sent_at)) {
            return !empty($this->client_phone) ? 'sent' : 'missing_phone';
        }

        return 'pending';
    }
}
