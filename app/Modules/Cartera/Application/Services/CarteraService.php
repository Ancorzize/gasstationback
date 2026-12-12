<?php

namespace App\Modules\Cartera\Application\Services;

use App\Models\Cliente;
use App\Models\AbonoCartera;
use App\Models\AnticipoCliente;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\QueryException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use App\Modules\Cartera\Application\DTOs\CreateAbonoCarteraDTO;
use App\Modules\Cartera\Application\Interfaces\CarteraRepositoryInterface;
use App\Modules\Cartera\Application\DTOs\CreateAbonoCarteraDetalleDTO;
use App\Modules\Cartera\Application\DTOs\CreateSaldoInicialCarteraDTO;
use App\Models\SaldoInicialCartera;
use App\Models\PrestamoCliente;
use App\Models\User;
use App\Modules\TurnosIslero\Application\Interfaces\TurnoIsleroRepositoryInterface;

class CarteraService
{
    public function __construct(
        protected CarteraRepositoryInterface $carteraRepository,
        protected TurnoIsleroRepositoryInterface $turnoRepository
    ) {}

    public function resumen(): array
    {
        return $this->carteraRepository->resumen();
    }

    public function paginateMovimientos(array $filters = [], int $perPage = 10)
    {
        return $this->carteraRepository->paginateMovimientos($filters, $perPage);
    }

    public function estadoCuenta(int $clienteId): array
    {
        $cliente = $this->carteraRepository->findClienteById($clienteId);

        if (!$cliente) {
            throw new HttpException(404, 'Cliente no encontrado.');
        }

        $movimientos = $this->carteraRepository->getMovimientosByCliente($cliente->id);

        // Enriquecer movimientos con metadatos de auditoría (documento, turno, caja, placa) sin N+1
        $ventaIds = $movimientos->whereIn('origen_modulo', ['ventas', 'venta'])->pluck('origen_id')->filter()->unique()->values();
        $abonoIds = $movimientos->whereIn('origen_modulo', ['abonos_cartera', 'abono'])->pluck('origen_id')->filter()->unique()->values();
        $prestamoIds = $movimientos->where('origen_modulo', 'prestamos_clientes')->pluck('origen_id')->filter()->unique()->values();

        $ventasMap = $ventaIds->isNotEmpty()
            ? \App\Models\Venta::query()
                ->whereIn('id', $ventaIds)
                ->get(['id', 'prefijo', 'numero_factura', 'turno_islero_id', 'placa'])
                ->keyBy('id')
            : collect();

        $abonosMap = $abonoIds->isNotEmpty()
            ? AbonoCartera::query()
                ->with('caja:id,nombre')
                ->whereIn('id', $abonoIds)
                ->get(['id', 'caja_id', 'turno_islero_id', 'estado'])
                ->keyBy('id')
            : collect();

        $prestamosMap = $prestamoIds->isNotEmpty()
            ? PrestamoCliente::query()
                ->with('caja:id,nombre')
                ->whereIn('id', $prestamoIds)
                ->get(['id', 'numero', 'caja_id', 'turno_islero_id', 'estado'])
                ->keyBy('id')
            : collect();

        $movimientos = $movimientos->map(function ($mov) use ($ventasMap, $abonosMap, $prestamosMap) {
            $arr = $mov->toArray();
            $documento = null;
            $turnoId = null;
            $cajaNombre = null;
            $placa = null;

            if (in_array($mov->origen_modulo, ['ventas', 'venta'], true) && $mov->origen_id) {
                $v = $ventasMap->get($mov->origen_id);
                if ($v) {
                    $documento = trim(($v->prefijo ? $v->prefijo . '-' : '') . ($v->numero_factura ?: $v->id));
                    $turnoId = $v->turno_islero_id;
                    $placa = $v->placa;
                }
            } elseif (in_array($mov->origen_modulo, ['abonos_cartera', 'abono'], true) && $mov->origen_id) {
                $a = $abonosMap->get($mov->origen_id);
                $documento = 'ABO-#' . $mov->origen_id;
                if ($a) {
                    $turnoId = $a->turno_islero_id;
                    $cajaNombre = $a->caja?->nombre;
                }
            } elseif ($mov->origen_modulo === 'prestamos_clientes' && $mov->origen_id) {
                $p = $prestamosMap->get($mov->origen_id);
                $documento = $p?->numero ?: ('PREST-#' . $mov->origen_id);
                if ($p) {
                    $turnoId = $p->turno_islero_id;
                    $cajaNombre = $p->caja?->nombre;
                }
            } elseif ($mov->origen_id) {
                $documento = '#' . $mov->origen_id;
            }

            $arr['auditoria'] = [
                'documento' => $documento,
                'turno_islero_id' => $turnoId,
                'caja_nombre' => $cajaNombre,
                'placa' => $placa,
            ];

            return $arr;
        })->values();

        $anticipos = AnticipoCliente::query()
            ->where('cliente_id', $cliente->id)
            ->orderByDesc('id')
            ->get();

        $prestamos = $this->carteraRepository->getPrestamos([
            'cliente_id' => $cliente->id,
        ]);

        return [
            'cliente' => $cliente,
            'cupo_credito' => (float) $cliente->cupo_credito,
            'saldo_credito' => (float) $cliente->saldo_credito,
            'cupo_disponible' => (float) $cliente->cupo_credito - (float) $cliente->saldo_credito,
            'saldo_a_favor' => (float) ($cliente->saldo_a_favor ?? 0),
            'anticipos' => $anticipos,
            'prestamos' => $prestamos,
            'movimientos' => $movimientos,
        ];
    }

    public function configurarCredito(
        int $clienteId,
        bool $manejaCredito,
        float $cupoCredito,
        ?int $diasCredito
    ): Cliente {
        $cliente = $this->carteraRepository->findClienteById($clienteId);

        if (!$cliente) {
            throw new HttpException(404, 'Cliente no encontrado.');
        }

        if ($cupoCredito < (float) $cliente->saldo_credito) {
            throw new HttpException(
                422,
                'El cupo de crédito no puede ser menor al saldo actual del cliente.'
            );
        }

        return $this->carteraRepository->updateCliente($cliente, [
            'maneja_credito' => $manejaCredito,
            'cupo_credito' => $manejaCredito ? $cupoCredito : 0,
            'dias_credito' => $manejaCredito ? $diasCredito : null,
        ]);
    }

