<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('reminder_job_runs')) {
            Schema::create('reminder_job_runs', function (Blueprint $table) {
                $table->id();
                $table->string('trigger_source', 20)->default('cron');
                $table->string('target_mode', 30)->default('auto');
                $table->date('target_date')->nullable();
                $table->string('criterion', 255)->nullable();
                $table->boolean('forced')->default(false);
                $table->string('status', 20)->default('running');
                $table->unsignedInteger('total_found')->default(0);
                $table->unsignedInteger('sent_count')->default(0);
                $table->unsignedInteger('failed_count')->default(0);
                $table->unsignedInteger('skipped_count')->default(0);
                $table->unsignedBigInteger('triggered_by_user_id')->nullable()->index();
                $table->text('output_summary')->nullable();
                $table->text('error_message')->nullable();
                $table->timestamp('started_at')->nullable()->index();
                $table->timestamp('finished_at')->nullable();
                $table->unsignedInteger('duration_ms')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('reminder_job_run_logs')) {
            Schema::create('reminder_job_run_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('reminder_job_run_id')
                    ->constrained('reminder_job_runs')
                    ->cascadeOnDelete();
                $table->unsignedBigInteger('appointment_id')->nullable()->index();
                $table->unsignedBigInteger('tenant_id')->nullable()->index();
                $table->string('appointment_number', 64);
                $table->string('client_name', 255);
                $table->string('client_phone', 50)->nullable();
                $table->string('client_email', 255)->nullable();
                $table->string('service_name', 255)->nullable();
                $table->string('tenant_name', 255)->nullable();
                $table->date('appointment_date')->nullable();
                $table->string('start_time', 16)->nullable();
                $table->string('whatsapp_status', 50)->default('pending');
                $table->string('whatsapp_error', 255)->nullable();
                $table->boolean('mail_sent')->default(false);
                $table->timestamp('notified_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('reminder_job_run_logs');
        Schema::dropIfExists('reminder_job_runs');
    }
};
