<?php

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsAppBotMessage extends Model
{
    use HasFactory, BelongsToTenant;

    protected $table = 'whatsapp_bot_messages';

    protected $fillable = [
        'tenant_id',
        'conversation_id',
        'wamid',
        'direction',
        'message_type',
        'body',
        'payload',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(WhatsAppBotConversation::class, 'conversation_id');
    }
}