    public function registrarAbono(CreateAbonoCarteraDTO $dto): AbonoCartera
    {
        return DB::transaction(function () use ($dto) {

            $cliente = Cliente::query()
                ->where('id', $dto->cliente_id)
                ->lockForUpdate()
                ->first();

            if (!$cliente) {
                throw new HttpException(
                    404,
                    'Cliente no encontrado.'
                );
            }

            if ($dto->valor <= 0) {
                throw new HttpException(
                    422,
                    'El valor del abono debe ser mayor a cero.'
                );
            }

            $caja = $this->carteraRepository
                ->findCajaById($dto->caja_id);

            if (!$caja) {
                throw new HttpException(
                    422,
                    'La caja seleccionada no existe.'
                );
            }

            if ($caja->estado !== 'abierta') {
                throw new HttpException(
                    422,
                    'La caja seleccionada no se encuentra abierta.'
                );
            }

            $tipoCaja = in_array(
                $dto->medio_pago,
                ['efectivo']
            )
                ? 'efectivo'
                : 'digital';

            if ($caja->tipo_caja !== $tipoCaja) {
                throw new HttpException(
                    422,
                    'La caja seleccionada no corresponde al medio de pago.'
                );
            }

            $turnoAbierto = $this->carteraRepository
                ->getTurnoAbiertoByUser($dto->user_id);

            if ($turnoAbierto) {
                $abono = $this->carteraRepository->createAbono([
                    'cliente_id' => $cliente->id,
                    'caja_id' => $caja->id,
                    'fecha_abono' => $dto->fecha_abono,
                    'valor' => $dto->valor,
                    'medio_pago' => $dto->medio_pago,
                    'observacion' => $dto->observacion,
                    'estado' => 'pendiente',
                    'user_id' => $dto->user_id,
                    'turno_islero_id' => $turnoAbierto->id,
                ]);

                $totalesTurno = $this->turnoRepository->recalcularTotalesTurno($turnoAbierto->id);
                $turnoAbierto->update($totalesTurno);

                return $abono
                    ->fresh()
                    ->load([
                        'cliente',
                        'caja',
                        'usuario',
                        'detalles.venta',
                    ]);
            }

            $saldoAnterior = (float) $cliente->saldo_credito;

            $abono = $this->carteraRepository->createAbono([
                'cliente_id' => $cliente->id,
                'caja_id' => $caja->id,
                'fecha_abono' => $dto->fecha_abono,
                'valor' => $dto->valor,
                'medio_pago' => $dto->medio_pago,
                'observacion' => $dto->observacion,
                'estado' => 'aplicado',
                'user_id' => $dto->user_id,
                'turno_islero_id' => null,
                'fecha_aplicacion' => now(),
                'user_aplicacion_id' => $dto->user_id,
            ]);

            $ventasPendientes = $this->carteraRepository
                ->getVentasPendientesCliente($cliente->id);

            $saldosInicialesPendientes = $this->carteraRepository
                ->getSaldosInicialesPendientesCliente($cliente->id);

            $prestamosPendientes = $this->carteraRepository
                ->getPrestamosPendientesCliente($cliente->id);

            $deudas = collect();

            foreach ($ventasPendientes as $venta) {
                $deudas->push([
                    'tipo' => 'venta',
                    'id' => $venta->id,
                    'fecha' => $venta->fecha_venta,
                    'documento' => $venta,
                    'saldo_pendiente' => (float) $venta->saldo_pendiente,
                ]);
            }

            foreach ($saldosInicialesPendientes as $saldoInicial) {
                $deudas->push([
                    'tipo' => 'saldo_inicial',
                    'id' => $saldoInicial->id,
                    'fecha' => $saldoInicial->fecha_documento,
                    'documento' => $saldoInicial,
                    'saldo_pendiente' => (float) $saldoInicial->saldo_pendiente,
                ]);
            }

            foreach ($prestamosPendientes as $prestamo) {
                $deudas->push([
                    'tipo' => 'prestamo',
                    'id' => $prestamo->id,
                    'fecha' => $prestamo->fecha_prestamo,
                    'documento' => $prestamo,
                    'saldo_pendiente' => (float) $prestamo->saldo_pendiente,
                ]);
            }

            $deudas = $deudas
                ->sortBy(function ($deuda) {
                    $fecha = $deuda['fecha'];
                    if ($fecha instanceof \Carbon\CarbonInterface) {
                        return $fecha->timestamp;
                    }
                    return strtotime((string) $fecha);
                })
                ->values();

            $valorPendienteAbono = (float) $dto->valor;
            $totalAplicadoADeuda = 0;

            foreach ($deudas as $deuda) {
                if ($valorPendienteAbono <= 0) {
                    break;
                }

                $saldoDeuda = (float) $deuda['saldo_pendiente'];
                if ($saldoDeuda <= 0) {
                    continue;
                }

                $valorAplicado = min(
                    $saldoDeuda,
                    $valorPendienteAbono
                );

                $nuevoSaldo = max(0, round($saldoDeuda - $valorAplicado, 2));

                if ($deuda['tipo'] === 'venta') {
                    $venta = $deuda['documento'];
                    $estadoPago = $nuevoSaldo <= 0
                        ? 'pagado'
                        : 'parcial';

                    $this->carteraRepository->updateVenta(
                        $venta,
                        [
                            'saldo_pendiente' => $nuevoSaldo,
                            'estado_pago' => $estadoPago,
                        ]
                    );

                    $this->carteraRepository->createAbonoDetalle(
                        new CreateAbonoCarteraDetalleDTO(
                            abono_cartera_id: $abono->id,
                            venta_id: $venta->id,
                            valor_aplicado: $valorAplicado,
                        )
                    );
                }

                if ($deuda['tipo'] === 'saldo_inicial') {
                    $saldoInicial = $deuda['documento'];
                    $estado = $nuevoSaldo <= 0
                        ? 'pagado'
                        : 'parcial';

                    $this->carteraRepository->updateSaldoInicial(
                        $saldoInicial,
                        [
                            'saldo_pendiente' => $nuevoSaldo,
                            'estado' => $estado,
                        ]
                    );

                    $this->carteraRepository
                        ->createAplicacionSaldoInicial([
                            'abono_cartera_id' => $abono->id,
                            'saldo_inicial_id' => $saldoInicial->id,
                            'valor_aplicado' => $valorAplicado,
                        ]);
                }

                if ($deuda['tipo'] === 'prestamo') {
                    $prestamo = $deuda['documento'];
                    $estado = $nuevoSaldo <= 0 ? 'pagado' : 'parcial';

                    $this->carteraRepository->updatePrestamo(
                        $prestamo,
                        [
                            'saldo_pendiente' => $nuevoSaldo,
                            'estado' => $estado,
                        ]
                    );

                    $this->carteraRepository->createAplicacionPrestamo([
                        'abono_cartera_id' => $abono->id,
                        'prestamo_cliente_id' => $prestamo->id,
                        'valor_aplicado' => $valorAplicado,
                    ]);
                }

                $totalAplicadoADeuda += $valorAplicado;
                $valorPendienteAbono = round($valorPendienteAbono - $valorAplicado, 2);
            }

            $saldoVentas = (float) $this->carteraRepository
                ->getVentasPendientesCliente($cliente->id)
                ->sum('saldo_pendiente');

            $saldoIniciales = (float) $this->carteraRepository
                ->getSaldosInicialesPendientesCliente($cliente->id)
                ->sum('saldo_pendiente');

            $saldoPrestamos = (float) $this->carteraRepository
                ->getPrestamosPendientesCliente($cliente->id)
                ->sum('saldo_pendiente');

            $saldoNuevo = round($saldoVentas + $saldoIniciales + $saldoPrestamos, 2);

            $this->carteraRepository->updateCliente(
                $cliente,
                [
                    'saldo_credito' => $saldoNuevo,
                ]
            );

            if ($totalAplicadoADeuda > 0) {
                $this->carteraRepository->createMovimientoCartera([
                    'cliente_id' => $cliente->id,
                    'tipo_movimiento' => 'abono',
                    'origen_modulo' => 'abonos_cartera',
                    'origen_id' => $abono->id,
                    'valor' => $totalAplicadoADeuda,
                    'saldo_anterior' => $saldoAnterior,
                    'saldo_nuevo' => $saldoNuevo,
                    'medio_pago' => $dto->medio_pago,
                    'descripcion' => $dto->observacion
                        ?: 'Abono aplicado automáticamente a las deudas pendientes.',
                    'user_id' => $dto->user_id,
                    'fecha_movimiento' => now(),
                ]);
            }

            $excedente = round($valorPendienteAbono, 2);

            if ($excedente > 0) {
                $this->generarAnticipoPorExcedente(
                    $cliente,
                    $abono,
                    $excedente,
                    'abono_excedente',
                    $dto->user_id,
                    $caja->id
                );
            }

            $this->carteraRepository->createMovimientoCaja([
                'caja_id' => $caja->id,
                'tipo_movimiento' => 'ingreso',
                'categoria_movimiento' => 'abono_cartera',
                'origen_modulo' => 'cartera',
                'origen_id' => $abono->id,
                'medio_pago' => $dto->medio_pago,
                'monto' => $dto->valor,
                'descripcion' => 'Abono cartera cliente #' . $cliente->id,
                'user_id' => $dto->user_id,
                'fecha_movimiento' => now(),
            ]);

            return $abono
                ->fresh()
                ->load([
                    'cliente',
                    'caja',
                    'usuario',
                    'detalles.venta',
                ]);
        });
    }

