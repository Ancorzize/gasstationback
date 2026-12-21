<?php

namespace App\Modules\Cartera\Application\Services;

use App\Models\Caja;
use App\Models\MovimientoCaja;
use App\Models\MovimientoSobranteFaltante;
use App\Models\TurnoIslero;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

class SobrantesFaltantesService
{
    /**
     * Tolerancia de redondeo en pesos (COP):
     * - Faltante: balance_final <= -100
     * - Sobrante: balance_final >= 100
     * - Entre -99.99 y +99.99: no registra movimiento.
     */
    public const TOLERANCIA_PESOS = 100.0;

    /**
     * Registra automáticamente el sobrante o faltante al aprobar un cierre de turno.
     * Es idempotente: si ya existe un movimiento automático para ese turno, no duplica.
     */
    public function registrarDesdeCierreTurno(
        TurnoIslero $turno,
        ?int $aprobadoPorId = null,
        ?string $fechaMovimiento = null
    ): ?MovimientoSobranteFaltante {
        $balanceFinal = round((float) ($turno->balance_final ?? 0), 2);

        if ($balanceFinal > -self::TOLERANCIA_PESOS && $balanceFinal < self::TOLERANCIA_PESOS) {
            return null;
        }

        $existe = MovimientoSobranteFaltante::query()
            ->where('turno_islero_id', $turno->id)
            ->whereIn('tipo', ['faltante', 'sobrante'])
            ->exists();

        if ($existe) {
            return null;
        }

        $esFaltante = $balanceFinal <= -self::TOLERANCIA_PESOS;
        $tipo = $esFaltante ? 'faltante' : 'sobrante';
        $valor = round(abs($balanceFinal), 2);
        // Faltante suma a la deuda (+valor); Sobrante resta de la deuda / genera saldo a favor (-valor)
        $efectoSaldo = $esFaltante ? $valor : -$valor;

        return DB::transaction(function () use ($turno, $tipo, $valor, $efectoSaldo, $aprobadoPorId, $fechaMovimiento) {
            $saldoAnterior = $this->obtenerSaldoActualConBloqueo((int) $turno->user_id);
            $saldoNuevo = round($saldoAnterior + $efectoSaldo, 2);

            $etiqueta = $tipo === 'faltante' ? 'Faltante' : 'Sobrante';
            $obs = "{$etiqueta} en cierre aprobado del turno #{$turno->id}";

            return MovimientoSobranteFaltante::create([
                'user_id' => $turno->user_id,
                'turno_islero_id' => $turno->id,
                'tipo' => $tipo,
                'valor' => $valor,
                'efecto_saldo' => $efectoSaldo,
                'saldo_anterior' => $saldoAnterior,
                'saldo_nuevo' => $saldoNuevo,
                'caja_id' => null,
                'medio_pago' => null,
                'observacion' => $obs,
                'registrado_por' => $aprobadoPorId,
                'fecha_movimiento' => $fechaMovimiento
                    ?? $turno->fecha_solicitud_cierre
                    ?? $turno->fecha_apertura
                    ?? $turno->fecha_cierre
                    ?? now(),
            ]);
        });
    }

