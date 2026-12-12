<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('prestamos_clientes')) {
            Schema::create('prestamos_clientes', function (Blueprint $table) {
                $table->id();
                $table->string('numero', 30)->unique();
                $table->foreignId('cliente_id')->constrained('clientes')->restrictOnDelete();
                $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
                $table->foreignId('turno_islero_id')->nullable()->constrained('turnos_islero')->restrictOnDelete();
                $table->foreignId('caja_id')->nullable()->constrained('cajas')->restrictOnDelete();
                $table->string('medio_pago', 30)->default('efectivo');
                $table->decimal('valor_original', 14, 2);
                $table->decimal('saldo_pendiente', 14, 2);
                $table->string('estado', 20)->default('pendiente'); // pendiente | parcial | pagado | anulado
                $table->text('observacion')->nullable();
                $table->timestamp('fecha_prestamo')->useCurrent();
                $table->timestamp('fecha_anulacion')->nullable();
                $table->foreignId('user_anulacion_id')->nullable()->constrained('users')->restrictOnDelete();
                $table->text('motivo_anulacion')->nullable();
                $table->timestamps();

                $table->index(['cliente_id', 'estado']);
                $table->index(['turno_islero_id', 'estado']);
                $table->index('fecha_prestamo');
            });
        }

        if (!Schema::hasTable('aplicaciones_abono_prestamo')) {
            Schema::create('aplicaciones_abono_prestamo', function (Blueprint $table) {
                $table->id();
                $table->foreignId('abono_cartera_id')->constrained('abonos_cartera')->cascadeOnDelete();
                $table->foreignId('prestamo_cliente_id')->constrained('prestamos_clientes')->restrictOnDelete();
                $table->decimal('valor_aplicado', 14, 2);
                $table->timestamps();

                $table->index('abono_cartera_id');
                $table->index('prestamo_cliente_id');
            });
        }

        if (Schema::hasTable('turnos_islero') && !Schema::hasColumn('turnos_islero', 'total_prestamos')) {
            Schema::table('turnos_islero', function (Blueprint $table) {
                $table->decimal('total_prestamos', 14, 2)->default(0)->after('total_creditos');
            });
        }

        // Registrar permisos nuevos (guard sanctum) sin quemar roles en el código
        if (Schema::hasTable('permissions') && Schema::hasTable('roles')) {
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            $newPermissions = [
                'registrar_prestamos_cliente',
                'registrar_prestamos_desde_caja',
                'anular_prestamos_cliente',
            ];

            foreach ($newPermissions as $permName) {
                Permission::firstOrCreate([
                    'name' => $permName,
                    'guard_name' => 'sanctum',
                ]);
            }

            $adminRole = Role::where('name', 'admin')->where('guard_name', 'sanctum')->first();
            if ($adminRole) {
                $adminRole->givePermissionTo($newPermissions);
            }

            $isleroRole = Role::where('name', 'islero')->where('guard_name', 'sanctum')->first();
            if ($isleroRole) {
                $isleroRole->givePermissionTo(['registrar_prestamos_cliente']);
            }

            $vendedorRole = Role::where('name', 'vendedor')->where('guard_name', 'sanctum')->first();
            if ($vendedorRole) {
                $vendedorRole->givePermissionTo(['registrar_prestamos_cliente']);
            }

            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('turnos_islero') && Schema::hasColumn('turnos_islero', 'total_prestamos')) {
            Schema::table('turnos_islero', function (Blueprint $table) {
                $table->dropColumn('total_prestamos');
            });
        }

        Schema::dropIfExists('aplicaciones_abono_prestamo');
        Schema::dropIfExists('prestamos_clientes');
    }
};
