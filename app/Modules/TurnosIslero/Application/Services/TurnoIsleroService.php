<?php

namespace App\Modules\TurnosIslero\Application\Services;

use App\Models\TurnoIslero;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use App\Modules\TurnosIslero\Application\DTOs\AbrirTurnoIsleroDTO;
use App\Modules\TurnosIslero\Application\DTOs\CerrarTurnoIsleroDTO;
use App\Modules\TurnosIslero\Application\Interfaces\TurnoIsleroRepositoryInterface;
use App\Modules\Ventas\Application\Interfaces\VentaRepositoryInterface;
use App\Modules\Ventas\Application\Services\VentaService;
use App\Modules\Cartera\Application\Services\CarteraService;
use App\Modules\TurnosIslero\Application\DTOs\SolicitarCierreTurnoIsleroDTO;
use Illuminate\Support\Collection;

class TurnoIsleroService
{

    public function __construct(
        protected TurnoIsleroRepositoryInterface $turnoRepository,
        protected VentaRepositoryInterface $ventaRepository,
        protected VentaService $ventaService,
        protected CarteraService $carteraService
    ) {}

    public function getAll(array $filters = [])
    {
        return $this->turnoRepository->getAll($filters);
    }

    public function findById(int $id): TurnoIslero
    {
        $turno = $this->turnoRepository->findById($id);

        if (!$turno) {
            throw new HttpException(404, 'Turno no encontrado.');
        }

        return $turno;
    }

    public function actual(int $userId): ?TurnoIslero
    {
        return $this->turnoRepository->getTurnoAbiertoByUser($userId);
    }

    public function abrir(AbrirTurnoIsleroDTO $dto): TurnoIslero
    {
        return DB::transaction(function () use ($dto) {

            if ($this->turnoRepository->existsTurnoAbiertoByUser($dto->user_id)) {
                throw new HttpException(422, 'Ya tienes un turno abierto.');
            }

            $user = \App\Models\User::find($dto->user_id);
            $requiereCombustible = $user && $user->can('vender_combustible');

            if ($requiereCombustible && empty($dto->mangueras)) {
                throw new HttpException(422, 'Debe seleccionar al menos una manguera.');
            }

            $manguerasSeleccionadas = collect();

            if (!empty($dto->mangueras)) {
                $manguerasSeleccionadas = $this->turnoRepository->getManguerasByIds($dto->mangueras);

                if ($manguerasSeleccionadas->count() !== count(array_unique($dto->mangueras))) {
                    throw new HttpException(422, 'Una o más mangueras seleccionadas no existen.');
                }

                foreach ($manguerasSeleccionadas as $manguera) {
                    if (!(bool) $manguera->is_active) {
                        throw new HttpException(422, "La manguera {$manguera->nombre} está inactiva.");
                    }

                    if ((int) $manguera->bomba?->estacion_id !== (int) $dto->estacion_id) {
                        throw new HttpException(422, "La manguera {$manguera->nombre} no pertenece a la estación seleccionada.");
                    }
                }

                $ocupadas = $this->turnoRepository
                    ->getManguerasOcupadasEnTurnosAbiertos($dto->estacion_id)
                    ->toArray();

                $manguerasOcupadasSeleccionadas = array_values(array_intersect($dto->mangueras, $ocupadas));

                if (count($manguerasOcupadasSeleccionadas) > 0) {
                    throw new HttpException(422, 'Una o más mangueras seleccionadas ya están asignadas a un turno abierto.');
                }

                $lecturasFaltantes = $this->getLecturasInicialesFaltantes(
                    $manguerasSeleccionadas,
                    $dto->lecturas_iniciales
                );

                if (count($lecturasFaltantes) > 0) {
                    throw ValidationException::withMessages([
                        'lecturas_iniciales_faltantes' => $lecturasFaltantes,
                    ]);
                }
            }

            $turno = $this->turnoRepository->createTurno([
                'estacion_id' => $dto->estacion_id,
                'user_id' => $dto->user_id,
                'fecha_apertura' => now(),
                'fecha_cierre' => null,
                'estado' => 'abierto',
                'observacion_apertura' => $dto->observacion_apertura,
            ]);

            if (!empty($dto->mangueras)) {
                $this->turnoRepository->asignarMangueras($turno, $dto->mangueras);

                foreach ($manguerasSeleccionadas as $manguera) {
                    $lecturaInicial = $this->resolverLecturaInicial(
                        $manguera->id,
                        $dto->lecturas_iniciales
                    );

                    $precioVigente = $this->turnoRepository->getPrecioVigenteProducto(
                        $manguera->producto_id
                    );

                    if ($precioVigente === null) {
                        throw new HttpException(
                            422,
                            "El producto {$manguera->producto?->nombre} no tiene precio de combustible vigente."
                        );
                    }

                    $this->turnoRepository->createLectura([
                        'turno_islero_id' => $turno->id,
                        'manguera_id' => $manguera->id,
                        'lectura_inicial' => $lecturaInicial,
                        'lectura_final' => null,
                        'galones_vendidos' => 0,
                        'precio_galon' => $precioVigente,
                        'total_venta' => 0,
                    ]);
                }
            }

            return $this->findById($turno->id);
        });
    }

    private function getLecturasInicialesFaltantes($mangueras, array $lecturasIniciales): array
    {
        $faltantes = [];

        foreach ($mangueras as $manguera) {
            $tieneLecturaEnRequest = collect($lecturasIniciales)
                ->contains(fn ($item) => (int) $item['manguera_id'] === (int) $manguera->id);

            $ultimaLectura = $this->turnoRepository->getUltimaLecturaFinalByManguera($manguera->id);
            $tieneLecturaAnterior = $ultimaLectura && $ultimaLectura->lectura_final !== null;

            if (!$tieneLecturaEnRequest && !$tieneLecturaAnterior) {
                $faltantes[] = [
                    'manguera_id' => $manguera->id,
                    'codigo' => $manguera->codigo,
                    'nombre' => $manguera->nombre,
                    'producto' => $manguera->producto ? [
                        'id' => $manguera->producto->id,
                        'codigo' => $manguera->producto->codigo,
                        'nombre' => $manguera->producto->nombre,
                    ] : null,
                    'bomba' => $manguera->bomba ? [
                        'id' => $manguera->bomba->id,
                        'codigo' => $manguera->bomba->codigo,
                        'nombre' => $manguera->bomba->nombre,
                    ] : null,
                ];
            }
        }

        return $faltantes;
    }

    private function resolverLecturaInicial(int $mangueraId, array $lecturasIniciales): float
    {
        foreach ($lecturasIniciales as $item) {
            if ((int) $item['manguera_id'] === $mangueraId) {
                return (float) $item['lectura_inicial'];
            }
        }

        $ultimaLectura = $this->turnoRepository->getUltimaLecturaFinalByManguera($mangueraId);

        if ($ultimaLectura && $ultimaLectura->lectura_final !== null) {
            return (float) $ultimaLectura->lectura_final;
        }

        throw new HttpException(
            422,
            "Debe enviar lectura inicial para la manguera {$mangueraId}, porque no tiene lectura anterior."
        );
    }

