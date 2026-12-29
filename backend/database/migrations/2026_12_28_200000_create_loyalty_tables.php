<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('services') && !Schema::hasColumn('services', 'loyalty_stamps')) {
            Schema::table('services', function (Blueprint $table) {
                $table->unsignedTinyInteger('loyalty_stamps')->default(1)->after('is_favorite');
            });
        }

        if (Schema::hasTable('appointments') && !Schema::hasColumn('appointments', 'is_loyalty_reward')) {
            Schema::table('appointments', function (Blueprint $table) {
                $table->boolean('is_loyalty_reward')->default(false)->after('balance_due');
            });
        }

        if (!Schema::hasTable('loyalty_cards')) {
            Schema::create('loyalty_cards', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
                $table->string('card_token', 32)->unique();
                $table->unsignedSmallInteger('stamps_count')->default(0); // 0..9 del ciclo actual
                $table->unsignedInteger('total_stamps_earned')->default(0);
                $table->unsignedSmallInteger('available_rewards')->default(0);
                $table->unsignedInteger('total_rewards_redeemed')->default(0);
                $table->timestamp('last_stamp_at')->nullable();
                $table->timestamps();

                $table->unique(['tenant_id', 'customer_id']);
                $table->index(['tenant_id', 'available_rewards']);
                $table->index(['tenant_id', 'stamps_count']);
            });
        }

        if (!Schema::hasTable('loyalty_transactions')) {
            Schema::create('loyalty_transactions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->foreignId('loyalty_card_id')->constrained('loyalty_cards')->cascadeOnDelete();
                $table->foreignId('appointment_id')->nullable()->constrained('appointments')->nullOnDelete();
                $table->string('type', 24); // earn | redeem | refund | adjust
                $table->integer('stamps_delta')->default(0);
                $table->integer('rewards_delta')->default(0);
                $table->string('description', 255)->nullable();
                $table->timestamps();

                $table->index(['loyalty_card_id', 'created_at']);
                $table->index(['appointment_id', 'type']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('loyalty_transactions');
        Schema::dropIfExists('loyalty_cards');

        if (Schema::hasTable('appointments') && Schema::hasColumn('appointments', 'is_loyalty_reward')) {
            Schema::table('appointments', function (Blueprint $table) {
                $table->dropColumn('is_loyalty_reward');
            });
        }

        if (Schema::hasTable('services') && Schema::hasColumn('services', 'loyalty_stamps')) {
            Schema::table('services', function (Blueprint $table) {
                $table->dropColumn('loyalty_stamps');
            });
        }
    }
};
