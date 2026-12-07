<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Cambia la llave foránea appointments.service_id de ON DELETE CASCADE a RESTRICT
     * para impedir que la eliminación de un tratamiento borre en silencio citas registradas.
     */
    public function up(): void
    {
        if (! Schema::hasTable('appointments') || ! Schema::hasTable('services')) {
            return;
        }

        $driver = DB::getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            return;
        }

        $constraint = DB::selectOne("
            SELECT CONSTRAINT_NAME
            FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'appointments'
              AND COLUMN_NAME = 'service_id'
              AND REFERENCED_TABLE_NAME = 'services'
            LIMIT 1
        ");

        if ($constraint && ! empty($constraint->CONSTRAINT_NAME)) {
            Schema::table('appointments', function (Blueprint $table) use ($constraint) {
                $table->dropForeign($constraint->CONSTRAINT_NAME);
            });
        }

        Schema::table('appointments', function (Blueprint $table) {
            $table->foreign('service_id', 'appointments_service_id_foreign')
                ->references('id')
                ->on('services')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('appointments') || ! Schema::hasTable('services')) {
            return;
        }

        $driver = DB::getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            return;
        }

        $constraint = DB::selectOne("
            SELECT CONSTRAINT_NAME
            FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'appointments'
              AND COLUMN_NAME = 'service_id'
              AND REFERENCED_TABLE_NAME = 'services'
            LIMIT 1
        ");

        if ($constraint && ! empty($constraint->CONSTRAINT_NAME)) {
            Schema::table('appointments', function (Blueprint $table) use ($constraint) {
                $table->dropForeign($constraint->CONSTRAINT_NAME);
            });
        }

        Schema::table('appointments', function (Blueprint $table) {
            $table->foreign('service_id', 'appointments_service_id_foreign')
                ->references('id')
                ->on('services')
                ->cascadeOnDelete();
        });
    }
};