    public function cerrar(CerrarTurnoIsleroDTO $dto): TurnoIslero
    {
        return DB::transaction(function () use ($dto) {

            $turno = $this->findById($dto->turno_id);

            $manguerasAsignadas = $turno->lecturas
                ->pluck('manguera_id')
                ->map(fn ($id) => (int) $id)
                ->toArray();

            $turnoAnteriorSinCerrar = $this->turnoRepository->getTurnoAnteriorSinCerrar(
                    $turno->id,
                    $manguerasAsignadas
                );

            if ($turnoAnteriorSinCerrar) {
                throw new HttpException(
                    422,
                    "Primero debes cerrar el turno #{$turnoAnteriorSinCerrar->id}, "
                    . "que es anterior y comparte una o más mangueras."
                );
            }

            if (!$turno) {
                throw new HttpException(
                    404,
                    'Turno no encontrado.'
                );
            }

            if ($turno->estado !== 'pendiente_cierre') {
                throw new HttpException(
                    422,
                    'Solo se pueden cerrar turnos pendientes de cierre.'
                );
            }

            /*
            * El usuario que ejecuta el cierre puede ser:
            * - el mismo islero
            * - un administrador autorizado
            */

            $totalVentasCombustibleFisica = 0;

            if ($turno->lecturas->isNotEmpty()) {
                $manguerasAsignadas = $turno->lecturas
                    ->pluck('manguera_id')
                    ->map(fn ($id) => (int) $id)
                    ->toArray();

                $manguerasEnviadas = collect($dto->lecturas_finales)
                    ->pluck('manguera_id')
                    ->map(fn ($id) => (int) $id)
                    ->toArray();

                $faltantes = array_diff(
                    $manguerasAsignadas,
                    $manguerasEnviadas
                );

                if (!empty($faltantes)) {
                    throw new HttpException(
                        422,
                        'Debe enviar lectura final para todas las mangueras del turno.'
                    );
                }

                $extras = array_diff(
                    $manguerasEnviadas,
                    $manguerasAsignadas
                );

                if (!empty($extras)) {
                    throw new HttpException(
                        422,
                        'Se enviaron mangueras que no pertenecen al turno.'
                    );
                }

                $usuarioAprobador = \App\Models\User::find($dto->user_id);
                $puedeEditarLecturaInicial = $usuarioAprobador && $usuarioAprobador->can('aprobar_cierres_turnos_islero');

                foreach ($dto->lecturas_finales as $item) {
                    $mangueraId = (int) $item['manguera_id'];
                    $lecturaFinal = (float) $item['lectura_final'];

                    $lectura = $this->turnoRepository
                        ->findLecturaByTurnoAndManguera(
                            $turno->id,
                            $mangueraId
                        );

                    if (!$lectura) {
                        throw new HttpException(
                            422,
                            "La manguera {$mangueraId} no pertenece al turno."
                        );
                    }

                    $lecturaInicialEfectiva = (float) $lectura->lectura_inicial;
                    $actualizarLecturaInicial = false;

                    if (
                        $puedeEditarLecturaInicial
                        && array_key_exists('lectura_inicial', $item)
                        && $item['lectura_inicial'] !== null
                        && $item['lectura_inicial'] !== ''
                    ) {
                        $nuevaLecturaInicial = round((float) $item['lectura_inicial'], 3);
                        if ($nuevaLecturaInicial < 0) {
                            throw new HttpException(
                                422,
                                "La lectura inicial de la manguera {$mangueraId} no puede ser negativa."
                            );
                        }
                        if ($nuevaLecturaInicial !== round($lecturaInicialEfectiva, 3)) {
                            $lecturaInicialEfectiva = $nuevaLecturaInicial;
                            $actualizarLecturaInicial = true;
                        }
                    }

                    if ($lecturaFinal < $lecturaInicialEfectiva) {
                        throw new HttpException(
                            422,
                            "La lectura final de la manguera {$mangueraId} no puede ser menor que la lectura inicial."
                        );
                    }

                    $galonesVendidos = round(
                        $lecturaFinal - $lecturaInicialEfectiva,
                        3
                    );

                    $totalVentaFisica = round(
                        $galonesVendidos * (float) $lectura->precio_galon,
                        2
                    );

                    $datosLectura = [
                        'lectura_final' => $lecturaFinal,
                        'galones_vendidos' => $galonesVendidos,
                        'total_venta' => $totalVentaFisica,
                    ];

                    if ($actualizarLecturaInicial) {
                        $datosLectura['lectura_inicial'] = $lecturaInicialEfectiva;
                    }

                    $this->turnoRepository->updateLectura(
                        $lectura,
                        $datosLectura
                    );

                    $totalVentasCombustibleFisica += $totalVentaFisica;

                    $galonesSistema = $this->ventaRepository
                        ->sumGalonesCombustibleByTurnoAndManguera(
                            $turno->id,
                            $mangueraId
                        );

                    $galonesAjuste = round(
                        $galonesVendidos - (float) $galonesSistema,
                        3
                    );

                    if ($galonesAjuste > 0) {
                        $this->descontarInventarioCombustible(
                            $turno,
                            $lectura,
                            $galonesAjuste,
                            $dto->user_id
                        );
                    }
                }

                $totalVentasCombustibleFisica = round(
                    $totalVentasCombustibleFisica,
                    2
                );

                /*
                * Crear la venta AJT después de tener las lecturas finales.
                */
                $this->ventaService->crearVentaAjusteTurno(
                    $turno,
                    $turno->lecturas()
                        ->with('manguera.producto.categoriaProducto')
                        ->get(),
                    (int) $turno->user_id
                );
            }

            /*
            * Procesar abonos pendientes de cartera del turno.
            */
            $this->carteraService->procesarAbonosPendientesTurno(
                $turno->id,
                $dto->user_id
            );

            /*
            * Recalcular todos los valores desde las ventas actuales.
            */
            $totalVentasCombustibleSistema =
                $this->turnoRepository
                    ->sumVentasCombustibleByTurno($turno->id);

            $totalVentasLubricantes =
                $this->turnoRepository
                    ->sumVentasLubricantesByTurno($turno->id);

            $totalCreditos =
                $this->turnoRepository
                    ->sumVentasCreditoByTurno($turno->id);

            $totalAbonos =
                $this->turnoRepository
                    ->sumAbonosByTurno($turno->id);

            $totalVentasCombustibleSistema = round(
                (float) $totalVentasCombustibleSistema,
                2
            );

            $totalVentasLubricantes = round(
                (float) $totalVentasLubricantes,
                2
            );

            $totalCreditos = round(
                (float) $totalCreditos,
                2
            );

            $totalAbonos = round(
                (float) $totalAbonos,
                2
            );

            $totalAnticipos = $this->turnoRepository
                ->sumAnticiposAplicadosByTurno($turno->id);

            $totalAnticipos = round(
                (float) $totalAnticipos,
                2
            );

            $totalPrestamos = round(
                (float) $this->turnoRepository->sumPrestamosByTurno($turno->id),
                2
            );

            $diferenciaCombustible = round(
                $totalVentasCombustibleFisica
                - $totalVentasCombustibleSistema,
                2
            );

            /*
            * Validar recaudo enviado contra el recaudo esperado.
            */
            $this->validarRecaudoDestinos(
                $turno,
                $dto
            );

            /*
            * Consolidar pagos.
            */
            $pagos = [
                'efectivo' => 0,
                'qr' => 0,
                'datafono' => 0,
                'transferencia' => 0,
                'consignacion' => 0,
            ];

            foreach ($dto->destinos_recaudo as $destino) {

                foreach ($destino['pagos'] as $medio => $valor) {

                    if (array_key_exists($medio, $pagos)) {
                        $pagos[$medio] += (float) ($valor ?? 0);
                    }
                }
            }

            foreach ($pagos as $medio => $valor) {
                $pagos[$medio] = round($valor, 2);
            }

            /*
            * Otros movimientos.
            */
            $otrosMovimientos = round(
                (float) $dto->otros_movimientos,
                2
            );

            /*
            * Total reportado.
            */
            $totalReportado = round(
                array_sum($pagos) + $otrosMovimientos + $totalAbonos,
                2
            );

            /*
            * Total esperado.
            */
            $totalRecaudoEsperado = round(
                $totalVentasCombustibleFisica
                + $totalVentasLubricantes
                - $totalCreditos
                - $totalAnticipos
                - $totalPrestamos
                + $totalAbonos,
                2
            );

            /*
            * Balance final.
            */
            $balanceFinal = round(
                $totalReportado - $totalRecaudoEsperado,
                2
            );

            /*
            * ============================================================
            * GUARDAR RECAUDO FINAL APROBADO
            * ============================================================
            *
            * Se eliminan los valores que había reportado el islero
            * y se guardan nuevamente los valores corregidos por
            * el administrador.
            */
            $turno->recaudos()->delete();

            foreach ($dto->destinos_recaudo as $destino) {

                $pagosDestino = $destino['pagos'] ?? [];

                $efectivo = round(
                    (float) ($pagosDestino['efectivo'] ?? 0),
                    2
                );

                $qr = round(
                    (float) ($pagosDestino['qr'] ?? 0),
                    2
                );

                $datafono = round(
                    (float) ($pagosDestino['datafono'] ?? 0),
                    2
                );

                $transferencia = round(
                    (float) ($pagosDestino['transferencia'] ?? 0),
                    2
                );

                $consignacion = round(
                    (float) ($pagosDestino['consignacion'] ?? 0),
                    2
                );

                $total = round(
                    $efectivo
                    + $qr
                    + $datafono
                    + $transferencia
                    + $consignacion,
                    2
                );

                $turno->recaudos()->create([
                    'destino_recaudo_id' =>
                        (int) $destino['destino_recaudo_id'],

                    'efectivo' => $efectivo,
                    'qr' => $qr,
                    'datafono' => $datafono,
                    'transferencia' => $transferencia,
                    'consignacion' => $consignacion,
                    'total' => $total,
                ]);
            }

            /*
            * Primero dejamos el turno completamente cerrado.
            */
            $this->turnoRepository->updateTurno(
                $turno,
                [
                    'fecha_cierre' => now(),
                    'estado' => 'cerrado',

                    'total_ventas_combustible' =>
                        $totalVentasCombustibleFisica,

                    'total_ventas_combustible_sistema' =>
                        $totalVentasCombustibleSistema,

                    'total_ventas_combustible_fisica' =>
                        $totalVentasCombustibleFisica,

                    'diferencia_combustible' =>
                        $diferenciaCombustible,

                    'total_ventas_lubricantes' =>
                        $totalVentasLubricantes,

                    'total_creditos' =>
                        $totalCreditos,

                    'total_prestamos' =>
                        $totalPrestamos,

                    'total_abonos' =>
                        $totalAbonos,

                    'pagos_efectivo' =>
                        $pagos['efectivo'],

                    'pagos_qr' =>
                        $pagos['qr'],

                    'pagos_datafono' =>
                        $pagos['datafono'],

                    'pagos_transferencia' =>
                        $pagos['transferencia'],

                    'pagos_consignacion' =>
                        $pagos['consignacion'],

                    'otros_movimientos' =>
                        $otrosMovimientos,

                    'otros_movimientos_detalle' =>
                        $dto->otros_movimientos_detalle,

                    'total_reportado' =>
                        $totalReportado,

                    'total_recaudo_esperado' =>
                        $totalRecaudoEsperado,

                    'total_sistema' =>
                        $totalRecaudoEsperado,

                    'balance_final' =>
                        $balanceFinal,

                    'observacion_cierre' =>
                        $dto->observacion_cierre,
                ]
            );

            /*
            * Los movimientos de caja SOLO se registran cuando
            * el turno ya quedó cerrado.
            */
            $this->registrarMovimientosCaja(
                $dto,
                $turno
            );

            $this->registrarMovimientosCajaAbonos(
                $turno,
                $dto->user_id
            );

            // Registrar automáticamente sobrante o faltante en cartera de empleados (tolerancia +/- $100)
            app(\App\Modules\Cartera\Application\Services\SobrantesFaltantesService::class)
                ->registrarDesdeCierreTurno($turno->fresh(), $dto->user_id);

            return $this->findById($turno->id);
        });
    }

