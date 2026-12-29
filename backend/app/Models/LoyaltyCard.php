<?php

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class LoyaltyCard extends Model
{
    use HasFactory, BelongsToTenant;

    public const STAMPS_PER_REWARD = 10;

    protected $fillable = [
        'tenant_id',
        'customer_id',
        'card_token',
        'stamps_count',
        'total_stamps_earned',
        'available_rewards',
        'total_rewards_redeemed',
        'last_stamp_at',
    ];

    protected function casts(): array
    {
        return [
            'stamps_count' => 'integer',
            'total_stamps_earned' => 'integer',
            'available_rewards' => 'integer',
            'total_rewards_redeemed' => 'integer',
            'last_stamp_at' => 'datetime',
        ];
    }

    protected static function boot()
    {
        parent::boot();

        static::creating(function (self $card) {
            if (empty($card->card_token)) {
                $card->card_token = self::generateUniqueToken();
            }
        });
    }

    public static function generateUniqueToken(): string
    {
        do {
            $token = strtoupper(Str::random(12));
        } while (static::withoutGlobalScopes()->where('card_token', $token)->exists());

        return $token;
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(LoyaltyTransaction::class, 'loyalty_card_id');
    }

    public function getStampsPerRewardAttribute(): int
    {
        return $this->tenant?->getLoyaltyStampsPerReward() ?? self::STAMPS_PER_REWARD;
    }

    public function getStampsRemainingAttribute(): int
    {
        return max(0, $this->stamps_per_reward - (int) $this->stamps_count);
    }
}
