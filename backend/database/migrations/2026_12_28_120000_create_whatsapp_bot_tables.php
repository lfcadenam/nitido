<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('whatsapp_bot_settings')) {
            Schema::create('whatsapp_bot_settings', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->unique()->constrained('tenants')->cascadeOnDelete();
                $table->boolean('is_enabled')->default(false);
                $table->text('welcome_message')->nullable();
                $table->text('schedule_info_message')->nullable();
                $table->text('handoff_message')->nullable();
                $table->text('fallback_message')->nullable();
                $table->unsignedInteger('handoff_pause_minutes')->default(720); // 12 horas
                $table->unsignedInteger('cooldown_seconds')->default(12);
                $table->json('keyword_rules')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('whatsapp_bot_conversations')) {
            Schema::create('whatsapp_bot_conversations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
                $table->string('phone', 32);
                $table->string('contact_name', 150)->nullable();
                $table->string('status', 32)->default('bot_active'); // bot_active | human_handoff
                $table->string('current_step', 64)->nullable();
                $table->json('context')->nullable();
                $table->timestamp('handoff_until')->nullable();
                $table->timestamp('last_inbound_at')->nullable();
                $table->timestamp('last_bot_reply_at')->nullable();
                $table->string('last_message_preview', 255)->nullable();
                $table->boolean('unread_handoff')->default(false);
                $table->timestamps();

                $table->unique(['tenant_id', 'phone']);
                $table->index(['tenant_id', 'status', 'last_inbound_at']);
            });
        }

        if (!Schema::hasTable('whatsapp_bot_messages')) {
            Schema::create('whatsapp_bot_messages', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->foreignId('conversation_id')->constrained('whatsapp_bot_conversations')->cascadeOnDelete();
                $table->string('wamid', 160)->nullable()->unique();
                $table->string('direction', 16); // inbound | outbound
                $table->string('message_type', 32)->default('text'); // text | interactive | button
                $table->text('body')->nullable();
                $table->json('payload')->nullable();
                $table->timestamps();

                $table->index(['conversation_id', 'created_at']);
                $table->index(['tenant_id', 'direction', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_bot_messages');
        Schema::dropIfExists('whatsapp_bot_conversations');
        Schema::dropIfExists('whatsapp_bot_settings');
    }
};