    public function registrarSaldoInicial(
        CreateSaldoInicialCarteraDTO $dto
    ): SaldoInicialCartera
    {
        return DB::transaction(function () use ($dto) {

            $cliente = $this->carteraRepository
                ->findClienteById($dto->cliente_id);

            if (!$cliente) {
                throw new HttpException(
                    404,
                    'Cliente no encontrado.'
                );
            }

            if (!(bool) $cliente->maneja_credito) {
                throw new HttpException(
                    422,
                    'El cliente no tiene crédito habilitado.'
                );
            }

            if ($dto->valor <= 0) {
                throw new HttpException(
                    422,
                    'El valor del saldo inicial debe ser mayor a cero.'
                );
            }

            $saldoInicial = $this->carteraRepository
                ->createSaldoInicial([
                    'cliente_id' => $cliente->id,
                    'fecha_documento' => $dto->fecha_documento,
                    'valor_original' => $dto->valor,
                    'saldo_pendiente' => $dto->valor,
                    'estado' => 'pendiente',
                    'observacion' => $dto->observacion,
                    'user_id' => $dto->user_id,
                ]);

            $saldoAnterior = (float) $cliente->saldo_credito;

            $saldoNuevo = $saldoAnterior + $dto->valor;

            $this->carteraRepository->updateCliente(
                $cliente,
                [
                    'saldo_credito' => $saldoNuevo,
                ]
            );

            $this->carteraRepository->createMovimientoCartera([
                'cliente_id' => $cliente->id,
                'tipo_movimiento' => 'saldo_inicial',
                'origen_modulo' => 'cartera',
                'origen_id' => $saldoInicial->id,
                'valor' => $dto->valor,
                'saldo_anterior' => $saldoAnterior,
                'saldo_nuevo' => $saldoNuevo,
                'medio_pago' => null,
                'descripcion' => $dto->observacion
                    ?: 'Registro de saldo inicial de cartera.',
                'user_id' => $dto->user_id,
                'fecha_movimiento' => now(),
            ]);

            /*
            * IMPORTANTE:
            *
            * Aquí NO se crea movimiento de caja.
            *
            * El saldo inicial representa una deuda que
            * ya existía antes de utilizar el sistema.
            */

            return $saldoInicial
                ->fresh()
                ->load([
                    'cliente',
                    'usuario',
                ]);
        });
    }

    public function anularAbono(int $id, string $motivo, int $userId): AbonoCartera
    {
        return DB::transaction(function () use ($id, $motivo, $userId) {
            $abono = AbonoCartera::with(['detalles.venta', 'aplicacionesSaldoInicial.saldoInicial', 'aplicacionesPrestamo.prestamo', 'turnoIslero'])
                ->find($id);

            if (!$abono) {
                throw new HttpException(404, 'Abono de cartera no encontrado.');
            }

            if ($abono->estado === 'anulado') {
                throw new HttpException(422, 'El abono ya se encuentra anulado.');
            }

            if ($abono->turno_islero_id) {
                $turno = $abono->turnoIslero;
                if ($turno && $turno->estado === 'cerrado') {
                    throw new HttpException(
                        422,
                        'No se puede anular el abono porque el turno de islero donde fue registrado ya se encuentra cerrado.'
                    );
                }
            }

            if ($abono->estado === 'pendiente') {
                $abono->update([
                    'estado' => 'anulado',
                    'observacion' => trim($abono->observacion . " [ANULADO: {$motivo}]"),
                ]);

                if ($abono->turno_islero_id) {
                    $totalesTurno = $this->turnoRepository->recalcularTotalesTurno($abono->turno_islero_id);
                    $abono->turnoIslero?->update($totalesTurno);
                }

                return $abono->fresh(['cliente', 'caja', 'usuario', 'turnoIslero']);
            }

            foreach ($abono->detalles as $detalle) {
                $venta = $detalle->venta;
                if ($venta) {
                    $nuevoSaldo = round((float) $venta->saldo_pendiente + (float) $detalle->valor_aplicado, 2);
                    $totalVenta = (float) $venta->total;
                    $estadoPago = $nuevoSaldo >= $totalVenta ? 'pendiente' : ($nuevoSaldo > 0 ? 'parcial' : 'pagado');

                    $this->carteraRepository->updateVenta($venta, [
                        'saldo_pendiente' => $nuevoSaldo,
                        'estado_pago' => $estadoPago,
                    ]);
                }
                $detalle->delete();
            }

            foreach ($abono->aplicacionesSaldoInicial as $aplicacion) {
                $saldoInicial = $aplicacion->saldoInicial;
                if ($saldoInicial) {
                    $nuevoSaldo = round((float) $saldoInicial->saldo_pendiente + (float) $aplicacion->valor_aplicado, 2);
                    $original = (float) $saldoInicial->valor_original;
                    $estado = $nuevoSaldo >= $original ? 'pendiente' : ($nuevoSaldo > 0 ? 'parcial' : 'pagado');

                    $this->carteraRepository->updateSaldoInicial($saldoInicial, [
                        'saldo_pendiente' => $nuevoSaldo,
                        'estado' => $estado,
                    ]);
                }
                $aplicacion->delete();
            }

            foreach ($abono->aplicacionesPrestamo as $aplicacion) {
                $prestamo = $aplicacion->prestamo;
                if ($prestamo) {
                    $nuevoSaldo = round((float) $prestamo->saldo_pendiente + (float) $aplicacion->valor_aplicado, 2);
                    $original = (float) $prestamo->valor_original;
                    $estado = $nuevoSaldo >= $original ? 'pendiente' : ($nuevoSaldo > 0 ? 'parcial' : 'pagado');

                    $this->carteraRepository->updatePrestamo($prestamo, [
                        'saldo_pendiente' => $nuevoSaldo,
                        'estado' => $estado,
                    ]);
                }
                $aplicacion->delete();
            }

            $cliente = $this->carteraRepository->findClienteById($abono->cliente_id);
            if ($cliente) {
                $saldoAnterior = (float) $cliente->saldo_credito;
                $saldoNuevo = round($saldoAnterior + (float) $abono->valor, 2);

                $this->carteraRepository->updateCliente($cliente, [
                    'saldo_credito' => $saldoNuevo,
                ]);

                $this->carteraRepository->createMovimientoCartera([
                    'cliente_id' => $cliente->id,
                    'tipo_movimiento' => 'anulacion_abono',
                    'origen_modulo' => 'abonos_cartera',
                    'origen_id' => $abono->id,
                    'valor' => $abono->valor,
                    'saldo_anterior' => $saldoAnterior,
                    'saldo_nuevo' => $saldoNuevo,
                    'medio_pago' => $abono->medio_pago,
                    'descripcion' => "Anulación de abono #{$abono->id}: {$motivo}",
                    'user_id' => $userId,
                    'fecha_movimiento' => now(),
                ]);
            }

            $abono->update([
                'estado' => 'anulado',
                'observacion' => trim($abono->observacion . " [ANULADO: {$motivo}]"),
            ]);

            if ($abono->turno_islero_id) {
                $totalesTurno = $this->turnoRepository->recalcularTotalesTurno($abono->turno_islero_id);
                $abono->turnoIslero?->update($totalesTurno);
            }

            return $abono->fresh(['cliente', 'caja', 'usuario', 'turnoIslero']);
        });
    }

