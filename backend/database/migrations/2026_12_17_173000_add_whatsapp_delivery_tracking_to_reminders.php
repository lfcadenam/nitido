<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function columnExists(string $table, string $column): bool
    {
        if (DB::getDriverName() === 'mysql') {
            $result = DB::select("SHOW COLUMNS FROM `{$table}` LIKE ?", [$column]);
            return !empty($result);
        }

        return Schema::hasColumn($table, $column);
    }

    private function indexExists(string $table, string $indexName): bool
    {
        if (DB::getDriverName() === 'mysql') {
            $result = DB::select("SHOW INDEX FROM `{$table}` WHERE Key_name = ?", [$indexName]);
            return !empty($result);
        }

        return false;
    }

    public function up(): void
    {
        if (Schema::hasTable('appointments')) {
            if (!$this->columnExists('appointments', 'reminder_whatsapp_message_id')) {
                Schema::table('appointments', function (Blueprint $table) {
                    $table->string('reminder_whatsapp_message_id', 191)
                        ->nullable()
                        ->after('reminder_whatsapp_error');
                });
            }

            if (!$this->indexExists('appointments', 'appointments_reminder_wamid_idx')) {
                try {
                    Schema::table('appointments', function (Blueprint $table) {
                        $table->index('reminder_whatsapp_message_id', 'appointments_reminder_wamid_idx');
                    });
                } catch (\Throwable) {
                    // Índice ya existe en el motor de base de datos
                }
            }

            if (!$this->columnExists('appointments', 'reminder_whatsapp_delivered_at')) {
                Schema::table('appointments', function (Blueprint $table) {
                    $table->timestamp('reminder_whatsapp_delivered_at')
                        ->nullable()
                        ->after('reminder_whatsapp_message_id');
                });
            }
        }

        if (Schema::hasTable('reminder_job_run_logs')) {
            if (!$this->columnExists('reminder_job_run_logs', 'whatsapp_message_id')) {
                Schema::table('reminder_job_run_logs', function (Blueprint $table) {
                    $table->string('whatsapp_message_id', 191)
                        ->nullable()
                        ->after('whatsapp_error');
                });
            }

            if (!$this->indexExists('reminder_job_run_logs', 'reminder_logs_wamid_idx')) {
                try {
                    Schema::table('reminder_job_run_logs', function (Blueprint $table) {
                        $table->index('whatsapp_message_id', 'reminder_logs_wamid_idx');
                    });
                } catch (\Throwable) {
                    // Índice ya existe en el motor de base de datos
                }
            }

            if (!$this->columnExists('reminder_job_run_logs', 'whatsapp_delivered_at')) {
                Schema::table('reminder_job_run_logs', function (Blueprint $table) {
                    $table->timestamp('whatsapp_delivered_at')
                        ->nullable()
                        ->after('whatsapp_message_id');
                });
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('appointments')) {
            if ($this->columnExists('appointments', 'reminder_whatsapp_delivered_at')) {
                Schema::table('appointments', function (Blueprint $table) {
                    $table->dropColumn('reminder_whatsapp_delivered_at');
                });
            }
            if ($this->indexExists('appointments', 'appointments_reminder_wamid_idx')) {
                Schema::table('appointments', function (Blueprint $table) {
                    $table->dropIndex('appointments_reminder_wamid_idx');
                });
            }
            if ($this->columnExists('appointments', 'reminder_whatsapp_message_id')) {
                Schema::table('appointments', function (Blueprint $table) {
                    $table->dropColumn('reminder_whatsapp_message_id');
                });
            }
        }

        if (Schema::hasTable('reminder_job_run_logs')) {
            if ($this->columnExists('reminder_job_run_logs', 'whatsapp_delivered_at')) {
                Schema::table('reminder_job_run_logs', function (Blueprint $table) {
                    $table->dropColumn('whatsapp_delivered_at');
                });
            }
            if ($this->indexExists('reminder_job_run_logs', 'reminder_logs_wamid_idx')) {
                Schema::table('reminder_job_run_logs', function (Blueprint $table) {
                    $table->dropIndex('reminder_logs_wamid_idx');
                });
            }
            if ($this->columnExists('reminder_job_run_logs', 'whatsapp_message_id')) {
                Schema::table('reminder_job_run_logs', function (Blueprint $table) {
                    $table->dropColumn('whatsapp_message_id');
                });
            }
        }
    }
};
