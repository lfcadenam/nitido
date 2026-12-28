<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('whatsapp_bot_conversations') && !Schema::hasColumn('whatsapp_bot_conversations', 'context')) {
            Schema::table('whatsapp_bot_conversations', function (Blueprint $table) {
                $table->json('context')->nullable()->after('current_step');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('whatsapp_bot_conversations') && Schema::hasColumn('whatsapp_bot_conversations', 'context')) {
            Schema::table('whatsapp_bot_conversations', function (Blueprint $table) {
                $table->dropColumn('context');
            });
        }
    }
};
