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
        if (!Schema::hasTable('movimientos_sobrantes_faltantes')) {
            Schema::create('movimientos_sobrantes_faltantes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
                $table->foreignId('turno_islero_id')->nullable()->constrained('turnos_islero')->restrictOnDelete();
                $table->string('tipo', 30); // faltante | sobrante | abono_caja | descuento_nomina | ajuste_favor | ajuste_cargo
                $table->decimal('valor', 14, 2); // Magnitud siempre positiva
                $table->decimal('efecto_saldo', 14, 2); // +valor suma deuda, -valor resta deuda / saldo a favor
                $table->decimal('saldo_anterior', 14, 2)->default(0);
                $table->decimal('saldo_nuevo', 14, 2)->default(0);
                $table->foreignId('caja_id')->nullable()->constrained('cajas')->restrictOnDelete();
                $table->string('medio_pago', 30)->nullable();
                $table->text('observacion')->nullable();
                $table->foreignId('registrado_por')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamp('fecha_movimiento')->useCurrent();
                $table->timestamps();

                $table->index(['user_id', 'fecha_movimiento']);
                $table->index(['turno_islero_id', 'tipo']);
                $table->index('tipo');
            });
        }

        // Registrar permisos nuevos (guard sanctum) sin quemar roles en el código
        if (Schema::hasTable('permissions') && Schema::hasTable('roles')) {
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            $newPermissions = [
                'ver_sobrantes_faltantes',
                'gestionar_sobrantes_faltantes',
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

            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('movimientos_sobrantes_faltantes');
    }
};