    private function registrarMovimientosCajaAbonos(
        TurnoIslero $turno,
        int $userId
    ): void {
        $abonos = $this->turnoRepository
            ->getAbonosCarteraByTurno($turno->id);

        foreach ($abonos as $abono) {

            $movimientoExistente = $this->turnoRepository
                ->findMovimientoCajaByOrigenAndOrigenId(
                    'cartera',
                    $abono->id,
                    'abono_cartera'
                );

            if ($movimientoExistente) {
                continue;
            }

            if (!$abono->caja_id) {
                throw new HttpException(
                    422,
                    "El abono de cartera #{$abono->id} no tiene una caja asociada."
                );
            }

            $this->turnoRepository->createMovimientoCaja([
                'caja_id' => $abono->caja_id,
                'tipo_movimiento' => 'ingreso',
                'categoria_movimiento' => 'abono_cartera',
                'origen_modulo' => 'cartera',
                'origen_id' => $abono->id,
                'medio_pago' => $abono->medio_pago,
                'monto' => $abono->valor,
                'descripcion' => 'Abono cartera #' . $abono->id,
                'user_id' => $userId,
                'fecha_movimiento' => now(),
            ]);
        }
    }

    private function descontarInventarioCombustible(
        TurnoIslero $turno,
        $lectura,
        float $galonesVendidos,
        int $userId
    ): void {

        if ($galonesVendidos <= 0) {
            return;
        }

        $bodegaId = $turno->usuario->bodega_id;

        if (!$bodegaId) {

            throw new HttpException(
                422,
                'El usuario no tiene una bodega asignada.'
            );

        }

        $productoId = $lectura->manguera->producto_id;

        $inventario = $this->ventaRepository
            ->findInventario(
                $productoId,
                $bodegaId
            );

        if (!$inventario) {

            throw new HttpException(
                422,
                "No existe inventario para el producto {$productoId} en la bodega del usuario."
            );

        }

        if ((float) $inventario->cantidad < $galonesVendidos) {

            throw new HttpException(
                422,
                "Inventario insuficiente para cerrar el turno."
            );

        }

        $this->ventaRepository->decrementInventario(
            $productoId,
            $bodegaId,
            $galonesVendidos
        );

        $this->ventaRepository->createMovimientoInventario([

            'tipo_movimiento' => 'venta_combustible',

            'producto_id' => $productoId,

            'bodega_origen_id' => $bodegaId,

            'bodega_destino_id' => null,

            'cantidad' => $galonesVendidos,

            'observacion' => "Salida automática por cierre del turno #{$turno->id}",

            'user_id' => $userId,

        ]);
    }