    public function updateAbono(int $id, array $data, int $userId): AbonoCartera
    {
        return DB::transaction(function () use ($id, $data, $userId) {
            $abono = AbonoCartera::with(['detalles.venta', 'aplicacionesSaldoInicial.saldoInicial', 'aplicacionesPrestamo.prestamo', 'turnoIslero'])
                ->find($id);

            if (!$abono) {
                throw new HttpException(404, 'Abono de cartera no encontrado.');
            }

            if ($abono->estado === 'anulado') {
                throw new HttpException(422, 'No se puede editar un abono anulado.');
            }

            if ($abono->turno_islero_id) {
                $turno = $abono->turnoIslero;
                if ($turno && $turno->estado === 'cerrado') {
                    throw new HttpException(
                        422,
                        'No se puede editar el abono porque el turno de islero ya se encuentra cerrado.'
                    );
                }
            }

            $nuevoValor = isset($data['valor']) ? (float) $data['valor'] : (float) $abono->valor;
            $nuevoMedioPago = $data['medio_pago'] ?? $abono->medio_pago;
            $nuevaObservacion = $data['observacion'] ?? $abono->observacion;

            $nuevaCajaId = $abono->caja_id;
            if (array_key_exists('caja_id', $data)) {
                if (!empty($data['caja_id'])) {
                    $caja = $this->carteraRepository->findCajaById((int) $data['caja_id']);
                    if (!$caja) {
                        throw new HttpException(404, 'Caja no encontrada.');
                    }
                    $nuevaCajaId = $caja->id;
                } else {
                    $nuevaCajaId = null;
                }
            }

            // Sincronizar / actualizar movimiento de caja de cartera si existe
            $movimientoCaja = \App\Models\MovimientoCaja::query()
                ->where('origen_modulo', 'cartera')
                ->where('origen_id', $abono->id)
                ->where('categoria_movimiento', 'abono_cartera')
                ->first();

            if ($movimientoCaja) {
                $updateMovData = [
                    'monto' => $nuevoValor,
                    'medio_pago' => $nuevoMedioPago,
                ];
                if ($nuevaCajaId) {
                    $updateMovData['caja_id'] = $nuevaCajaId;
                }
                $movimientoCaja->update($updateMovData);
            } elseif ($nuevaCajaId && !$abono->turno_islero_id) {
                $this->carteraRepository->createMovimientoCaja([
                    'caja_id' => $nuevaCajaId,
                    'tipo_movimiento' => 'ingreso',
                    'categoria_movimiento' => 'abono_cartera',
                    'origen_modulo' => 'cartera',
                    'origen_id' => $abono->id,
                    'medio_pago' => $nuevoMedioPago,
                    'monto' => $nuevoValor,
                    'descripcion' => 'Abono cartera cliente #' . $abono->cliente_id,
                    'user_id' => $userId,
                    'fecha_movimiento' => now(),
                ]);
            }

            if ($abono->estado === 'pendiente') {
                $updateData = [
                    'valor' => $nuevoValor,
                    'medio_pago' => $nuevoMedioPago,
                    'observacion' => $nuevaObservacion,
                    'caja_id' => $nuevaCajaId,
                ];

                if (isset($data['cliente_id'])) {
                    $nuevoCliente = $this->carteraRepository->findClienteById((int) $data['cliente_id']);
                    if (!$nuevoCliente) {
                        throw new HttpException(404, 'Cliente no encontrado.');
                    }
                    $updateData['cliente_id'] = $nuevoCliente->id;
                }

                $abono->update($updateData);

                if ($abono->turno_islero_id) {
                    $totalesTurno = $this->turnoRepository->recalcularTotalesTurno($abono->turno_islero_id);
                    $abono->turnoIslero?->update($totalesTurno);
                }

                return $abono->fresh(['cliente', 'caja', 'usuario', 'turnoIslero', 'detalles.venta']);
            }

            foreach ($abono->detalles as $detalle) {
                $venta = $detalle->venta;
                if ($venta) {
                    $nuevoSaldo = round((float) $venta->saldo_pendiente + (float) $detalle->valor_aplicado, 2);
                    $totalVenta = (float) $venta->total;
                    $estadoPago = $nuevoSaldo >= $totalVenta ? 'pendiente' : ($nuevoSaldo > 0 ? 'parcial' : 'pagado');

                    $this->carteraRepository->updateVenta($venta, [
                        'saldo_pendiente' => $nuevoSaldo,
                        'estado_pago' => $estadoPago,
                    ]);
                }
                $detalle->delete();
            }

            foreach ($abono->aplicacionesSaldoInicial as $aplicacion) {
                $saldoInicial = $aplicacion->saldoInicial;
                if ($saldoInicial) {
                    $nuevoSaldo = round((float) $saldoInicial->saldo_pendiente + (float) $aplicacion->valor_aplicado, 2);
                    $original = (float) $saldoInicial->valor_original;
                    $estado = $nuevoSaldo >= $original ? 'pendiente' : ($nuevoSaldo > 0 ? 'parcial' : 'pagado');

                    $this->carteraRepository->updateSaldoInicial($saldoInicial, [
                        'saldo_pendiente' => $nuevoSaldo,
                        'estado' => $estado,
                    ]);
                }
                $aplicacion->delete();
            }

            foreach ($abono->aplicacionesPrestamo as $aplicacion) {
                $prestamo = $aplicacion->prestamo;
                if ($prestamo) {
                    $nuevoSaldo = round((float) $prestamo->saldo_pendiente + (float) $aplicacion->valor_aplicado, 2);
                    $original = (float) $prestamo->valor_original;
                    $estado = $nuevoSaldo >= $original ? 'pendiente' : ($nuevoSaldo > 0 ? 'parcial' : 'pagado');

                    $this->carteraRepository->updatePrestamo($prestamo, [
                        'saldo_pendiente' => $nuevoSaldo,
                        'estado' => $estado,
                    ]);
                }
                $aplicacion->delete();
            }

            $nuevoValor = isset($data['valor']) ? (float) $data['valor'] : (float) $abono->valor;
            $nuevoMedioPago = $data['medio_pago'] ?? $abono->medio_pago;
            $nuevaObservacion = $data['observacion'] ?? $abono->observacion;

            $cliente = $this->carteraRepository->findClienteById($abono->cliente_id);
            if (!$cliente) {
                throw new HttpException(404, 'Cliente no encontrado.');
            }

            $abono->update([
                'valor' => $nuevoValor,
                'medio_pago' => $nuevoMedioPago,
                'observacion' => $nuevaObservacion,
                'caja_id' => $nuevaCajaId,
            ]);

            $ventasPendientes = $this->carteraRepository->getVentasPendientesCliente($cliente->id);
            $saldosInicialesPendientes = $this->carteraRepository->getSaldosInicialesPendientesCliente($cliente->id);
            $prestamosPendientes = $this->carteraRepository->getPrestamosPendientesCliente($cliente->id);

            $deudas = collect();
            foreach ($ventasPendientes as $venta) {
                $deudas->push([
                    'tipo' => 'venta',
                    'id' => $venta->id,
                    'fecha' => $venta->fecha_venta,
                    'documento' => $venta,
                    'saldo_pendiente' => (float) $venta->saldo_pendiente,
                ]);
            }
            foreach ($saldosInicialesPendientes as $saldoInicial) {
                $deudas->push([
                    'tipo' => 'saldo_inicial',
                    'id' => $saldoInicial->id,
                    'fecha' => $saldoInicial->fecha_documento,
                    'documento' => $saldoInicial,
                    'saldo_pendiente' => (float) $saldoInicial->saldo_pendiente,
                ]);
            }
            foreach ($prestamosPendientes as $prestamo) {
                $deudas->push([
                    'tipo' => 'prestamo',
                    'id' => $prestamo->id,
                    'fecha' => $prestamo->fecha_prestamo,
                    'documento' => $prestamo,
                    'saldo_pendiente' => (float) $prestamo->saldo_pendiente,
                ]);
            }

            $deudas = $deudas->sortBy(function ($deuda) {
                $fecha = $deuda['fecha'];
                return $fecha instanceof \Carbon\CarbonInterface ? $fecha->timestamp : strtotime((string) $fecha);
            })->values();

            $valorPendienteAbono = $nuevoValor;

            foreach ($deudas as $deuda) {
                if ($valorPendienteAbono <= 0) break;
                $saldoDeuda = (float) $deuda['saldo_pendiente'];
                if ($saldoDeuda <= 0) continue;

                $valorAplicado = min($saldoDeuda, $valorPendienteAbono);
                $nuevoSaldo = max(0, round($saldoDeuda - $valorAplicado, 2));

                if ($deuda['tipo'] === 'venta') {
                    $venta = $deuda['documento'];
                    $estadoPago = $nuevoSaldo <= 0 ? 'pagado' : 'parcial';
                    $this->carteraRepository->updateVenta($venta, [
                        'saldo_pendiente' => $nuevoSaldo,
                        'estado_pago' => $estadoPago,
                    ]);
                    $this->carteraRepository->createAbonoDetalle(
                        new CreateAbonoCarteraDetalleDTO(
                            abono_cartera_id: $abono->id,
                            venta_id: $venta->id,
                            valor_aplicado: $valorAplicado
                        )
                    );
                }

                if ($deuda['tipo'] === 'saldo_inicial') {
                    $saldoInicial = $deuda['documento'];
                    $estado = $nuevoSaldo <= 0 ? 'pagado' : 'parcial';
                    $this->carteraRepository->updateSaldoInicial($saldoInicial, [
                        'saldo_pendiente' => $nuevoSaldo,
                        'estado' => $estado,
                    ]);
                    $this->carteraRepository->createAplicacionSaldoInicial([
                        'abono_cartera_id' => $abono->id,
                        'saldo_inicial_id' => $saldoInicial->id,
                        'valor_aplicado' => $valorAplicado,
                    ]);
                }

                if ($deuda['tipo'] === 'prestamo') {
                    $prestamo = $deuda['documento'];
                    $estado = $nuevoSaldo <= 0 ? 'pagado' : 'parcial';
                    $this->carteraRepository->updatePrestamo($prestamo, [
                        'saldo_pendiente' => $nuevoSaldo,
                        'estado' => $estado,
                    ]);
                    $this->carteraRepository->createAplicacionPrestamo([
                        'abono_cartera_id' => $abono->id,
                        'prestamo_cliente_id' => $prestamo->id,
                        'valor_aplicado' => $valorAplicado,
                    ]);
                }

                $valorPendienteAbono = round($valorPendienteAbono - $valorAplicado, 2);
            }

            $saldoVentas = (float) $this->carteraRepository->getVentasPendientesCliente($cliente->id)->sum('saldo_pendiente');
            $saldoIniciales = (float) $this->carteraRepository->getSaldosInicialesPendientesCliente($cliente->id)->sum('saldo_pendiente');
            $saldoPrestamos = (float) $this->carteraRepository->getPrestamosPendientesCliente($cliente->id)->sum('saldo_pendiente');
            $saldoNuevoCliente = round($saldoVentas + $saldoIniciales + $saldoPrestamos, 2);

            $saldoAnteriorCliente = (float) $cliente->saldo_credito;
            $this->carteraRepository->updateCliente($cliente, ['saldo_credito' => $saldoNuevoCliente]);

            $this->carteraRepository->createMovimientoCartera([
                'cliente_id' => $cliente->id,
                'tipo_movimiento' => 'edicion_abono',
                'origen_modulo' => 'abonos_cartera',
                'origen_id' => $abono->id,
                'valor' => $nuevoValor,
                'saldo_anterior' => $saldoAnteriorCliente,
                'saldo_nuevo' => $saldoNuevoCliente,
                'medio_pago' => $nuevoMedioPago,
                'descripcion' => "Edición de abono #{$abono->id}",
                'user_id' => $userId,
                'fecha_movimiento' => now(),
            ]);

            if ($abono->turno_islero_id) {
                $totalesTurno = $this->turnoRepository->recalcularTotalesTurno($abono->turno_islero_id);
                $abono->turnoIslero?->update($totalesTurno);
            }

            return $abono->fresh(['cliente', 'caja', 'usuario', 'turnoIslero', 'detalles.venta']);
        });
    }

