<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use App\Models\DashboardWidget;
use App\Models\DashboardWidgetRole;
use Spatie\Permission\Models\Role;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('dashboard_widget_users')) {
            Schema::create('dashboard_widget_users', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('dashboard_widget_id')->constrained('dashboard_widgets')->cascadeOnDelete();
                $table->boolean('visible')->default(true);
                $table->integer('orden')->default(0);
                $table->integer('ancho')->default(4); // 4 (3x), 6 (2x), 12 (1x)
                $table->timestamps();

                $table->unique(['user_id', 'dashboard_widget_id'], 'dash_widget_user_unique');
                $table->index(['user_id', 'orden']);
            });
        }

        if (Schema::hasTable('dashboard_widgets')) {
            $newWidgets = [
                [
                    'codigo' => 'ventas_combustible',
                    'nombre' => 'Ventas Combustible (Turnos)',
                    'tipo' => 'card',
                    'categoria' => 'ventas',
                    'icono' => 'fuel',
                    'color' => 'amber',
                    'ancho' => 4,
                    'alto' => 1,
                    'descripcion' => 'Total de ventas físicas de combustible según lecturas de turnos cerrados en el rango de fechas.',
                    'is_active' => true,
                ],
                [
                    'codigo' => 'ventas_lubricantes',
                    'nombre' => 'Ventas Lubricantes (POS)',
                    'tipo' => 'card',
                    'categoria' => 'ventas',
                    'icono' => 'droplets',
                    'color' => 'blue',
                    'ancho' => 4,
                    'alto' => 1,
                    'descripcion' => 'Total de ventas confirmadas de lubricantes y tienda (POS) en el rango de fechas.',
                    'is_active' => true,
                ],
                [
                    'codigo' => 'deuda_compras_proveedores',
                    'nombre' => 'Deuda Total Compras',
                    'tipo' => 'card',
                    'categoria' => 'compras',
                    'icono' => 'truck',
                    'color' => 'rose',
                    'ancho' => 4,
                    'alto' => 1,
                    'descripcion' => 'Saldo total pendiente por pagar a proveedores (compras confirmadas y saldos iniciales).',
                    'is_active' => true,
                ],
                [
                    'codigo' => 'prestamos_clientes',
                    'nombre' => 'Préstamos a Clientes',
                    'tipo' => 'card',
                    'categoria' => 'cartera',
                    'icono' => 'hand-coins',
                    'color' => 'orange',
                    'ancho' => 4,
                    'alto' => 1,
                    'descripcion' => 'Total de préstamos entregados a clientes en el periodo y saldo pendiente actual.',
                    'is_active' => true,
                ],
                [
                    'codigo' => 'sobrantes_faltantes_empleados',
                    'nombre' => 'Sobrantes y Faltantes',
                    'tipo' => 'card',
                    'categoria' => 'cartera',
                    'icono' => 'scale',
                    'color' => 'violet',
                    'ancho' => 4,
                    'alto' => 1,
                    'descripcion' => 'Saldo neto acumulado de sobrantes y faltantes de empleados (cartera empleados).',
                    'is_active' => true,
                ],
            ];

            $adminRole = Schema::hasTable('roles')
                ? Role::where('name', 'admin')->where('guard_name', 'sanctum')->first()
                : null;

            $maxOrden = $adminRole && Schema::hasTable('dashboard_widget_roles')
                ? (int) DashboardWidgetRole::where('role_id', $adminRole->id)->max('orden')
                : 0;

            foreach ($newWidgets as $wData) {
                $widget = DashboardWidget::firstOrCreate(
                    ['codigo' => $wData['codigo']],
                    $wData
                );

                if ($adminRole && Schema::hasTable('dashboard_widget_roles')) {
                    $existsRole = DashboardWidgetRole::where('role_id', $adminRole->id)
                        ->where('dashboard_widget_id', $widget->id)
                        ->exists();

                    if (!$existsRole) {
                        $maxOrden++;
                        DashboardWidgetRole::create([
                            'role_id' => $adminRole->id,
                            'dashboard_widget_id' => $widget->id,
                            'visible' => true,
                            'orden' => $maxOrden,
                        ]);
                    }
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('dashboard_widget_users');
    }
};