    public function resumenCierre(int $id): array
    {
        $turno = $this->findById($id);

        $ventasProductos = $this->turnoRepository
            ->getVentasLubricantesDetalleByTurno($turno->id);

        $abonosRecibidos = $this->turnoRepository
            ->getAbonosDetalleByTurno($turno->id);

        if (!in_array($turno->estado, ['abierto', 'pendiente_cierre'], true)) {
            throw new HttpException(
                422,
                'Solo se puede consultar el resumen de cierre para turnos abiertos o pendientes de cierre.'
            );
        }

        $totalVentasCombustible = $this->turnoRepository
            ->sumVentasCombustibleByTurno($turno->id);

        $totalVentasLubricantes = $this->turnoRepository
            ->sumVentasLubricantesByTurno($turno->id);

        $totalCreditos = $this->turnoRepository
            ->sumVentasCreditoByTurno($turno->id);

        $totalAbonos = $this->turnoRepository
            ->sumAbonosByTurno($turno->id);

        $totalAnticipos = $this->turnoRepository
            ->sumAnticiposAplicadosByTurno($turno->id);

        $totalPrestamos = round(
            (float) $this->turnoRepository->sumPrestamosByTurno($turno->id),
            2
        );

        $ventasLubricantesDetalle = $this->turnoRepository
            ->getVentasLubricantesDetalleByTurno($turno->id);

        $abonosDetalle = $this->turnoRepository
            ->getAbonosDetalleByTurno($turno->id);

        $ventasProductos = $ventasLubricantesDetalle
            ->map(function ($detalle) {
                return [
                    'id' => $detalle['id'],
                    'nombre' => $detalle['nombre'],
                    'cantidad' => round((float) $detalle['cantidad'], 2),
                    'precio_unitario' => round((float) $detalle['precio_unitario'], 2),
                    'total' => round((float) $detalle['total'], 2),
                ];
            })
            ->values();

        $abonosRecibidos = $abonosDetalle
            ->map(function ($abono) {
                return [
                    'id' => $abono['id'],
                    'cliente' => $abono['cliente'],
                    'monto' => round((float) $abono['monto'], 2),
                    'fecha' => $abono['fecha']->toDateString(),
                ];
            })
            ->values();

        $resumen = $this->turnoRepository
            ->getResumenDestinosTurno($turno->id);

        $usuarioTurno = $turno->usuario ?? \App\Models\User::find($turno->user_id);

        $destinos = $this->turnoRepository
            ->getDestinosConCajaAbierta();

        $destinosRecaudo = [];

        foreach ($destinos as $destino) {
            if (!$this->esDestinoPermitidoParaUsuario($destino, $usuarioTurno)) {
                continue;
            }

            $destinosRecaudo[$destino->id] = [
                'destino_recaudo_id' => $destino->id,
                'codigo' => $destino->codigo,
                'nombre' => $destino->nombre,
                'pagos' => [
                    'efectivo' => 0,
                    'qr' => 0,
                    'datafono' => 0,
                    'transferencia' => 0,
                    'consignacion' => 0,
                ],
                'total' => 0,
            ];
        }

        foreach ($resumen as $item) {
            if (!isset($destinosRecaudo[$item->destino_recaudo_id])) {
                continue;
            }

            $destinosRecaudo[$item->destino_recaudo_id]['pagos'][$item->metodo_pago] =
                round((float) $item->total, 2);

            $destinosRecaudo[$item->destino_recaudo_id]['total'] = round(
                $destinosRecaudo[$item->destino_recaudo_id]['total']
                + (float) $item->total,
                2
            );
        }

        $destinosRecaudo = array_values($destinosRecaudo);

        // Si el usuario del turno NO maneja combustible (ej. vendedor de lubricantes) y registró préstamos,
        // el efectivo esperado de lubricantes se reduce por los préstamos entregados del recaudo físico.
        $tieneCombustibleEnDestinos = collect($destinosRecaudo)->contains(fn ($d) => ($d['codigo'] ?? '') === 'COMB');
        if (!$tieneCombustibleEnDestinos && $totalPrestamos > 0) {
            foreach ($destinosRecaudo as &$destItem) {
                if (($destItem['codigo'] ?? '') === 'LUBR') {
                    $nuevoEf = max(0, round((float) $destItem['pagos']['efectivo'] - $totalPrestamos, 2));
                    $diff = round((float) $destItem['pagos']['efectivo'] - $nuevoEf, 2);
                    $destItem['pagos']['efectivo'] = $nuevoEf;
                    $destItem['total'] = max(0, round((float) $destItem['total'] - $diff, 2));
                }
            }
            unset($destItem);
        }

        $totalReportadoSugerido = round(
            collect($destinosRecaudo)->sum('total') + (float) $totalAbonos,
            2
        );

        $totalSistema = round(
            (float) $totalVentasCombustible
            + (float) $totalVentasLubricantes
            - (float) $totalCreditos
            - (float) $totalAnticipos
            - (float) $totalPrestamos
            + (float) $totalAbonos,
            2
        );

        $lecturas = $turno->lecturas
            ->map(function ($lectura) use ($turno) {

                $precioGalon = round(
                    (float) $lectura->precio_galon,
                    2
                );

                $galonesVendidosSistema = $this->turnoRepository
                    ->sumGalonesCombustibleByTurnoAndManguera(
                        $turno->id,
                        $lectura->manguera_id
                    );

                $totalVentaSistema = $this->turnoRepository
                    ->sumTotalCombustibleByTurnoAndManguera(
                        $turno->id,
                        $lectura->manguera_id
                    );

                $lecturaSugerida = round(
                    (float) $lectura->lectura_inicial
                    + (float) $galonesVendidosSistema,
                    3
                );

                return [
                    'id' => $lectura->id,

                    'manguera_id' => $lectura->manguera_id,

                    'manguera' => $lectura->manguera ? [
                        'id' => $lectura->manguera->id,
                        'nombre' => $lectura->manguera->nombre,
                        'codigo' => $lectura->manguera->codigo,

                        'bomba' => $lectura->manguera->bomba ? [
                            'id' => $lectura->manguera->bomba->id,
                            'nombre' => $lectura->manguera->bomba->nombre,
                            'codigo' => $lectura->manguera->bomba->codigo,
                        ] : null,

                        'producto' => $lectura->manguera->producto ? [
                            'id' => $lectura->manguera->producto->id,
                            'codigo' => $lectura->manguera->producto->codigo,
                            'nombre' => $lectura->manguera->producto->nombre,
                        ] : null,
                    ] : null,

                    'lectura_inicial' => round(
                        (float) $lectura->lectura_inicial,
                        3
                    ),

                    'lectura_final' => $lectura->lectura_final !== null
                        ? round((float) $lectura->lectura_final, 3)
                        : null,

                    'precio_galon' => $precioGalon,

                    'galones_vendidos_sistema' => round(
                        (float) $galonesVendidosSistema,
                        2
                    ),

                    'total_venta_sistema' => round(
                        (float) $totalVentaSistema,
                        2
                    ),

                    'lectura_sugerida' => round(
                        (float) $lecturaSugerida,
                        3
                    ),

                    'galones_vendidos' => round(
                        (float) $lectura->galones_vendidos,
                        3
                    ),

                    'total_venta' => round(
                        (float) $lectura->total_venta,
                        2
                    ),
                ];
            })
            ->values();

        $descarguesInfo = $this->formatearDescarguesTurno($turno->id);

        return [
            'turno' => [
                'id' => $turno->id,
                'estado' => $turno->estado,
                'fecha_apertura' => $turno->fecha_apertura,

                'estacion' => $turno->estacion ? [
                    'id' => $turno->estacion->id,
                    'nombre' => $turno->estacion->nombre,
                    'codigo' => $turno->estacion->codigo,
                ] : null,

                'usuario' => $turno->usuario ? [
                    'id' => $turno->usuario->id,
                    'name' => $turno->usuario->name,
                    'email' => $turno->usuario->email,
                ] : null,
            ],

            'lecturas' => $lecturas,

            'ventas_productos' => $ventasProductos,

            'abonos_recibidos' => $abonosRecibidos,

            'destinos_recaudo' => $destinosRecaudo,

            'totales_pago_sugeridos' => [
                'creditos' => round((float) $totalCreditos, 2),
                'anticipos_aplicados' => round((float) $totalAnticipos, 2),
                'prestamos' => $totalPrestamos,
                'total_reportado_sugerido' => $totalReportadoSugerido,
            ],

            'total_por_destinos' => round(
                collect($destinosRecaudo)->sum('total'),
                2
            ),

            'totales_sistema' => [
                'ventas_combustible' => round(
                    (float) $totalVentasCombustible,
                    2
                ),

                'ventas_lubricantes' => round(
                    (float) $totalVentasLubricantes,
                    2
                ),

                'creditos' => round(
                    (float) $totalCreditos,
                    2
                ),

                'prestamos' => $totalPrestamos,

                'abonos' => round(
                    (float) $totalAbonos,
                    2
                ),

                'anticipos_aplicados' => round(
                    (float) $totalAnticipos,
                    2
                ),

                'total_sistema' => $totalSistema,
            ],

            'balance_preliminar' => round(
                $totalReportadoSugerido - $totalSistema,
                2
            ),

            'descargues' => $descarguesInfo['descargues'],
            'total_descargues' => $descarguesInfo['total_descargues'],

            'nota' => 'La lectura sugerida se calcula con las ventas de combustible registradas por manguera. El islero debe confirmarla o corregirla con la lectura física real.',
        ];
    }

