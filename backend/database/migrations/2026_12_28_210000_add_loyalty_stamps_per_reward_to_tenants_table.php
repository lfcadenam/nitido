<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tenants') && !Schema::hasColumn('tenants', 'loyalty_stamps_per_reward')) {
            Schema::table('tenants', function (Blueprint $table) {
                $table->unsignedSmallInteger('loyalty_stamps_per_reward')->default(10)->after('require_deposit');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('tenants') && Schema::hasColumn('tenants', 'loyalty_stamps_per_reward')) {
            Schema::table('tenants', function (Blueprint $table) {
                $table->dropColumn('loyalty_stamps_per_reward');
            });
        }
    }
};