    public function procesarAbonosPendientesTurno(int $turnoId, int $userId): void
    {
        $abonosPendientes = AbonoCartera::query()
            ->where('turno_islero_id', $turnoId)
            ->where('estado', 'pendiente')
            ->orderBy('id', 'asc')
            ->get();

        if ($abonosPendientes->isEmpty()) {
            return;
        }

        foreach ($abonosPendientes as $abono) {
            $cliente = Cliente::query()
                ->where('id', $abono->cliente_id)
                ->lockForUpdate()
                ->first();

            if (!$cliente) {
                throw new HttpException(
                    404,
                    "El cliente #{$abono->cliente_id} asociado al abono pendiente #{$abono->id} no existe."
                );
            }

            $ventasPendientes = $this->carteraRepository->getVentasPendientesCliente($cliente->id);
            $saldosInicialesPendientes = $this->carteraRepository->getSaldosInicialesPendientesCliente($cliente->id);
            $prestamosPendientes = $this->carteraRepository->getPrestamosPendientesCliente($cliente->id);

            $deudas = collect();
            foreach ($ventasPendientes as $venta) {
                $deudas->push([
                    'tipo' => 'venta',
                    'id' => $venta->id,
                    'fecha' => $venta->fecha_venta,
                    'documento' => $venta,
                    'saldo_pendiente' => (float) $venta->saldo_pendiente,
                ]);
            }
            foreach ($saldosInicialesPendientes as $saldoInicial) {
                $deudas->push([
                    'tipo' => 'saldo_inicial',
                    'id' => $saldoInicial->id,
                    'fecha' => $saldoInicial->fecha_documento,
                    'documento' => $saldoInicial,
                    'saldo_pendiente' => (float) $saldoInicial->saldo_pendiente,
                ]);
            }
            foreach ($prestamosPendientes as $prestamo) {
                $deudas->push([
                    'tipo' => 'prestamo',
                    'id' => $prestamo->id,
                    'fecha' => $prestamo->fecha_prestamo,
                    'documento' => $prestamo,
                    'saldo_pendiente' => (float) $prestamo->saldo_pendiente,
                ]);
            }

            $deudas = $deudas->sortBy(function ($deuda) {
                $fecha = $deuda['fecha'];
                return $fecha instanceof \Carbon\CarbonInterface ? $fecha->timestamp : strtotime((string) $fecha);
            })->values();

            $saldoAnteriorCliente = (float) $cliente->saldo_credito;
            $valorPendienteAbono = (float) $abono->valor;
            $totalAplicadoADeuda = 0;

            foreach ($deudas as $deuda) {
                if ($valorPendienteAbono <= 0) {
                    break;
                }

                $saldoDeuda = (float) $deuda['saldo_pendiente'];
                if ($saldoDeuda <= 0) {
                    continue;
                }

                $valorAplicado = min($saldoDeuda, $valorPendienteAbono);
                $nuevoSaldo = max(0, round($saldoDeuda - $valorAplicado, 2));

                if ($deuda['tipo'] === 'venta') {
                    $venta = $deuda['documento'];
                    $estadoPago = $nuevoSaldo <= 0 ? 'pagado' : 'parcial';

                    $this->carteraRepository->updateVenta($venta, [
                        'saldo_pendiente' => $nuevoSaldo,
                        'estado_pago' => $estadoPago,
                    ]);

                    $this->carteraRepository->createAbonoDetalle(
                        new CreateAbonoCarteraDetalleDTO(
                            abono_cartera_id: $abono->id,
                            venta_id: $venta->id,
                            valor_aplicado: $valorAplicado
                        )
                    );
                }

                if ($deuda['tipo'] === 'saldo_inicial') {
                    $saldoInicial = $deuda['documento'];
                    $estado = $nuevoSaldo <= 0 ? 'pagado' : 'parcial';

                    $this->carteraRepository->updateSaldoInicial($saldoInicial, [
                        'saldo_pendiente' => $nuevoSaldo,
                        'estado' => $estado,
                    ]);

                    $this->carteraRepository->createAplicacionSaldoInicial([
                        'abono_cartera_id' => $abono->id,
                        'saldo_inicial_id' => $saldoInicial->id,
                        'valor_aplicado' => $valorAplicado,
                    ]);
                }

                if ($deuda['tipo'] === 'prestamo') {
                    $prestamo = $deuda['documento'];
                    $estado = $nuevoSaldo <= 0 ? 'pagado' : 'parcial';
                    $this->carteraRepository->updatePrestamo($prestamo, [
                        'saldo_pendiente' => $nuevoSaldo,
                        'estado' => $estado,
                    ]);
                    $this->carteraRepository->createAplicacionPrestamo([
                        'abono_cartera_id' => $abono->id,
                        'prestamo_cliente_id' => $prestamo->id,
                        'valor_aplicado' => $valorAplicado,
                    ]);
                }

                $totalAplicadoADeuda += $valorAplicado;
                $valorPendienteAbono = round($valorPendienteAbono - $valorAplicado, 2);
            }

            $saldoVentas = (float) $this->carteraRepository->getVentasPendientesCliente($cliente->id)->sum('saldo_pendiente');
            $saldoIniciales = (float) $this->carteraRepository->getSaldosInicialesPendientesCliente($cliente->id)->sum('saldo_pendiente');
            $saldoPrestamos = (float) $this->carteraRepository->getPrestamosPendientesCliente($cliente->id)->sum('saldo_pendiente');
            $saldoNuevoCliente = round($saldoVentas + $saldoIniciales + $saldoPrestamos, 2);

            $this->carteraRepository->updateCliente($cliente, [
                'saldo_credito' => $saldoNuevoCliente,
            ]);

            if ($totalAplicadoADeuda > 0) {
                $this->carteraRepository->createMovimientoCartera([
                    'cliente_id' => $cliente->id,
                    'tipo_movimiento' => 'abono',
                    'origen_modulo' => 'abonos_cartera',
                    'origen_id' => $abono->id,
                    'valor' => $totalAplicadoADeuda,
                    'saldo_anterior' => $saldoAnteriorCliente,
                    'saldo_nuevo' => $saldoNuevoCliente,
                    'medio_pago' => $abono->medio_pago,
                    'descripcion' => $abono->observacion
                        ?: 'Abono aplicado automáticamente al cerrar el turno.',
                    'user_id' => $userId,
                    'fecha_movimiento' => now(),
                ]);
            }

            $excedente = round($valorPendienteAbono, 2);

            if ($excedente > 0) {
                $anticipoExistente = AnticipoCliente::query()
                    ->where('abono_cartera_id', $abono->id)
                    ->first();

                if (!$anticipoExistente) {
                    $this->generarAnticipoPorExcedente(
                        $cliente,
                        $abono,
                        $excedente,
                        'turno_islero',
                        $userId,
                        $abono->caja_id
                    );
                }
            }

            $abono->update([
                'estado' => 'aplicado',
                'fecha_aplicacion' => now(),
                'user_aplicacion_id' => $userId,
            ]);
        }
    }