    public function manguerasDisponibles(int $estacionId): array
    {
        $mangueras = $this->turnoRepository->getManguerasDisponiblesByEstacion($estacionId);

        return $mangueras->map(function ($manguera) {
            $ultimaLectura = $this->turnoRepository->getUltimaLecturaFinalByManguera($manguera->id);

            return [
                'id' => $manguera->id,
                'codigo' => $manguera->codigo,
                'nombre' => $manguera->nombre,
                'bomba' => $manguera->bomba ? [
                    'id' => $manguera->bomba->id,
                    'codigo' => $manguera->bomba->codigo,
                    'nombre' => $manguera->bomba->nombre,
                ] : null,
                'producto' => $manguera->producto ? [
                    'id' => $manguera->producto->id,
                    'codigo' => $manguera->producto->codigo,
                    'nombre' => $manguera->producto->nombre,
                ] : null,
                'ultima_lectura_final' => $ultimaLectura ? (float) $ultimaLectura->lectura_final : null,
                'requiere_lectura_inicial' => !$ultimaLectura || $ultimaLectura->lectura_final === null,
            ];
        })->values()->toArray();
    }


    private function registrarMovimientosCaja(
        CerrarTurnoIsleroDTO $dto,
        TurnoIslero $turno
    ): void {

        foreach ($dto->destinos_recaudo as $destino) {

            $destinoRecaudoId = (int) $destino['destino_recaudo_id'];

            foreach ($destino['pagos'] as $medioPago => $valor) {

                $valor = (float) ($valor ?? 0);

                if ($valor <= 0) {
                    continue;
                }

                /*
                * Evitar duplicar movimientos de caja para el mismo turno,
                * destino y medio de pago.
                */
                $movimientoExistente = $this->turnoRepository->findMovimientoCajaByOrigenMedioPagoAndDestino(
                        'turnos_islero',
                        $turno->id,
                        $medioPago,
                        $destinoRecaudoId
                    );

                if ($movimientoExistente) {
                    continue;
                }

                $tipoCaja = $this->resolverTipoCaja($medioPago);

                $caja = $this->ventaRepository
                    ->getCajaAbiertaByTipoAndDestino(
                        $tipoCaja,
                        $destinoRecaudoId
                    );

                if (!$caja) {
                    throw new HttpException(
                        422,
                        "No existe una caja abierta para el medio de pago {$medioPago} y el destino de recaudo {$destinoRecaudoId}."
                    );
                }

                $movimientoExistente = $this->turnoRepository
                    ->findMovimientoCajaByOrigenMedioPagoAndDestino(
                        'turnos_islero',
                        $turno->id,
                        $medioPago,
                        $destinoRecaudoId
                    );

                if ($movimientoExistente) {
                    continue;
                }

                $this->turnoRepository
                    ->createMovimientoCaja([
                        'caja_id' => $caja->id,
                        'tipo_movimiento' => 'ingreso',
                        'categoria_movimiento' => 'cierre_turno',
                        'origen_modulo' => 'turnos_islero',
                        'origen_id' => $turno->id,
                        'medio_pago' => $medioPago,
                        'monto' => $valor,
                        'descripcion' => 'Cierre turno islero #' . $turno->id,
                        'user_id' => $dto->user_id,
                        'fecha_movimiento' => now(),
                    ]);
            }
        }
    }

    private function esDestinoPermitidoParaUsuario($destino, ?\App\Models\User $user): bool
    {
        if (!$user) {
            return true;
        }

        if ($destino->codigo === 'COMB') {
            return $user->can('vender_combustible');
        }

        if ($destino->codigo === 'LUBR') {
            return $user->can('vender_lubricantes');
        }

        return true;
    }

    private function validarRecaudoDestinos(
        TurnoIslero $turno,
        CerrarTurnoIsleroDTO $dto
    ): void {

        $usuarioTurno = $turno->usuario ?? \App\Models\User::find($turno->user_id);

        $destinos = $this->turnoRepository
            ->getDestinosConCajaAbierta();

        $esperado = [];

        foreach ($destinos as $destino) {

            if (!$this->esDestinoPermitidoParaUsuario($destino, $usuarioTurno)) {
                continue;
            }

            $esperado[$destino->id] = [

                'codigo' => $destino->codigo,

                'nombre' => $destino->nombre,

                'efectivo' => 0,

                'qr' => 0,

                'datafono' => 0,

                'transferencia' => 0,

                'consignacion' => 0,

            ];
        }

        $resumenSistema = $this->turnoRepository
            ->getResumenDestinosTurno($turno->id);

        foreach ($resumenSistema as $item) {

            if (!isset($esperado[$item->destino_recaudo_id])) {
                continue;
            }

            $esperado[$item->destino_recaudo_id][$item->metodo_pago] =
                (float) $item->total;
        }

        // Si el turno NO tiene destino COMB (ej. vendedor solo lubricantes) y registró préstamos,
        // el efectivo esperado de LUBR se descuenta por el monto prestado en efectivo.
        $tieneComb = collect($esperado)->contains(fn ($d) => ($d['codigo'] ?? '') === 'COMB');
        if (!$tieneComb) {
            $totalPrestamosTurno = round((float) $this->turnoRepository->sumPrestamosByTurno($turno->id), 2);
            if ($totalPrestamosTurno > 0) {
                foreach ($esperado as $dId => $dInfo) {
                    if (($dInfo['codigo'] ?? '') === 'LUBR') {
                        $esperado[$dId]['efectivo'] = max(0, round((float) $dInfo['efectivo'] - $totalPrestamosTurno, 2));
                    }
                }
            }
        }

        $enviados = [];

        foreach ($dto->destinos_recaudo as $destino) {

            $destinoId = (int) $destino['destino_recaudo_id'];

            $enviados[] = $destinoId;

            if (!isset($esperado[$destinoId])) {

                throw new HttpException(
                    422,
                    "El destino de recaudo {$destinoId} no tiene una caja abierta."
                );
            }


            if ($esperado[$destinoId]['codigo'] === 'COMB') {
                continue;
            }

            foreach (
                [
                    'efectivo',
                    'qr',
                    'datafono',
                    'transferencia',
                    'consignacion',
                ] as $medio
            ) {

                $valorSistema =
                    (float) ($esperado[$destinoId][$medio] ?? 0);

                $valorEnviado =
                    (float) ($destino['pagos'][$medio] ?? 0);

                if (round($valorSistema, 2) !== round($valorEnviado, 2)) {

                    throw new HttpException(
                        422,
                        "El valor de {$medio} para {$esperado[$destinoId]['nombre']} no coincide con el sistema."
                    );
                }
            }
        }

        $faltantes = array_diff(
            array_keys($esperado),
            $enviados
        );

        if (!empty($faltantes)) {

            throw new HttpException(
                422,
                'Faltan destinos de recaudo por reportar.'
            );
        }
    }

    private function resolverTipoCaja(
        string $metodoPago
    ): string
    {
        return match ($metodoPago) {

            'efectivo' => 'efectivo',

            'qr',
            'transferencia',
            'datafono',
            'consignacion',
            'digital' => 'digital',

            default => throw new HttpException(
                422,
                "Método de pago {$metodoPago} inválido."
            ),
        };
    }

