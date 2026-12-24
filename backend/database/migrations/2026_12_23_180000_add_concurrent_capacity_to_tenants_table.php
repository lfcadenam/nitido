<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            if (! Schema::hasColumn('tenants', 'max_concurrent_slots')) {
                $table->unsignedSmallInteger('max_concurrent_slots')->default(3)->after('max_appointments_per_month');
            }
            if (! Schema::hasColumn('tenants', 'max_daily_capacity')) {
                $table->unsignedSmallInteger('max_daily_capacity')->nullable()->default(12)->after('max_concurrent_slots');
            }
            if (! Schema::hasColumn('tenants', 'require_deposit')) {
                $table->boolean('require_deposit')->default(false)->after('max_daily_capacity');
            }
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn(['max_concurrent_slots', 'max_daily_capacity', 'require_deposit']);
        });
    }
};
