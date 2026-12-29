<?php

namespace App\Models;

use App\Enums\ServiceCategory;
use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Service extends Model
{
    use HasFactory, BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'name',
        'slug',
        'category',
        'description',
        'duration_minutes',
        'base_price',
        'deposit_amount',
        'image_url',
        'is_active',
        'is_favorite',
        'loyalty_stamps',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'category' => ServiceCategory::class,
            'duration_minutes' => 'integer',
            'base_price' => 'decimal:2',
            'deposit_amount' => 'decimal:2',
            'is_active' => 'boolean',
            'is_favorite' => 'boolean',
            'loyalty_stamps' => 'integer',
            'sort_order' => 'integer',
        ];
    }

    protected static function boot()
    {
        parent::boot();
        static::creating(function ($service) {
            if (empty($service->slug)) {
                $service->slug = Str::slug($service->name);
            }
        });

        static::deleting(function (Service $service) {
            if ($service->appointments()->withoutGlobalScopes()->exists()) {
                throw new \DomainException('No se puede eliminar un tratamiento que tiene citas registradas. Desactívalo en su lugar.');
            }
        });
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }

    public function waitlists(): HasMany
    {
        return $this->hasMany(Waitlist::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeFavorite($query)
    {
        return $query->where('is_favorite', true);
    }

    public function getImageUrlAttribute(?string $value): ?string
    {
        if (empty($value)) {
            return null;
        }

        if (str_starts_with($value, 'http://') || str_starts_with($value, 'https://')) {
            return $value;
        }

        if (str_starts_with($value, '/assets/') || str_starts_with($value, 'assets/')) {
            return '/' . ltrim($value, '/');
        }

        return asset('storage/' . ltrim($value, '/'));
    }

    public function getFormattedDurationAttribute(): string
    {
        $hours = intdiv($this->duration_minutes, 60);
        $minutes = $this->duration_minutes % 60;

        if ($hours > 0 && $minutes > 0) {
            return "{$hours}h {$minutes}min";
        } elseif ($hours > 0) {
            return "{$hours} hora" . ($hours > 1 ? 's' : '');
        } else {
            return "{$minutes} min";
        }
    }
}
