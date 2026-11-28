<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('movimientos_inventario')) {
            return;
        }

        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            if (Schema::hasColumn('movimientos_inventario', 'codigo_lote')) {
                DB::statement(
                    'ALTER TABLE movimientos_inventario ALTER COLUMN codigo_lote TYPE VARCHAR(50) USING codigo_lote::text'
                );
            } else {
                Schema::table('movimientos_inventario', function (Blueprint $table) {
                    $table->string('codigo_lote', 50)->nullable()->index();
                });
            }

            DB::statement(
                'CREATE SEQUENCE IF NOT EXISTS movimientos_inventario_lote_seq START WITH 1 INCREMENT BY 1'
            );

            // Sincronizar la secuencia si ya existen registros con formato TRA-XXXXXX
            $maxNum = DB::selectOne("
                SELECT COALESCE(
                    MAX(CAST(SUBSTRING(codigo_lote FROM '^TRA-([0-9]+)$') AS BIGINT)),
                    0
                ) AS max_num
                FROM movimientos_inventario
                WHERE codigo_lote ~ '^TRA-[0-9]+$'
            ")->max_num ?? 0;

            if ((int) $maxNum > 0) {
                DB::statement(
                    'SELECT setval(\'movimientos_inventario_lote_seq\', ?, true)',
                    [(int) $maxNum]
                );
            }
        } else {
            Schema::table('movimientos_inventario', function (Blueprint $table) {
                $table->string('codigo_lote', 50)->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP SEQUENCE IF EXISTS movimientos_inventario_lote_seq');
        }
    }
};