    public function solicitarCierre(
        SolicitarCierreTurnoIsleroDTO $dto
    ): TurnoIslero {
        return DB::transaction(function () use ($dto) {

            $turno = $this->turnoRepository->findById($dto->turno_id);

            if (!$turno) {
                throw new HttpException(
                    404,
                    'El turno no existe.'
                );
            }

            if ((int) $turno->user_id !== (int) $dto->user_id) {
                throw new HttpException(
                    403,
                    'El turno no pertenece al usuario autenticado.'
                );
            }

            if ($turno->estado !== 'abierto') {
                throw new HttpException(
                    422,
                    'El turno no puede ser enviado a cierre en su estado actual.'
                );
            }

            if ($turno->lecturas->isNotEmpty()) {
                $manguerasAsignadas = $turno->lecturas
                    ->pluck('manguera_id')
                    ->map(fn ($id) => (int) $id)
                    ->toArray();

                $manguerasEnviadas = collect($dto->lecturas_finales)
                    ->pluck('manguera_id')
                    ->map(fn ($id) => (int) $id)
                    ->toArray();

                $faltantes = array_diff(
                    $manguerasAsignadas,
                    $manguerasEnviadas
                );

                if (!empty($faltantes)) {
                    throw new HttpException(
                        422,
                        'Debe enviar lectura final para todas las mangueras del turno.'
                    );
                }

                $extras = array_diff(
                    $manguerasEnviadas,
                    $manguerasAsignadas
                );

                if (!empty($extras)) {
                    throw new HttpException(
                        422,
                        'Se enviaron mangueras que no pertenecen al turno.'
                    );
                }

                foreach ($dto->lecturas_finales as $item) {
                    $mangueraId = (int) $item['manguera_id'];

                    $lectura = $this->turnoRepository
                        ->findLecturaByTurnoAndManguera(
                            $turno->id,
                            $mangueraId
                        );

                    if (!$lectura) {
                        throw new HttpException(
                            422,
                            "La manguera {$mangueraId} no pertenece al turno."
                        );
                    }

                    $lecturaFinal = (float) $item['lectura_final'];
                    $lecturaInicial = (float) $lectura->lectura_inicial;

                    if ($lecturaFinal < $lecturaInicial) {
                        throw new HttpException(
                            422,
                            "La lectura final de la manguera {$mangueraId} no puede ser menor que la lectura inicial."
                        );
                    }

                    $galonesVendidos = round(
                        $lecturaFinal - $lecturaInicial,
                        3
                    );

                    $precioGalon = round(
                        (float) $lectura->precio_galon,
                        2
                    );

                    $totalVentaFisica = round(
                        $galonesVendidos * $precioGalon,
                        2
                    );

                    $this->turnoRepository->updateLectura(
                        $lectura,
                        [
                            'lectura_final' => $lecturaFinal,
                            'galones_vendidos' => $galonesVendidos,
                            'total_venta' => $totalVentaFisica,
                        ]
                    );
                }
            }

            foreach ($dto->destinos_recaudo as $destino) {

                $pagos = $destino['pagos'] ?? [];

                $efectivo = round(
                    (float) ($pagos['efectivo'] ?? 0),
                    2
                );

                $qr = round(
                    (float) ($pagos['qr'] ?? 0),
                    2
                );

                $datafono = round(
                    (float) ($pagos['datafono'] ?? 0),
                    2
                );

                $transferencia = round(
                    (float) ($pagos['transferencia'] ?? 0),
                    2
                );

                $consignacion = round(
                    (float) ($pagos['consignacion'] ?? 0),
                    2
                );

                $total = round(
                    $efectivo
                    + $qr
                    + $datafono
                    + $transferencia
                    + $consignacion,
                    2
                );

                $turno->recaudos()->updateOrCreate(
                    [
                        'destino_recaudo_id' =>
                            (int) $destino['destino_recaudo_id'],
                    ],
                    [
                        'efectivo' => $efectivo,
                        'qr' => $qr,
                        'datafono' => $datafono,
                        'transferencia' => $transferencia,
                        'consignacion' => $consignacion,
                        'total' => $total,
                    ]
                );
            }

            $this->turnoRepository->updateTurno(
                $turno,
                [
                    'estado' => 'pendiente_cierre',

                    'otros_movimientos' => round(
                        (float) $dto->otros_movimientos,
                        2
                    ),

                    'otros_movimientos_detalle' =>
                        $dto->otros_movimientos_detalle,

                    'observacion_cierre' =>
                        $dto->observacion_cierre,
                ]
            );

            return $this->findById($turno->id)->load([
                'recaudos.destinoRecaudo',
            ]);
        });
    }