    protected function generarAnticipoPorExcedente(
        Cliente $cliente,
        AbonoCartera $abono,
        float $excedente,
        string $origen,
        int $userId,
        ?int $cajaId = null
    ): AnticipoCliente {
        $ultimoAnticipo = AnticipoCliente::query()->lockForUpdate()->orderByDesc('id')->first();
        $ultimoId = $ultimoAnticipo?->id ?? (int) (AnticipoCliente::query()->max('id') ?? 0);
        $siguienteId = $ultimoId + 1;

        $anticipo = null;
        $intentos = 0;
        $maxIntentos = 5;

        while ($anticipo === null && $intentos < $maxIntentos) {
            $intentos++;

            do {
                $numeroAnticipo = 'ANTC-' . str_pad((string) $siguienteId, 6, '0', STR_PAD_LEFT);
                $siguienteId++;
            } while (AnticipoCliente::query()->where('numero', $numeroAnticipo)->exists());

            // Aislar la creación del anticipo en un savepoint interno para tolerar colisiones concurrentes
            DB::beginTransaction();
            try {
                $anticipo = AnticipoCliente::create([
                    'numero' => $numeroAnticipo,
                    'cliente_id' => $cliente->id,
                    'caja_id' => $cajaId ?? $abono->caja_id,
                    'abono_cartera_id' => $abono->id,
                    'origen' => $origen,
                    'monto_original' => $excedente,
                    'saldo_disponible' => $excedente,
                    'estado' => 'disponible',
                    'metodo_pago' => $abono->medio_pago,
                    'referencia' => null,
                    'observacion' => $abono->observacion ?: "Excedente generado en abono #{$abono->id}",
                    'user_id' => $userId,
                ]);
                DB::commit();
            } catch (QueryException $e) {
                DB::rollBack();

                if ($this->esColisionNumeroAnticipo($e)) {
                    $ultimoId = (int) (AnticipoCliente::query()->max('id') ?? 0);
                    $siguienteId = max($siguienteId, $ultimoId + 1);
                    continue;
                }

                throw $e;
            }
        }

        if (!$anticipo) {
            throw new HttpException(
                500,
                'No fue posible asignar un correlativo único para el anticipo tras múltiples intentos.'
            );
        }

        $saldoActualCredito = (float) $cliente->saldo_credito;

        $this->carteraRepository->createMovimientoCartera([
            'cliente_id' => $cliente->id,
            'tipo_movimiento' => 'abono',
            'origen_modulo' => 'abonos_cartera',
            'origen_id' => $abono->id,
            'valor' => $excedente,
            'saldo_anterior' => $saldoActualCredito,
            'saldo_nuevo' => $saldoActualCredito,
            'medio_pago' => $abono->medio_pago,
            'descripcion' => "Excedente registrado como anticipo (saldo a favor) #{$anticipo->numero}",
            'user_id' => $userId,
            'fecha_movimiento' => now(),
        ]);

        $saldoAFavorTotal = (float) AnticipoCliente::query()
            ->where('cliente_id', $cliente->id)
            ->where('estado', 'disponible')
            ->sum('saldo_disponible');

        $this->carteraRepository->updateCliente($cliente, [
            'saldo_a_favor' => round($saldoAFavorTotal, 2),
        ]);

        return $anticipo;
    }

