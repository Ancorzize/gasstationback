<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Requerido por PostgreSQL para ejecutar CREATE INDEX CONCURRENTLY sin bloqueos.
     */
    public $withinTransaction = false;

    public function up(): void
    {
        $driver = DB::getDriverName();

        $indexes = [
            // ventas: consultas de cierre, resumen y operaciones filtran por turno_islero_id
            ['table' => 'ventas', 'name' => 'idx_ventas_turno_islero_id', 'columns' => 'turno_islero_id'],
            ['table' => 'ventas', 'name' => 'idx_ventas_turno_estado_origen', 'columns' => 'turno_islero_id, estado, tipo_origen'],

            // inventarios: miBodega() y porBodega() filtran solo por bodega_id
            ['table' => 'inventarios', 'name' => 'idx_inventarios_bodega_id', 'columns' => 'bodega_id'],

            // movimientos_caja: carecía de índices secundarios aparte de la PK
            ['table' => 'movimientos_caja', 'name' => 'idx_movimientos_caja_caja_id', 'columns' => 'caja_id'],
            ['table' => 'movimientos_caja', 'name' => 'idx_movimientos_caja_caja_tipo', 'columns' => 'caja_id, tipo_movimiento'],
            ['table' => 'movimientos_caja', 'name' => 'idx_movimientos_caja_origen', 'columns' => 'origen_modulo, origen_id, categoria_movimiento'],
            ['table' => 'movimientos_caja', 'name' => 'idx_movimientos_caja_fecha', 'columns' => 'fecha_movimiento'],

            // abonos_cartera: consultas de cierre y resumen filtran por turno_islero_id
            ['table' => 'abonos_cartera', 'name' => 'idx_abonos_cartera_turno_islero_id', 'columns' => 'turno_islero_id'],

            // movimientos_inventario: kardex por producto, traslados y ordenamiento temporal
            ['table' => 'movimientos_inventario', 'name' => 'idx_movimientos_inventario_producto_id', 'columns' => 'producto_id'],
            ['table' => 'movimientos_inventario', 'name' => 'idx_movimientos_inventario_bodega_origen', 'columns' => 'bodega_origen_id'],
            ['table' => 'movimientos_inventario', 'name' => 'idx_movimientos_inventario_bodega_destino', 'columns' => 'bodega_destino_id'],
            ['table' => 'movimientos_inventario', 'name' => 'idx_movimientos_inventario_created_at', 'columns' => 'created_at'],
        ];

        foreach ($indexes as $idx) {
            if (!Schema::hasTable($idx['table'])) {
                continue;
            }

            if ($driver === 'pgsql') {
                DB::statement(
                    "CREATE INDEX CONCURRENTLY IF NOT EXISTS {$idx['name']} ON {$idx['table']} ({$idx['columns']})"
                );
            } else {
                DB::statement(
                    "CREATE INDEX IF NOT EXISTS {$idx['name']} ON {$idx['table']} ({$idx['columns']})"
                );
            }
        }
    }

    public function down(): void
    {
        $driver = DB::getDriverName();

        $indexNames = [
            'idx_ventas_turno_islero_id',
            'idx_ventas_turno_estado_origen',
            'idx_inventarios_bodega_id',
            'idx_movimientos_caja_caja_id',
            'idx_movimientos_caja_caja_tipo',
            'idx_movimientos_caja_origen',
            'idx_movimientos_caja_fecha',
            'idx_abonos_cartera_turno_islero_id',
            'idx_movimientos_inventario_producto_id',
            'idx_movimientos_inventario_bodega_origen',
            'idx_movimientos_inventario_bodega_destino',
            'idx_movimientos_inventario_created_at',
        ];

        foreach ($indexNames as $name) {
            if ($driver === 'pgsql') {
                DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$name}");
            } else {
                DB::statement("DROP INDEX IF EXISTS {$name}");
            }
        }
    }
};