    public function revisionCierre(int $id): array
    {
        $turno = $this->turnoRepository->findById($id);

        if (!$turno) {
            throw new HttpException(
                404,
                'Turno no encontrado.'
            );
        }

        if ($turno->estado !== 'pendiente_cierre') {
            throw new HttpException(
                422,
                'El turno no se encuentra pendiente de revisión.'
            );
        }

        /*
        * Cargar toda la información actual del turno.
        */
        $turno->load([
            'estacion',
            'usuario',
            'lecturas.manguera.producto',
            'recaudos.destinoRecaudo',
        ]);

        /*
        * Recalcular información actual del turno.
        */
        $totalVentasCombustibleSistema =
            $this->turnoRepository
                ->sumVentasCombustibleByTurno($turno->id);

        $totalVentasLubricantes =
            $this->turnoRepository
                ->sumVentasLubricantesByTurno($turno->id);

        $totalCreditos =
            $this->turnoRepository
                ->sumVentasCreditoByTurno($turno->id);

        $totalAbonos =
            $this->turnoRepository
                ->sumAbonosByTurno($turno->id);

        $totalAnticipos =
            $this->turnoRepository
                ->sumAnticiposAplicadosByTurno($turno->id);

        $totalPrestamos = round(
            (float) $this->turnoRepository->sumPrestamosByTurno($turno->id),
            2
        );

        /*
        * Combustible físico según las lecturas actualmente guardadas.
        */
        $totalVentasCombustibleFisica = round(
            $turno->lecturas->sum(function ($lectura) {
                return (float) $lectura->total_venta;
            }),
            2
        );

        $diferenciaCombustible = round(
            $totalVentasCombustibleFisica
            - (float) $totalVentasCombustibleSistema,
            2
        );

        /*
        * Resumen de pagos por destino.
        */
        $resumenDestinos = $this->turnoRepository
            ->getResumenDestinosTurno($turno->id);

        $usuarioTurno = $turno->usuario ?? \App\Models\User::find($turno->user_id);

        /*
        * Destinos que actualmente tienen caja abierta.
        */
        $destinosCaja = $this->turnoRepository
            ->getDestinosConCajaAbierta();

        $destinos = [];

        foreach ($destinosCaja as $destino) {
            if (!$this->esDestinoPermitidoParaUsuario($destino, $usuarioTurno)) {
                continue;
            }

            $destinos[$destino->id] = [
                'destino_recaudo_id' => (int) $destino->id,
                'codigo' => $destino->codigo,
                'nombre' => $destino->nombre,
                'pagos' => [
                    'efectivo' => 0,
                    'qr' => 0,
                    'datafono' => 0,
                    'transferencia' => 0,
                    'consignacion' => 0,
                ],
                'total' => 0,
            ];
        }

        foreach ($resumenDestinos as $item) {
            if (!isset($destinos[$item->destino_recaudo_id])) {
                continue;
            }

            $metodo = $item->metodo_pago;

            if (
                array_key_exists(
                    $metodo,
                    $destinos[$item->destino_recaudo_id]['pagos']
                )
            ) {
                $monto = round((float) $item->total, 2);

                $destinos[$item->destino_recaudo_id]['pagos'][$metodo] =
                    $monto;

                $destinos[$item->destino_recaudo_id]['total'] = round(
                    $destinos[$item->destino_recaudo_id]['total'] + $monto,
                    2
                );
            }
        }

        foreach ($destinos as $destinoId => &$itemDestino) {
            $recaudoModel = $turno->recaudos
                ->firstWhere('destino_recaudo_id', $destinoId);

            $itemDestino['recaudo_islero'] = [
                'efectivo' => $recaudoModel ? round((float) $recaudoModel->efectivo, 2) : 0,
                'qr' => $recaudoModel ? round((float) $recaudoModel->qr, 2) : 0,
                'datafono' => $recaudoModel ? round((float) $recaudoModel->datafono, 2) : 0,
                'transferencia' => $recaudoModel ? round((float) $recaudoModel->transferencia, 2) : 0,
                'consignacion' => $recaudoModel ? round((float) $recaudoModel->consignacion, 2) : 0,
            ];

            $itemDestino['total_recaudo_islero'] = $recaudoModel
                ? round((float) $recaudoModel->total, 2)
                : 0;
        }
        unset($itemDestino);

        /*
        * Información de ventas de lubricantes.
        */
        $lubricantes = $this->turnoRepository
            ->getVentasLubricantesDetalleByTurno($turno->id)
            ->map(function ($lubricante) {
                return [
                    'id' => $lubricante['id'],
                    'nombre' => $lubricante['nombre'],
                    'cantidad' => round((float) $lubricante['cantidad'], 2),
                    'precio_unitario' => round(
                        (float) $lubricante['precio_unitario'],
                        2
                    ),
                    'total' => round((float) $lubricante['total'], 2),
                ];
            })
            ->values();

        /*
        * Información de abonos.
        */
        $abonos = $this->turnoRepository
            ->getAbonosDetalleByTurno($turno->id)
            ->map(function ($abono) {
                return [
                    'id' => $abono['id'],
                    'cliente' => $abono['cliente'],
                    'monto' => round((float) $abono['monto'], 2),
                    'fecha' => $abono['fecha']->toDateString(),
                ];
            })
            ->values();

        $canCombustible = $usuarioTurno ? $usuarioTurno->can('vender_combustible') : true;

        /*
        * Lecturas de mangueras con máximo 2 decimales.
        */
        $lecturas = $canCombustible
            ? $turno->lecturas
                ->map(function ($lectura) use ($turno) {

                    $precioGalon = round(
                        (float) $lectura->precio_galon,
                        2
                    );

                    $galonesVendidosSistema = $this->turnoRepository
                        ->sumGalonesCombustibleByTurnoAndManguera(
                            $turno->id,
                            $lectura->manguera_id
                        );

                    $totalVentaSistema = $this->turnoRepository
                        ->sumTotalCombustibleByTurnoAndManguera(
                            $turno->id,
                            $lectura->manguera_id
                        );

                    $lecturaSugerida = round(
                        (float) $lectura->lectura_inicial
                        + (float) $galonesVendidosSistema,
                        3
                    );

                    return [
                        'id' => $lectura->id,

                        'manguera_id' => $lectura->manguera_id,

                        'manguera' => $lectura->manguera ? [
                            'id' => $lectura->manguera->id,
                            'nombre' => $lectura->manguera->nombre,
                            'codigo' => $lectura->manguera->codigo,

                            'bomba' => $lectura->manguera->bomba ? [
                                'id' => $lectura->manguera->bomba->id,
                                'nombre' => $lectura->manguera->bomba->nombre,
                                'codigo' => $lectura->manguera->bomba->codigo,
                            ] : null,

                            'producto' => $lectura->manguera->producto ? [
                                'id' => $lectura->manguera->producto->id,
                                'codigo' => $lectura->manguera->producto->codigo,
                                'nombre' => $lectura->manguera->producto->nombre,
                            ] : null,
                        ] : null,

                        'lectura_inicial' => round(
                            (float) $lectura->lectura_inicial,
                            3
                        ),

                        'lectura_final' => $lectura->lectura_final !== null
                            ? round(
                                (float) $lectura->lectura_final,
                                3
                            )
                            : null,

                        'precio_galon' => $precioGalon,

                        'galones_vendidos_sistema' => round(
                            (float) $galonesVendidosSistema,
                            2
                        ),

                        'total_venta_sistema' => round(
                            (float) $totalVentaSistema,
                            2
                        ),

                        'lectura_sugerida' => round(
                            (float) $lecturaSugerida,
                            3
                        ),

                        'galones_vendidos' => round(
                            (float) $lectura->galones_vendidos,
                            3
                        ),

                        'total_venta' => round(
                            (float) $lectura->total_venta,
                            2
                        ),
                    ];
                })
                ->values()
            : collect([]);

        /*
        * Devolver información actual para la revisión administrativa.
        */
        foreach ($destinos as $destinoId => &$itemDestino) {
            if (!$canCombustible && ($itemDestino['codigo'] ?? '') === 'LUBR' && $totalPrestamos > 0) {
                $nuevoEf = max(0, round((float) $itemDestino['pagos']['efectivo'] - $totalPrestamos, 2));
                $diff = round((float) $itemDestino['pagos']['efectivo'] - $nuevoEf, 2);
                $itemDestino['pagos']['efectivo'] = $nuevoEf;
                $itemDestino['total'] = max(0, round((float) $itemDestino['total'] - $diff, 2));
            }
        }
        unset($itemDestino);

        $descarguesInfo = $this->formatearDescarguesTurno($turno->id);

        return [
            'turno' => $turno,

            'resumen' => [
                'total_ventas_combustible_sistema' =>
                    round((float) $totalVentasCombustibleSistema, 2),

                'total_ventas_combustible_fisica' =>
                    $totalVentasCombustibleFisica,

                'diferencia_combustible' =>
                    $diferenciaCombustible,

                'total_ventas_lubricantes' =>
                    round((float) $totalVentasLubricantes, 2),

                'total_creditos' =>
                    round((float) $totalCreditos, 2),

                'total_prestamos' =>
                    $totalPrestamos,

                'total_abonos' =>
                    round((float) $totalAbonos, 2),

                'total_anticipos' =>
                    round((float) $totalAnticipos, 2),

                'anticipos_aplicados' =>
                    round((float) $totalAnticipos, 2),

                'otros_movimientos' =>
                    round((float) $turno->otros_movimientos, 2),

                'otros_movimientos_detalle' =>
                    $turno->otros_movimientos_detalle,

                'observacion_cierre' =>
                    $turno->observacion_cierre,
            ],

            'destinos_recaudo' =>
                array_values($destinos),

            'lubricantes' =>
                $lubricantes,

            'abonos' =>
                $abonos,

            'lecturas' =>
                $lecturas,

            'descargues' => $descarguesInfo['descargues'],
            'total_descargues' => $descarguesInfo['total_descargues'],
        ];
    }