    /**
     * Resumen general de cartera de empleados (KPIs globales + consolidado por empleado).
     */
    public function resumenGeneral(array $filters = []): array
    {
        $query = MovimientoSobranteFaltante::query()->with('empleado');

        if (!empty($filters['fecha_desde'])) {
            $query->whereDate('fecha_movimiento', '>=', $filters['fecha_desde']);
        }

        if (!empty($filters['fecha_hasta'])) {
            $query->whereDate('fecha_movimiento', '<=', $filters['fecha_hasta']);
        }

        if (!empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->whereHas('empleado', function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $movimientos = $query->orderBy('fecha_movimiento')->orderBy('id')->get();

        $porEmpleado = [];

        foreach ($movimientos as $mov) {
            $uid = (int) $mov->user_id;
            if (!isset($porEmpleado[$uid])) {
                $porEmpleado[$uid] = [
                    'user_id' => $uid,
                    'nombre' => $mov->empleado?->name ?? "Usuario #{$uid}",
                    'email' => $mov->empleado?->email ?? '',
                    'cantidad_faltantes' => 0,
                    'cantidad_sobrantes' => 0,
                    'total_faltantes' => 0.0,
                    'total_sobrantes' => 0.0,
                    'total_abonos_caja' => 0.0,
                    'total_descuentos_nomina' => 0.0,
                    'total_ajustes_favor' => 0.0,
                    'total_ajustes_cargo' => 0.0,
                    'saldo_actual' => 0.0,
                    'ultimo_movimiento' => null,
                ];
            }

            $val = (float) $mov->valor;
            $efecto = (float) $mov->efecto_saldo;

            match ($mov->tipo) {
                'faltante' => (function () use (&$porEmpleado, $uid, $val) {
                    $porEmpleado[$uid]['cantidad_faltantes']++;
                    $porEmpleado[$uid]['total_faltantes'] += $val;
                })(),
                'sobrante' => (function () use (&$porEmpleado, $uid, $val) {
                    $porEmpleado[$uid]['cantidad_sobrantes']++;
                    $porEmpleado[$uid]['total_sobrantes'] += $val;
                })(),
                'abono_caja' => $porEmpleado[$uid]['total_abonos_caja'] += $val,
                'descuento_nomina' => $porEmpleado[$uid]['total_descuentos_nomina'] += $val,
                'ajuste_favor' => $porEmpleado[$uid]['total_ajustes_favor'] += $val,
                'ajuste_cargo' => $porEmpleado[$uid]['total_ajustes_cargo'] += $val,
                default => null,
            };

            $porEmpleado[$uid]['saldo_actual'] = round($porEmpleado[$uid]['saldo_actual'] + $efecto, 2);
            $porEmpleado[$uid]['ultimo_movimiento'] = $mov->fecha_movimiento?->toISOString();
        }

        // Redondear totales y ordenar de mayor deuda a menor (saldo a favor al final)
        $empleados = collect(array_values($porEmpleado))
            ->map(function ($emp) {
                $emp['total_faltantes'] = round($emp['total_faltantes'], 2);
                $emp['total_sobrantes'] = round($emp['total_sobrantes'], 2);
                $emp['total_abonos_caja'] = round($emp['total_abonos_caja'], 2);
                $emp['total_descuentos_nomina'] = round($emp['total_descuentos_nomina'], 2);
                $emp['total_ajustes_favor'] = round($emp['total_ajustes_favor'], 2);
                $emp['total_ajustes_cargo'] = round($emp['total_ajustes_cargo'], 2);
                $emp['total_pagado_descontado'] = round(
                    $emp['total_abonos_caja'] + $emp['total_descuentos_nomina'] + $emp['total_ajustes_favor'],
                    2
                );
                $emp['saldo_actual'] = round($emp['saldo_actual'], 2);
                return $emp;
            })
            ->sortByDesc('saldo_actual')
            ->values();

        return [
            'kpis' => [
                'total_faltantes' => round((float) $empleados->sum('total_faltantes'), 2),
                'total_sobrantes' => round((float) $empleados->sum('total_sobrantes'), 2),
                'total_abonos_caja' => round((float) $empleados->sum('total_abonos_caja'), 2),
                'total_descuentos_nomina' => round((float) $empleados->sum('total_descuentos_nomina'), 2),
                'total_pagado_descontado' => round((float) $empleados->sum('total_pagado_descontado'), 2),
                'saldo_neto_total' => round((float) $empleados->sum('saldo_actual'), 2),
                'empleados_con_deuda' => $empleados->filter(fn ($e) => $e['saldo_actual'] > 0)->count(),
                'empleados_a_favor' => $empleados->filter(fn ($e) => $e['saldo_actual'] < 0)->count(),
                'empleados_al_dia' => $empleados->filter(fn ($e) => abs($e['saldo_actual']) < 0.01)->count(),
            ],
            'empleados' => $empleados,
        ];
    }

    /**
     * Histórico detallado (Kardex) de un empleado específico.
     */
    public function historicoEmpleado(int $userId, array $filters = []): array
    {
        $empleado = User::find($userId);
        if (!$empleado) {
            throw new HttpException(404, 'Empleado / usuario no encontrado.');
        }

        $query = MovimientoSobranteFaltante::query()
            ->with([
                'turnoIslero.estacion',
                'caja',
                'registradoPor',
            ])
            ->where('user_id', $userId);

        if (!empty($filters['tipo'])) {
            $query->where('tipo', $filters['tipo']);
        }

        if (!empty($filters['fecha_desde'])) {
            $query->whereDate('fecha_movimiento', '>=', $filters['fecha_desde']);
        }

        if (!empty($filters['fecha_hasta'])) {
            $query->whereDate('fecha_movimiento', '<=', $filters['fecha_hasta']);
        }

        $movimientos = $query
            ->orderByDesc('fecha_movimiento')
            ->orderByDesc('id')
            ->get();

        // Saldo actual global del empleado (sin filtros de fecha, siempre es su deuda real)
        $saldoActual = round(
            (float) MovimientoSobranteFaltante::query()
                ->where('user_id', $userId)
                ->sum('efecto_saldo'),
            2
        );

        $totalFaltantes = round(
            (float) MovimientoSobranteFaltante::query()
                ->where('user_id', $userId)
                ->where('tipo', 'faltante')
                ->sum('valor'),
            2
        );

        $totalSobrantes = round(
            (float) MovimientoSobranteFaltante::query()
                ->where('user_id', $userId)
                ->where('tipo', 'sobrante')
                ->sum('valor'),
            2
        );

        $totalPagadoDescontado = round(
            (float) MovimientoSobranteFaltante::query()
                ->where('user_id', $userId)
                ->whereIn('tipo', ['abono_caja', 'descuento_nomina', 'ajuste_favor'])
                ->sum('valor'),
            2
        );

        return [
            'empleado' => [
                'id' => $empleado->id,
                'name' => $empleado->name,
                'email' => $empleado->email,
            ],
            'resumen' => [
                'saldo_actual' => $saldoActual,
                'total_faltantes' => $totalFaltantes,
                'total_sobrantes' => $totalSobrantes,
                'total_pagado_descontado' => $totalPagadoDescontado,
            ],
            'movimientos' => $movimientos->map(function ($m) {
                return [
                    'id' => $m->id,
                    'user_id' => $m->user_id,
                    'turno_islero_id' => $m->turno_islero_id,
                    'estacion_nombre' => $m->turnoIslero?->estacion?->nombre,
                    'tipo' => $m->tipo,
                    'valor' => round((float) $m->valor, 2),
                    'efecto_saldo' => round((float) $m->efecto_saldo, 2),
                    'saldo_anterior' => round((float) $m->saldo_anterior, 2),
                    'saldo_nuevo' => round((float) $m->saldo_nuevo, 2),
                    'caja_id' => $m->caja_id,
                    'caja_nombre' => $m->caja?->nombre,
                    'medio_pago' => $m->medio_pago,
                    'observacion' => $m->observacion,
                    'registrado_por' => $m->registradoPor ? [
                        'id' => $m->registradoPor->id,
                        'name' => $m->registradoPor->name,
                    ] : null,
                    'fecha_movimiento' => $m->fecha_movimiento,
                ];
            })->values(),
        ];
    }

    /**
     * Registra un pago a caja, descuento por nómina o ajuste administrativo para un empleado.
     * Independiente del módulo de cartera de clientes.
     */
    public function registrarMovimientoManual(array $data, User $admin): MovimientoSobranteFaltante
    {
        return DB::transaction(function () use ($data, $admin) {
            $empleado = User::find((int) $data['user_id']);
            if (!$empleado) {
                throw new HttpException(404, 'Empleado / usuario no encontrado.');
            }

            $tipo = (string) $data['tipo'];
            $tiposPermitidos = ['abono_caja', 'descuento_nomina', 'ajuste_favor', 'ajuste_cargo'];
            if (!in_array($tipo, $tiposPermitidos, true)) {
                throw new HttpException(422, 'Tipo de movimiento inválido.');
            }

            $valor = round((float) ($data['valor'] ?? 0), 2);
            if ($valor <= 0) {
                throw new HttpException(422, 'El valor debe ser mayor a cero.');
            }

            $observacion = trim((string) ($data['observacion'] ?? ''));
            if (in_array($tipo, ['ajuste_favor', 'ajuste_cargo'], true) && $observacion === '') {
                throw new HttpException(422, 'Debe indicar una observación/motivo para los ajustes administrativos.');
            }

            $caja = null;
            $medioPago = null;

            if ($tipo === 'abono_caja') {
                if (empty($data['caja_id'])) {
                    throw new HttpException(422, 'Debe seleccionar una caja abierta para registrar el abono.');
                }

                $caja = Caja::query()->find((int) $data['caja_id']);
                if (!$caja) {
                    throw new HttpException(422, 'La caja seleccionada no existe.');
                }

                if ($caja->estado !== 'abierta') {
                    throw new HttpException(422, 'La caja seleccionada no se encuentra abierta.');
                }

                if ($caja->tipo_caja === 'efectivo') {
                    $medioPago = 'efectivo';
                } else {
                    $medioSolicitado = (string) ($data['medio_pago'] ?? 'transferencia');
                    $medioPago = in_array($medioSolicitado, ['transferencia', 'qr', 'datafono', 'consignacion'], true)
                        ? $medioSolicitado
                        : 'transferencia';
                }
            }

            $efectoSaldo = $tipo === 'ajuste_cargo' ? $valor : -$valor;
            $saldoAnterior = $this->obtenerSaldoActualConBloqueo($empleado->id);
            $saldoNuevo = round($saldoAnterior + $efectoSaldo, 2);

            $descripcionDefecto = match ($tipo) {
                'abono_caja' => "Abono a faltantes de {$empleado->name}",
                'descuento_nomina' => "Descuento por nómina a {$empleado->name}",
                'ajuste_favor' => "Ajuste administrativo a favor de {$empleado->name}",
                'ajuste_cargo' => "Ajuste administrativo (cargo) a {$empleado->name}",
            };

            $movimiento = MovimientoSobranteFaltante::create([
                'user_id' => $empleado->id,
                'turno_islero_id' => null,
                'tipo' => $tipo,
                'valor' => $valor,
                'efecto_saldo' => $efectoSaldo,
                'saldo_anterior' => $saldoAnterior,
                'saldo_nuevo' => $saldoNuevo,
                'caja_id' => $caja?->id,
                'medio_pago' => $medioPago,
                'observacion' => $observacion !== '' ? $observacion : $descripcionDefecto,
                'registrado_por' => $admin->id,
                'fecha_movimiento' => now(),
            ]);

            if ($tipo === 'abono_caja' && $caja) {
                MovimientoCaja::create([
                    'caja_id' => $caja->id,
                    'tipo_movimiento' => 'ingreso',
                    'categoria_movimiento' => 'abono_faltante_islero',
                    'origen_modulo' => 'sobrantes_faltantes',
                    'origen_id' => $movimiento->id,
                    'medio_pago' => $medioPago,
                    'monto' => $valor,
                    'descripcion' => "Abono faltante empleado {$empleado->name}" . ($observacion !== '' ? " ({$observacion})" : ''),
                    'user_id' => $admin->id,
                    'fecha_movimiento' => now(),
                ]);
            }

            return $movimiento->fresh()->load(['empleado', 'caja', 'registradoPor']);
        });
    }

    protected function obtenerSaldoActualConBloqueo(int $userId): float
    {
        // Bloquear fila del usuario para serializar cálculos de saldo concurrentes
        User::query()->where('id', $userId)->lockForUpdate()->first();

        return round(
            (float) MovimientoSobranteFaltante::query()
                ->where('user_id', $userId)
                ->sum('efecto_saldo'),
            2
        );
    }
}
