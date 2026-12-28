<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('whatsapp_bot_settings')) {
            Schema::table('whatsapp_bot_settings', function (Blueprint $table) {
                if (!Schema::hasColumn('whatsapp_bot_settings', 'only_trigger_on_keywords')) {
                    $table->boolean('only_trigger_on_keywords')->default(true)->after('is_enabled');
                }
                if (!Schema::hasColumn('whatsapp_bot_settings', 'trigger_keywords')) {
                    $table->string('trigger_keywords', 500)
                        ->default('agenda, agendar, cita, lavado, casco, nitido, precio, precios, servicio, servicios')
                        ->after('only_trigger_on_keywords');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('whatsapp_bot_settings')) {
            Schema::table('whatsapp_bot_settings', function (Blueprint $table) {
                if (Schema::hasColumn('whatsapp_bot_settings', 'trigger_keywords')) {
                    $table->dropColumn('trigger_keywords');
                }
                if (Schema::hasColumn('whatsapp_bot_settings', 'only_trigger_on_keywords')) {
                    $table->dropColumn('only_trigger_on_keywords');
                }
            });
        }
    }
};
