<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $hasStatus = Schema::hasColumn('appointments', 'reminder_whatsapp_status');
        $hasError = Schema::hasColumn('appointments', 'reminder_whatsapp_error');

        if (! $hasStatus || ! $hasError) {
            Schema::table('appointments', function (Blueprint $table) use ($hasStatus, $hasError) {
                if (! $hasStatus) {
                    $table->string('reminder_whatsapp_status', 50)->nullable()->after('reminder_24h_sent_at')->index();
                }

                if (! $hasError) {
                    $table->string('reminder_whatsapp_error', 255)->nullable()->after('reminder_whatsapp_status');
                }
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $hasStatus = Schema::hasColumn('appointments', 'reminder_whatsapp_status');
        $hasError = Schema::hasColumn('appointments', 'reminder_whatsapp_error');

        if ($hasStatus || $hasError) {
            Schema::table('appointments', function (Blueprint $table) use ($hasStatus, $hasError) {
                if ($hasStatus) {
                    $table->dropIndex(['reminder_whatsapp_status']);
                    $table->dropColumn('reminder_whatsapp_status');
                }

                if ($hasError) {
                    $table->dropColumn('reminder_whatsapp_error');
                }
            });
        }
    }
};