    protected function esColisionNumeroAnticipo(QueryException $e): bool
    {
        $sqlState = (string) $e->getCode();
        $errorInfo = $e->errorInfo ?? [];
        $driverCode = isset($errorInfo[1]) ? (int) $errorInfo[1] : null;
        $message = strtolower($e->getMessage());

        $esViolacionUnicidad = in_array($sqlState, ['23000', '23505'], true)
            || $driverCode === 1062
            || str_contains($message, 'duplicate entry')
            || str_contains($message, 'unique constraint')
            || str_contains($message, 'unique_violation');

        if (!$esViolacionUnicidad) {
            return false;
        }

        // Si la colisión fue en abono_cartera_id u otra restricción, no es error de correlativo
        if (str_contains($message, 'abono_cartera_id')) {
            return false;
        }

        return str_contains($message, 'anticipos_cliente_numero_unique')
            || str_contains($message, 'anticipos_cliente.numero')
            || str_contains($message, 'key (numero)')
            || str_contains($message, "for key 'numero'")
            || str_contains($message, "'anticipos_cliente_numero_unique'");
    }

    public function listarPrestamos(array $filters = [])
    {
        return $this->carteraRepository->getPrestamos($filters);
    }

    public function registrarPrestamo(array $data, User $user): PrestamoCliente
    {
        return DB::transaction(function () use ($data, $user) {
            $cliente = Cliente::query()
                ->where('id', (int) $data['cliente_id'])
                ->lockForUpdate()
                ->first();

            if (!$cliente) {
                throw new HttpException(404, 'Cliente no encontrado.');
            }

            if (!(bool) $cliente->maneja_credito) {
                throw new HttpException(
                    422,
                    'El cliente seleccionado no tiene crédito habilitado.'
                );
            }

            $valor = round((float) ($data['valor'] ?? 0), 2);
            if ($valor <= 0) {
                throw new HttpException(422, 'El valor del préstamo debe ser mayor a cero.');
            }

            $desdeCaja = !empty($data['desde_caja']) || !empty($data['caja_id']);
            $turnoId = null;
            $cajaId = null;
            $medioPago = 'efectivo';
            $caja = null;

            if ($desdeCaja) {
                if (!$user->can('registrar_prestamos_desde_caja')) {
                    throw new HttpException(
                        403,
                        'No tienes permiso para registrar préstamos directamente desde caja.'
                    );
                }

                if (empty($data['caja_id'])) {
                    throw new HttpException(422, 'Debe seleccionar una caja abierta.');
                }

                $caja = $this->carteraRepository->findCajaById((int) $data['caja_id']);
                if (!$caja) {
                    throw new HttpException(422, 'La caja seleccionada no existe.');
                }

                if ($caja->estado !== 'abierta') {
                    throw new HttpException(422, 'La caja seleccionada no se encuentra abierta.');
                }

                $cajaId = $caja->id;
                if ($caja->tipo_caja === 'efectivo') {
                    $medioPago = 'efectivo';
                } else {
                    $medioSolicitado = (string) ($data['medio_pago'] ?? 'transferencia');
                    $medioPago = in_array($medioSolicitado, ['transferencia', 'qr', 'datafono', 'consignacion'], true)
                        ? $medioSolicitado
                        : 'transferencia';
                }
            } else {
                if (!$user->can('registrar_prestamos_cliente')) {
                    throw new HttpException(
                        403,
                        'No tienes permiso para registrar préstamos a clientes.'
                    );
                }

                $turnoAbierto = $this->carteraRepository->getTurnoAbiertoByUser($user->id);
                if (!$turnoAbierto) {
                    throw new HttpException(
                        422,
                        'Debes tener un turno abierto para registrar un préstamo desde el recaudo del turno.'
                    );
                }

                $turnoId = $turnoAbierto->id;
                $medioPago = 'efectivo';
            }

            $numero = $this->generarNumeroPrestamo();
            $observacion = isset($data['observacion']) && trim((string) $data['observacion']) !== ''
                ? trim((string) $data['observacion'])
                : null;

            $prestamo = $this->carteraRepository->createPrestamo([
                'numero' => $numero,
                'cliente_id' => $cliente->id,
                'user_id' => $user->id,
                'turno_islero_id' => $turnoId,
                'caja_id' => $cajaId,
                'medio_pago' => $medioPago,
                'valor_original' => $valor,
                'saldo_pendiente' => $valor,
                'estado' => 'pendiente',
                'observacion' => $observacion,
                'fecha_prestamo' => now(),
            ]);

            $saldoAnterior = (float) $cliente->saldo_credito;
            $saldoNuevo = round($saldoAnterior + $valor, 2);

            $this->carteraRepository->updateCliente($cliente, [
                'saldo_credito' => $saldoNuevo,
            ]);

            $nombreCliente = trim($cliente->nombre . ' ' . ($cliente->apellidos ?? ''));

            $this->carteraRepository->createMovimientoCartera([
                'cliente_id' => $cliente->id,
                'tipo_movimiento' => 'prestamo',
                'origen_modulo' => 'prestamos_clientes',
                'origen_id' => $prestamo->id,
                'valor' => $valor,
                'saldo_anterior' => $saldoAnterior,
                'saldo_nuevo' => $saldoNuevo,
                'medio_pago' => $medioPago,
                'descripcion' => $observacion
                    ? "Préstamo #{$numero}: {$observacion}"
                    : "Préstamo en dinero #{$numero}",
                'user_id' => $user->id,
                'fecha_movimiento' => now(),
            ]);

            if ($desdeCaja && $caja) {
                $this->carteraRepository->createMovimientoCaja([
                    'caja_id' => $caja->id,
                    'tipo_movimiento' => 'egreso',
                    'categoria_movimiento' => 'prestamo_cliente',
                    'origen_modulo' => 'cartera',
                    'origen_id' => $prestamo->id,
                    'medio_pago' => $medioPago,
                    'monto' => $valor,
                    'descripcion' => "Préstamo #{$numero} a {$nombreCliente}" . ($observacion ? " ({$observacion})" : ''),
                    'user_id' => $user->id,
                    'fecha_movimiento' => now(),
                ]);
            }

            if ($turnoId) {
                $totalesTurno = $this->turnoRepository->recalcularTotalesTurno($turnoId);
                \App\Models\TurnoIslero::where('id', $turnoId)->update($totalesTurno);
            }

            return $this->carteraRepository->findPrestamoById($prestamo->id);
        });
    }

