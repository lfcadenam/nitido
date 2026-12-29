<?php

namespace App\Models;

use Filament\Models\Contracts\HasCurrentTenantLabel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Tenant extends Model implements HasCurrentTenantLabel
{
    use HasFactory;

    protected $fillable = [
        'name',
        'short_name',
        'business_type',
        'slug',
        'domain',
        'phone',
        'whatsapp_number',
        'whatsapp_driver',
        'meta_phone_number_id',
        'meta_waba_id',
        'meta_access_token',
        'meta_verify_token',
        'email',
        'address',
        'city',
        'specialties',
        'schedule_summary',
        'logo_path',
        'primary_color',
        'nequi_phone',
        'nequi_account_holder',
        'nequi_account_type',
        'nequi_qr_image',
        'bold_api_key',
        'bold_secret_key',
        'subscription_status',
        'plan_name',
        'max_appointments_per_month',
        'max_concurrent_slots',
        'max_daily_capacity',
        'require_deposit',
        'loyalty_stamps_per_reward',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'max_appointments_per_month' => 'integer',
            'max_concurrent_slots' => 'integer',
            'max_daily_capacity' => 'integer',
            'require_deposit' => 'boolean',
            'loyalty_stamps_per_reward' => 'integer',
        ];
    }

    public function getMaxConcurrentSlots(): int
    {
        return max(1, (int) ($this->max_concurrent_slots ?? 3));
    }

    public function getMaxDailyCapacity(): ?int
    {
        if ($this->max_daily_capacity === null || (int) $this->max_daily_capacity <= 0) {
            return null;
        }

        return (int) $this->max_daily_capacity;
    }

    public function requiresDeposit(): bool
    {
        return (bool) ($this->require_deposit ?? false);
    }

    public function getLoyaltyStampsPerReward(): int
    {
        $val = (int) ($this->loyalty_stamps_per_reward ?? LoyaltyCard::STAMPS_PER_REWARD);
        return $val >= 2 ? $val : LoyaltyCard::STAMPS_PER_REWARD;
    }

    protected static function booted(): void
    {
        static::created(function (Tenant $tenant) {
            $tenant->provisionDefaultSchedules();
        });
    }

    /**
     * Provisiona las 7 jornadas semanales por defecto (Domingo a Sábado) para evitar
     * que un centro recién creado quede con la agenda bloqueada sin horarios.
     */
    public function provisionDefaultSchedules(): void
    {
        $defaults = [
            0 => ['day_name' => 'Domingo',   'is_working_day' => false, 'open_time' => '17:00:00', 'close_time' => '21:00:00'],
            1 => ['day_name' => 'Lunes',     'is_working_day' => true,  'open_time' => '17:00:00', 'close_time' => '21:00:00'],
            2 => ['day_name' => 'Martes',    'is_working_day' => true,  'open_time' => '17:00:00', 'close_time' => '21:00:00'],
            3 => ['day_name' => 'Miércoles', 'is_working_day' => true,  'open_time' => '17:00:00', 'close_time' => '21:00:00'],
            4 => ['day_name' => 'Jueves',    'is_working_day' => true,  'open_time' => '17:00:00', 'close_time' => '21:00:00'],
            5 => ['day_name' => 'Viernes',   'is_working_day' => true,  'open_time' => '17:00:00', 'close_time' => '21:00:00'],
            6 => ['day_name' => 'Sábado',    'is_working_day' => true,  'open_time' => '17:00:00', 'close_time' => '21:00:00'],
        ];

        foreach ($defaults as $dayOfWeek => $config) {
            WorkingSchedule::withoutGlobalScopes()->firstOrCreate(
                [
                    'tenant_id' => $this->id,
                    'day_of_week' => $dayOfWeek,
                ],
                [
                    'day_name' => $config['day_name'],
                    'is_working_day' => $config['is_working_day'],
                    'open_time' => $config['open_time'],
                    'close_time' => $config['close_time'],
                    'slot_interval_minutes' => 30,
                ]
            );
        }
    }

    public function getCurrentTenantLabel(): string
    {
        return 'Centro NÍTIDO';
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function services(): HasMany
    {
        return $this->hasMany(Service::class);
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }

    public function workingSchedules(): HasMany
    {
        return $this->hasMany(WorkingSchedule::class);
    }

    public function blockedSlots(): HasMany
    {
        return $this->hasMany(BlockedSlot::class);
    }

    public function waitlists(): HasMany
    {
        return $this->hasMany(Waitlist::class);
    }

    public function getDisplayNameAttribute(): string
    {
        if (! empty($this->short_name)) {
            return $this->short_name;
        }

        $parts = explode(' ', trim($this->name));
        return count($parts) >= 2 ? $parts[0] . ' ' . $parts[1] : $this->name;
    }

    public function getLogoUrlAttribute(): ?string
    {
        if (empty($this->logo_path)) {
            return null;
        }

        $path = trim($this->logo_path);
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://') || str_starts_with($path, '/')) {
            return $path;
        }

        return asset('storage/' . ltrim($path, '/'));
    }

    /**
     * Prefijo corto de 2 letras derivado del nombre del salón para códigos de cita.
     */
    public function getCodePrefixAttribute(): string
    {
        $source = trim((string) ($this->short_name ?: $this->name ?: $this->slug ?: 'CC'));
        $words = preg_split('/[\s\-_]+/', $source, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $initials = '';
        foreach ($words as $word) {
            $clean = preg_replace('/[^A-Za-z]/', '', $word);
            if ($clean !== '') {
                $initials .= strtoupper($clean[0]);
            }
            if (strlen($initials) >= 2) {
                break;
            }
        }

        if (strlen($initials) < 2) {
            $cleanAll = strtoupper(preg_replace('/[^A-Za-z]/', '', $source));
            $initials = substr($cleanAll . 'CC', 0, 2);
        }

        return $initials;
    }

    public function getWhatsappUrlAttribute(): string
    {
        $raw = preg_replace('/\D/', '', (string) ($this->whatsapp_number ?: $this->phone ?: ''));
        if ($raw === '') {
            return '';
        }

        $normalized = (strlen($raw) === 10) ? ('57' . $raw) : $raw;
        return 'https://wa.me/' . $normalized;
    }

    /**
     * Determina si la pasarela Bold tiene API Key y Secret Key parametrizadas.
     */
    public function isBoldConfigured(): bool
    {
        $apiKey = $this->bold_api_key ?: config('payment.bold.api_key');
        $secretKey = $this->bold_secret_key ?: config('payment.bold.secret_key');

        return ! empty($apiKey)
            && ! empty($secretKey)
            && ! str_contains((string) $apiKey, 'sample')
            && ! str_contains((string) $secretKey, 'sample');
    }

    /**
     * Determina si el salón tiene credenciales de Meta WhatsApp Cloud API configuradas (propias o globales).
     */
    public function isMetaWhatsAppConfigured(): bool
    {
        $phoneId = $this->meta_phone_number_id ?: config('whatsapp.meta.phone_number_id');
        $token = $this->meta_access_token ?: config('whatsapp.meta.access_token');

        return ! empty($phoneId) && ! empty($token);
    }
}