    public function obtenerResumenOperaciones(int $turnoId): array
    {
        $turno = $this->findById($turnoId);

        if (!in_array($turno->estado, ['abierto', 'pendiente_cierre', 'cerrado'], true)) {
            throw new HttpException(
                422,
                'Las operaciones no están disponibles para este estado del turno.'
            );
        }

        $resumen = $this->turnoRepository->getResumenOperacionesByTurno($turno->id);

        $totalGeneral = round(
            (float) $resumen['combustible']['total'] +
            (float) $resumen['lubricantes']['total'] +
            (float) $resumen['abonos']['total'] -
            (float) $resumen['creditos']['total'] -
            (float) ($resumen['prestamos']['total'] ?? 0),
            2
        );

        return [
            'turno' => [
                'id' => $turno->id,
                'estado' => $turno->estado,
                'fecha_apertura' => $turno->fecha_apertura,
                'fecha_cierre' => $turno->fecha_cierre,
                'estacion' => $turno->estacion ? [
                    'id' => $turno->estacion->id,
                    'nombre' => $turno->estacion->nombre,
                    'codigo' => $turno->estacion->codigo,
                ] : null,
                'usuario' => $turno->usuario ? [
                    'id' => $turno->usuario->id,
                    'name' => $turno->usuario->name,
                    'email' => $turno->usuario->email,
                    'bodega_id' => $turno->usuario->bodega_id,
                    'bodega' => $turno->usuario->bodega ? [
                        'id' => $turno->usuario->bodega->id,
                        'nombre' => $turno->usuario->bodega->nombre,
                    ] : null,
                ] : null,
                'bodega_id' => $turno->usuario?->bodega_id,
                'bodega' => $turno->usuario?->bodega ? [
                    'id' => $turno->usuario->bodega->id,
                    'nombre' => $turno->usuario->bodega->nombre,
                ] : null,
            ],
            'resumen' => $resumen,
            'total_general' => $totalGeneral,
        ];
    }

    public function obtenerOperacionesPorTipo(int $turnoId, string $tipo): Collection
    {
        $turno = $this->findById($turnoId);

        if (!in_array($turno->estado, ['abierto', 'pendiente_cierre', 'cerrado'], true)) {
            throw new HttpException(
                422,
                'Las operaciones no están disponibles para este estado del turno.'
            );
        }

        $tiposPermitidos = ['combustible', 'lubricantes', 'creditos', 'abonos', 'prestamos'];

        if (!in_array($tipo, $tiposPermitidos, true)) {
            throw new HttpException(
                422,
                "Tipo de operación '{$tipo}' inválido. Tipos permitidos: " . implode(', ', $tiposPermitidos) . '.'
            );
        }

        return $this->turnoRepository->getOperacionesByTurnoAndTipo($turno->id, $tipo);
    }

    public function listarDescargues(int $turnoId): array
    {
        $turno = $this->findById($turnoId);
        $info = $this->formatearDescarguesTurno($turno->id);

        return [
            'turno_id' => $turno->id,
            'estado' => $turno->estado,
            'descargues' => $info['descargues'],
            'total_descargues' => $info['total_descargues'],
        ];
    }

    public function registrarDescargue(
        int $turnoId,
        int $userId,
        float $monto,
        ?string $observacion = null
    ): array {
        return DB::transaction(function () use ($turnoId, $userId, $monto, $observacion) {
            $turno = $this->findById($turnoId);

            if ((int) $turno->user_id !== (int) $userId) {
                throw new HttpException(
                    403,
                    'El turno no pertenece al usuario autenticado.'
                );
            }

            if ($turno->estado !== 'abierto') {
                throw new HttpException(
                    422,
                    'Solo se pueden registrar descargues mientras el turno esté abierto.'
                );
            }

            $montoNormalizado = round($monto, 2);
            if ($montoNormalizado <= 0) {
                throw new HttpException(
                    422,
                    'El monto del descargue debe ser mayor a cero.'
                );
            }

            $descargue = $this->turnoRepository->createDescargue([
                'turno_islero_id' => $turno->id,
                'user_id' => $userId,
                'monto' => $montoNormalizado,
                'fecha_descargue' => now(),
                'observacion' => $observacion !== null && trim($observacion) !== ''
                    ? trim($observacion)
                    : null,
            ]);

            $info = $this->formatearDescarguesTurno($turno->id);

            return [
                'descargue' => [
                    'id' => $descargue->id,
                    'turno_islero_id' => $descargue->turno_islero_id,
                    'user_id' => $descargue->user_id,
                    'usuario' => $descargue->usuario ? [
                        'id' => $descargue->usuario->id,
                        'name' => $descargue->usuario->name,
                        'email' => $descargue->usuario->email,
                    ] : null,
                    'monto' => round((float) $descargue->monto, 2),
                    'fecha_descargue' => $descargue->fecha_descargue,
                    'observacion' => $descargue->observacion,
                    'created_at' => $descargue->created_at,
                ],
                'descargues' => $info['descargues'],
                'total_descargues' => $info['total_descargues'],
            ];
        });
    }

    public function actualizarDescargue(
        int $turnoId,
        int $descargueId,
        int $userId,
        float $monto,
        ?string $observacion = null
    ): array {
        return DB::transaction(function () use ($turnoId, $descargueId, $userId, $monto, $observacion) {
            $turno = $this->findById($turnoId);

            $descargue = $this->turnoRepository->findDescargueByIdAndTurno($descargueId, $turno->id);
            if (!$descargue) {
                throw new HttpException(404, 'El descargue no existe o no pertenece al turno.');
            }

            $usuario = \App\Models\User::find($userId);
            $esAdminAprobador = $usuario && $usuario->can('aprobar_cierres_turnos_islero');

            if ($turno->estado === 'cerrado') {
                throw new HttpException(
                    422,
                    'No se pueden editar descargues de un turno cerrado.'
                );
            }

            if ($turno->estado === 'abierto') {
                if ((int) $turno->user_id !== (int) $userId && !$esAdminAprobador) {
                    throw new HttpException(
                        403,
                        'El turno no pertenece al usuario autenticado.'
                    );
                }
            } elseif ($turno->estado === 'pendiente_cierre') {
                if (!$esAdminAprobador) {
                    throw new HttpException(
                        403,
                        'Solo un administrador autorizado puede editar descargues de un turno pendiente de cierre.'
                    );
                }
            } else {
                throw new HttpException(
                    422,
                    'No se pueden editar descargues en el estado actual del turno.'
                );
            }

            $montoNormalizado = round($monto, 2);
            if ($montoNormalizado <= 0) {
                throw new HttpException(
                    422,
                    'El monto del descargue debe ser mayor a cero.'
                );
            }

            $actualizado = $this->turnoRepository->updateDescargue($descargue, [
                'monto' => $montoNormalizado,
                'observacion' => $observacion !== null && trim($observacion) !== ''
                    ? trim($observacion)
                    : null,
            ]);

            $info = $this->formatearDescarguesTurno($turno->id);

            return [
                'descargue' => [
                    'id' => $actualizado->id,
                    'turno_islero_id' => $actualizado->turno_islero_id,
                    'user_id' => $actualizado->user_id,
                    'usuario' => $actualizado->usuario ? [
                        'id' => $actualizado->usuario->id,
                        'name' => $actualizado->usuario->name,
                        'email' => $actualizado->usuario->email,
                    ] : null,
                    'monto' => round((float) $actualizado->monto, 2),
                    'fecha_descargue' => $actualizado->fecha_descargue,
                    'observacion' => $actualizado->observacion,
                    'created_at' => $actualizado->created_at,
                ],
                'descargues' => $info['descargues'],
                'total_descargues' => $info['total_descargues'],
            ];
        });
    }

    private function formatearDescarguesTurno(int $turnoId): array
    {
        $descargues = $this->turnoRepository->getDescarguesByTurno($turnoId);

        $items = $descargues->map(function ($descargue) {
            return [
                'id' => $descargue->id,
                'turno_islero_id' => $descargue->turno_islero_id,
                'user_id' => $descargue->user_id,
                'usuario' => $descargue->usuario ? [
                    'id' => $descargue->usuario->id,
                    'name' => $descargue->usuario->name,
                    'email' => $descargue->usuario->email,
                ] : null,
                'monto' => round((float) $descargue->monto, 2),
                'fecha_descargue' => $descargue->fecha_descargue,
                'observacion' => $descargue->observacion,
                'created_at' => $descargue->created_at,
            ];
        })->values()->all();

        $totalDescargues = round(
            (float) $descargues->sum('monto'),
            2
        );

        return [
            'descargues' => $items,
            'total_descargues' => $totalDescargues,
        ];
    }
}