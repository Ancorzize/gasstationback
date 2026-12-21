<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('turnos_islero', 'fecha_solicitud_cierre')) {
            Schema::table('turnos_islero', function (Blueprint $table) {
                $table->timestamp('fecha_solicitud_cierre')->nullable()->after('fecha_apertura');
                $table->index('fecha_solicitud_cierre', 'idx_turnos_islero_fecha_solicitud_cierre');
            });
        }

        // Backfill histórico: para turnos ya cerrados o pendientes de cierre sin fecha_solicitud_cierre,
        // asignar la misma fecha_apertura del turno (día trabajado por el islero).
        DB::statement("
            UPDATE turnos_islero
            SET fecha_solicitud_cierre = fecha_apertura
            WHERE fecha_solicitud_cierre IS NULL
              AND estado IN ('pendiente_cierre', 'cerrado')
        ");

        // Sincronizar histórico en movimientos_sobrantes_faltantes para que los faltantes/sobrantes
        // queden con la fecha en que el islero cerró el turno y no con la fecha de aprobación del admin.
        if (Schema::hasTable('movimientos_sobrantes_faltantes')) {
            $driver = DB::getDriverName();

            if ($driver === 'pgsql') {
                DB::statement("
                    UPDATE movimientos_sobrantes_faltantes AS m
                    SET fecha_movimiento = COALESCE(t.fecha_solicitud_cierre, t.fecha_apertura)
                    FROM turnos_islero AS t
                    WHERE m.turno_islero_id = t.id
                      AND m.tipo IN ('faltante', 'sobrante')
                ");
            } else {
                DB::statement("
                    UPDATE movimientos_sobrantes_faltantes m
                    INNER JOIN turnos_islero t ON m.turno_islero_id = t.id
                    SET m.fecha_movimiento = COALESCE(t.fecha_solicitud_cierre, t.fecha_apertura)
                    WHERE m.tipo IN ('faltante', 'sobrante')
                ");
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('turnos_islero', 'fecha_solicitud_cierre')) {
            Schema::table('turnos_islero', function (Blueprint $table) {
                $table->dropIndex('idx_turnos_islero_fecha_solicitud_cierre');
                $table->dropColumn('fecha_solicitud_cierre');
            });
        }
    }
};