    public function anularPrestamo(int $id, string $motivo, User $user): PrestamoCliente
    {
        return DB::transaction(function () use ($id, $motivo, $user) {
            if (!$user->can('anular_prestamos_cliente')) {
                throw new HttpException(403, 'No tienes permiso para anular préstamos.');
            }

            $prestamo = PrestamoCliente::query()
                ->with(['cliente', 'turnoIslero', 'caja', 'aplicaciones'])
                ->lockForUpdate()
                ->find($id);

            if (!$prestamo) {
                throw new HttpException(404, 'Préstamo no encontrado.');
            }

            if ($prestamo->estado === 'anulado') {
                throw new HttpException(422, 'El préstamo ya se encuentra anulado.');
            }

            if ($prestamo->aplicaciones->isNotEmpty() || round((float) $prestamo->saldo_pendiente, 2) !== round((float) $prestamo->valor_original, 2)) {
                throw new HttpException(
                    422,
                    'No se puede anular un préstamo que ya tiene abonos aplicados.'
                );
            }

            if ($prestamo->turno_islero_id) {
                $turno = $prestamo->turnoIslero;
                if ($turno && $turno->estado === 'cerrado') {
                    throw new HttpException(
                        422,
                        'No se puede anular el préstamo porque el turno donde fue registrado ya se encuentra cerrado definitivamente.'
                    );
                }
            }

            $motivoLimpio = trim($motivo);
            if ($motivoLimpio === '') {
                throw new HttpException(422, 'Debe indicar el motivo de la anulación.');
            }

            $cliente = Cliente::query()
                ->where('id', $prestamo->cliente_id)
                ->lockForUpdate()
                ->first();

            $valorOriginal = round((float) $prestamo->valor_original, 2);

            $prestamo->update([
                'estado' => 'anulado',
                'saldo_pendiente' => 0,
                'fecha_anulacion' => now(),
                'user_anulacion_id' => $user->id,
                'motivo_anulacion' => $motivoLimpio,
            ]);

            if ($cliente) {
                $saldoAnterior = (float) $cliente->saldo_credito;
                $saldoVentas = (float) $this->carteraRepository->getVentasPendientesCliente($cliente->id)->sum('saldo_pendiente');
                $saldoIniciales = (float) $this->carteraRepository->getSaldosInicialesPendientesCliente($cliente->id)->sum('saldo_pendiente');
                $saldoPrestamos = (float) $this->carteraRepository->getPrestamosPendientesCliente($cliente->id)->sum('saldo_pendiente');
                $saldoNuevo = round($saldoVentas + $saldoIniciales + $saldoPrestamos, 2);

                $this->carteraRepository->updateCliente($cliente, [
                    'saldo_credito' => $saldoNuevo,
                ]);

                $this->carteraRepository->createMovimientoCartera([
                    'cliente_id' => $cliente->id,
                    'tipo_movimiento' => 'anulacion_prestamo',
                    'origen_modulo' => 'prestamos_clientes',
                    'origen_id' => $prestamo->id,
                    'valor' => $valorOriginal,
                    'saldo_anterior' => $saldoAnterior,
                    'saldo_nuevo' => $saldoNuevo,
                    'medio_pago' => $prestamo->medio_pago,
                    'descripcion' => "Anulación de préstamo #{$prestamo->numero}: {$motivoLimpio}",
                    'user_id' => $user->id,
                    'fecha_movimiento' => now(),
                ]);
            }

            // Si el préstamo salió directamente de una caja (sin turno), revertimos el egreso en caja
            if ($prestamo->caja_id && !$prestamo->turno_islero_id) {
                $caja = $this->carteraRepository->findCajaById((int) $prestamo->caja_id);
                if ($caja && $caja->estado === 'abierta') {
                    $this->carteraRepository->createMovimientoCaja([
                        'caja_id' => $caja->id,
                        'tipo_movimiento' => 'ingreso',
                        'categoria_movimiento' => 'anulacion_prestamo_cliente',
                        'origen_modulo' => 'cartera',
                        'origen_id' => $prestamo->id,
                        'medio_pago' => $prestamo->medio_pago,
                        'monto' => $valorOriginal,
                        'descripcion' => "Reversión por anulación de préstamo #{$prestamo->numero}: {$motivoLimpio}",
                        'user_id' => $user->id,
                        'fecha_movimiento' => now(),
                    ]);
                }
            }

            if ($prestamo->turno_islero_id) {
                $totalesTurno = $this->turnoRepository->recalcularTotalesTurno($prestamo->turno_islero_id);
                \App\Models\TurnoIslero::where('id', $prestamo->turno_islero_id)->update($totalesTurno);
            }

            return $this->carteraRepository->findPrestamoById($prestamo->id);
        });
    }

    protected function generarNumeroPrestamo(): string
    {
        $ultimoId = (int) (PrestamoCliente::query()->lockForUpdate()->max('id') ?? 0);
        $siguiente = $ultimoId + 1;

        do {
            $numero = 'PREST-' . str_pad((string) $siguiente, 6, '0', STR_PAD_LEFT);
            $siguiente++;
        } while (PrestamoCliente::query()->where('numero', $numero)->exists());

        return $numero;
    }
}
