<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Cambia la llave foránea appointments.service_id de ON DELETE CASCADE a RESTRICT
     * de forma idempotente y segura ante ejecuciones concurrentes de contenedores.
     */
    public function up(): void
    {
        $this->replaceServiceForeignKey('RESTRICT');
    }

    public function down(): void
    {
        $this->replaceServiceForeignKey('CASCADE');
    }

    private function replaceServiceForeignKey(string $deleteRule): void
    {
        if (! Schema::hasTable('appointments') || ! Schema::hasTable('services')) {
            return;
        }

        $driver = DB::getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            return;
        }

        $constraints = DB::select("
            SELECT kcu.CONSTRAINT_NAME AS constraint_name,
                   rc.DELETE_RULE AS delete_rule
            FROM information_schema.KEY_COLUMN_USAGE kcu
            INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS rc
                ON rc.CONSTRAINT_SCHEMA = kcu.TABLE_SCHEMA
               AND rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME
               AND rc.TABLE_NAME = kcu.TABLE_NAME
            WHERE kcu.TABLE_SCHEMA = DATABASE()
              AND kcu.TABLE_NAME = 'appointments'
              AND kcu.COLUMN_NAME = 'service_id'
              AND kcu.REFERENCED_TABLE_NAME = 'services'
        ");

        $alreadyConfigured = false;

        foreach ($constraints as $constraint) {
            $name = (string) ($constraint->constraint_name ?? '');
            $currentRule = strtoupper((string) ($constraint->delete_rule ?? ''));

            if ($name === '') {
                continue;
            }

            if ($currentRule === strtoupper($deleteRule) && ! $alreadyConfigured) {
                $alreadyConfigured = true;
                continue;
            }

            try {
                DB::statement("ALTER TABLE `appointments` DROP FOREIGN KEY `{$name}`");
            } catch (\Throwable $e) {
                // Ignorar error 1091 si otro contenedor ya eliminó esta FK concurrentemente
                if (! str_contains($e->getMessage(), '1091') && ! str_contains($e->getMessage(), "Can't DROP")) {
                    throw $e;
                }
            }
        }

        if ($alreadyConfigured) {
            return;
        }

        try {
            DB::statement("
                ALTER TABLE `appointments`
                ADD CONSTRAINT `appointments_service_id_foreign`
                FOREIGN KEY (`service_id`) REFERENCES `services` (`id`)
                ON DELETE {$deleteRule}
            ");
        } catch (\Throwable $e) {
            // Ignorar si otro contenedor ya creó la restricción concurrentemente (1826 / 1022 / 1061)
            $msg = $e->getMessage();
            if (
                ! str_contains($msg, '1826')
                && ! str_contains($msg, '1022')
                && ! str_contains($msg, '1061')
                && ! str_contains($msg, 'Duplicate foreign key')
            ) {
                throw $e;
            }
        }
    }
};
