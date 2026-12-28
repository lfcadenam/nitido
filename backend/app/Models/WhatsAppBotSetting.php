<?php

namespace App\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class WhatsAppBotSetting extends Model
{
    use HasFactory, BelongsToTenant;

    protected $table = 'whatsapp_bot_settings';

    protected $fillable = [
        'tenant_id',
        'is_enabled',
        'only_trigger_on_keywords',
        'trigger_keywords',
        'welcome_message',
        'schedule_info_message',
        'handoff_message',
        'fallback_message',
        'handoff_pause_minutes',
        'cooldown_seconds',
        'keyword_rules',
    ];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'only_trigger_on_keywords' => 'boolean',
            'handoff_pause_minutes' => 'integer',
            'cooldown_seconds' => 'integer',
            'keyword_rules' => 'array',
        ];
    }

    public static function defaultValues(?Tenant $tenant = null): array
    {
        $brand = $tenant?->name ?: config('app.name', 'NÍTIDO');

        return [
            'is_enabled' => false,
            'only_trigger_on_keywords' => true,
            'trigger_keywords' => 'agenda, agendar, cita, lavado, casco, nitido, precio, precios, servicio, servicios',
            'welcome_message' => "Hola, bienvenido a {$brand}. Con gusto te ayudo. Selecciona una opción para continuar:",
            'schedule_info_message' => "Recogemos y entregamos tu casco con programación previa. Consulta nuestra disponibilidad y agenda tu cupo en línea aquí:",
            'handoff_message' => "Perfecto, he pausado las respuestas automáticas y un asesor de {$brand} te responderá por este mismo chat en breve.",
            'fallback_message' => "Gracias por escribirnos. Selecciona una de las siguientes opciones para ayudarte más rápido:",
            'handoff_pause_minutes' => 720,
            'cooldown_seconds' => 12,
            'keyword_rules' => [
                [
                    'id' => 'rule_domicilio',
                    'keywords' => 'domicilio, recogida, entrega, recogen',
                    'response' => "Sí, contamos con servicio de recogida y entrega programada para tu casco. Agenda tu fecha en el portal y coordinamos la hora exacta por este chat.",
                    'is_active' => true,
                ],
                [
                    'id' => 'rule_pago',
                    'keywords' => 'nequi, pago, transferencia, efectivo, daviplata',
                    'response' => "Aceptamos pagos por Nequi, transferencia y pago en efectivo al momento de la entrega según la modalidad de tu reserva.",
                    'is_active' => true,
                ],
            ],
        ];
    }

    public static function forTenant(Tenant $tenant): self
    {
        $existing = static::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->first();

        if ($existing) {
            return $existing;
        }

        return static::create(array_merge(
            ['tenant_id' => $tenant->id],
            static::defaultValues($tenant)
        ));
    }
}
