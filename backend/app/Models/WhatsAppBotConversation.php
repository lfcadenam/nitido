<?php

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WhatsAppBotConversation extends Model
{
    use HasFactory, BelongsToTenant;

    protected $table = 'whatsapp_bot_conversations';

    public const STATUS_BOT_ACTIVE = 'bot_active';
    public const STATUS_HUMAN_HANDOFF = 'human_handoff';

    protected $fillable = [
        'tenant_id',
        'customer_id',
        'phone',
        'contact_name',
        'status',
        'current_step',
        'context',
        'handoff_until',
        'last_inbound_at',
        'last_bot_reply_at',
        'last_message_preview',
        'unread_handoff',
    ];

    protected function casts(): array
    {
        return [
            'context' => 'array',
            'handoff_until' => 'datetime',
            'last_inbound_at' => 'datetime',
            'last_bot_reply_at' => 'datetime',
            'unread_handoff' => 'boolean',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(WhatsAppBotMessage::class, 'conversation_id');
    }

    /**
     * Indica si la conversación está pausada actualmente para atención humana.
     */
    public function isPausedForHuman(): bool
    {
        if ($this->status !== self::STATUS_HUMAN_HANDOFF) {
            return false;
        }

        if ($this->handoff_until === null) {
            return true;
        }

        return $this->handoff_until->isFuture();
    }
}
