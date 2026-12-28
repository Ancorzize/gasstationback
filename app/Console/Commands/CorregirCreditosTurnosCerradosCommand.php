<?php

namespace App\Console\Commands;

use App\Models\MovimientoSobranteFaltante;
use App\Models\TurnoIslero;
use App\Modules\Cartera\Application\Services\SobrantesFaltantesService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CorregirCreditosTurnosCerradosCommand extends Command
{
    protected $signature = 'cartera:corregir-creditos-turnos
                            {--dry-run : Simula los ajustes sin escribir en la base de datos}';

    protected $description = 'Corrige turnos cerrados donde total_creditos no incluyó ventas a crédito abonadas antes de aprobar el cierre, y recalcula el kardex de Sobrantes y Faltantes.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $afectados = DB::select("
            SELECT t.id AS turno_id,
                   t.user_id,
                   u.name AS islero,
                   t.fecha_apertura,
                   t.fecha_cierre,
                   t.total_creditos AS creditos_guardados,
                   COALESCE(SUM(GREATEST(v.total - v.total_pagado, 0)), 0) AS creditos_reales,
                   t.total_recaudo_esperado,
                   t.total_sistema,
                   t.total_reportado,
                   t.balance_final
            FROM turnos_islero t
            LEFT JOIN users u ON u.id = t.user_id
            LEFT JOIN ventas v ON v.turno_islero_id = t.id
                              AND v.estado = 'confirmada'
                              AND (v.tipo_venta = 'credito' OR (v.total - v.total_pagado) > 0)
            WHERE t.estado = 'cerrado'
            GROUP BY t.id, t.user_id, u.name, t.fecha_apertura, t.fecha_cierre,
                     t.total_creditos, t.total_recaudo_esperado, t.total_sistema,
                     t.total_reportado, t.balance_final
            HAVING ABS(t.total_creditos - COALESCE(SUM(GREATEST(v.total - v.total_pagado, 0)), 0)) > 1
            ORDER BY t.id ASC
        ");

        if (empty($afectados)) {
            $this->info('No se encontraron turnos cerrados con diferencias en total_creditos. Todo está cuadrado.');
            return self::SUCCESS;
        }

        $this->info(($dryRun ? '[DRY-RUN] ' : '') . 'Turnos cerrados a corregir: ' . count($afectados));

        $filasTabla = [];
        $usuariosARecalcular = [];

        foreach ($afectados as $row) {
            $turnoId = (int) $row->turno_id;
            $userId = (int) $row->user_id;
            $creditosGuardados = round((float) $row->creditos_guardados, 2);
            $creditosReales = round((float) $row->creditos_reales, 2);
            $diff = round($creditosReales - $creditosGuardados, 2);

            $nuevoRecaudoEsperado = round((float) $row->total_recaudo_esperado - $diff, 2);
            $nuevoTotalSistema = round((float) $row->total_sistema - $diff, 2);
            $nuevoBalanceFinal = round((float) $row->total_reportado - $nuevoRecaudoEsperado, 2);

            $filasTabla[] = [
                '#' . $turnoId,
                $row->islero ?? "Usuario #{$userId}",
                '$' . number_format($creditosGuardados, 2, ',', '.'),
                '$' . number_format($creditosReales, 2, ',', '.'),
                '$' . number_format((float) $row->balance_final, 2, ',', '.'),
                '$' . number_format($nuevoBalanceFinal, 2, ',', '.'),
            ];

            if ($dryRun) {
                continue;
            }

            DB::transaction(function () use (
                $turnoId,
                $userId,
                $creditosReales,
                $nuevoRecaudoEsperado,
                $nuevoTotalSistema,
                $nuevoBalanceFinal
            ) {
                $turno = TurnoIslero::lockForUpdate()->findOrFail($turnoId);

                $turno->update([
                    'total_creditos' => $creditosReales,
                    'total_recaudo_esperado' => $nuevoRecaudoEsperado,
                    'total_sistema' => $nuevoTotalSistema,
                    'balance_final' => $nuevoBalanceFinal,
                ]);

                // Actualizar o eliminar el movimiento de sobrante/faltante de este turno
                $mov = MovimientoSobranteFaltante::query()
                    ->where('turno_islero_id', $turnoId)
                    ->whereIn('tipo', ['faltante', 'sobrante'])
                    ->lockForUpdate()
                    ->first();

                $tolerancia = SobrantesFaltantesService::TOLERANCIA_PESOS;
                $dentroTolerancia = $nuevoBalanceFinal > -$tolerancia && $nuevoBalanceFinal < $tolerancia;

                if ($dentroTolerancia) {
                    if ($mov) {
                        $mov->delete();
                    }
                } else {
                    $esFaltante = $nuevoBalanceFinal <= -$tolerancia;
                    $nuevoTipo = $esFaltante ? 'faltante' : 'sobrante';
                    $nuevoValor = round(abs($nuevoBalanceFinal), 2);
                    $nuevoEfecto = $esFaltante ? $nuevoValor : -$nuevoValor;
                    $etiqueta = $esFaltante ? 'Faltante' : 'Sobrante';
                    $obs = "{$etiqueta} en cierre aprobado del turno #{$turnoId} (corregido por crédito abonado antes del cierre)";

                    if ($mov) {
                        $mov->update([
                            'tipo' => $nuevoTipo,
                            'valor' => $nuevoValor,
                            'efecto_saldo' => $nuevoEfecto,
                            'observacion' => $obs,
                        ]);
                    } else {
                        MovimientoSobranteFaltante::create([
                            'user_id' => $userId,
                            'turno_islero_id' => $turnoId,
                            'tipo' => $nuevoTipo,
                            'valor' => $nuevoValor,
                            'efecto_saldo' => $nuevoEfecto,
                            'saldo_anterior' => 0,
                            'saldo_nuevo' => 0,
                            'caja_id' => null,
                            'medio_pago' => null,
                            'observacion' => $obs,
                            'registrado_por' => null,
                            'fecha_movimiento' => $turno->fecha_solicitud_cierre ?? $turno->fecha_apertura ?? $turno->fecha_cierre ?? now(),
                        ]);
                    }
                }
            });

            $usuariosARecalcular[$userId] = $row->islero ?? "Usuario #{$userId}";
        }

        $this->table(
            ['Turno', 'Islero', 'Crédito Antes', 'Crédito Real', 'Balance Antes', 'Balance Corregido'],
            $filasTabla
        );

        if (!$dryRun) {
            foreach ($usuariosARecalcular as $uid => $nombre) {
                $saldoFinal = $this->recalcularKardexEmpleado($uid);
                $this->info("Kardex recalculado para {$nombre} (ID {$uid}) → Nuevo saldo actual: $" . number_format($saldoFinal, 2, ',', '.'));
            }

            \App\Modules\Dashboard\Application\Services\DashboardService::invalidateCache();
            $this->info('Corrección completada exitosamente.');
        } else {
            $this->warn('Modo --dry-run activo: no se escribió ningún cambio en la base de datos.');
        }

        return self::SUCCESS;
    }

    protected function recalcularKardexEmpleado(int $userId): float
    {
        return DB::transaction(function () use ($userId) {
            $movs = MovimientoSobranteFaltante::query()
                ->where('user_id', $userId)
                ->orderBy('fecha_movimiento', 'asc')
                ->orderBy('id', 'asc')
                ->lockForUpdate()
                ->get();

            $saldo = 0.0;
            foreach ($movs as $mov) {
                $saldoAnterior = round($saldo, 2);
                $saldoNuevo = round($saldoAnterior + (float) $mov->efecto_saldo, 2);

                if (
                    round((float) $mov->saldo_anterior, 2) !== $saldoAnterior ||
                    round((float) $mov->saldo_nuevo, 2) !== $saldoNuevo
                ) {
                    $mov->update([
                        'saldo_anterior' => $saldoAnterior,
                        'saldo_nuevo' => $saldoNuevo,
                    ]);
                }

                $saldo = $saldoNuevo;
            }

            return round($saldo, 2);
        });
    }
}
