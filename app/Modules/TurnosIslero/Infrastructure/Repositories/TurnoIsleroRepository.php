<?php

namespace App\Modules\TurnosIslero\Infrastructure\Repositories;

use App\Models\Manguera;
use App\Models\TurnoIslero;
use App\Models\TurnoIsleroDescargue;
use App\Models\LecturaManguera;
use Illuminate\Support\Collection;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use App\Modules\TurnosIslero\Application\Interfaces\TurnoIsleroRepositoryInterface;
use App\Models\Venta;
use App\Models\AbonoCartera;
use App\Models\PrecioCombustible;
use App\Models\PagoVenta;
use App\Models\DetalleVenta;
use App\Models\Caja;
use App\Models\MovimientoCaja;
use App\Models\AplicacionAnticipoCliente;
use App\Models\PrestamoCliente;
class TurnoIsleroRepository implements TurnoIsleroRepositoryInterface
{
    public function getAll(array $filters = []): Collection
    {
        $query = TurnoIslero::query()
            ->with([
                'estacion',
                'usuario',
                'lecturas.manguera.producto',
                'recaudos.destinoRecaudo',
                'descargues.usuario',
                'prestamos.cliente',
                'prestamos.usuario',
            ]);

        if (!empty($filters['search'])) {
            $search = $filters['search'];

            $query->where(function ($q) use ($search) {
                $q->where('estado', 'like', "%{$search}%")
                    ->orWhereHas('usuario', function ($sub) use ($search) {
                        $sub->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%");
                    })
                    ->orWhereHas('estacion', function ($sub) use ($search) {
                        $sub->where('nombre', 'like', "%{$search}%")
                            ->orWhere('codigo', 'like', "%{$search}%");
                    });
            });
        }

        if (isset($filters['estacion_id']) && $filters['estacion_id'] !== '') {
            $query->where('estacion_id', $filters['estacion_id']);
        }

        if (isset($filters['user_id']) && $filters['user_id'] !== '') {
            $query->where('user_id', $filters['user_id']);
        }
        

        if (!empty($filters['estado'])) {
            $query->where('estado', $filters['estado']);
        }

        if (!empty($filters['fecha_desde'])) {
            $query->whereDate(
                'fecha_apertura',
                '>=',
                $filters['fecha_desde']
            );
        }

        if (!empty($filters['fecha_hasta'])) {
            $query->whereDate(
                'fecha_apertura',
                '<=',
                $filters['fecha_hasta']
            );
        }

        return $query
            ->orderByDesc('id')
            ->get();
    }

    public function paginate(array $filters = [], int $perPage = 50): LengthAwarePaginator
    {
        $query = TurnoIslero::query()
            ->with([
                'estacion:id,nombre,codigo',
                'usuario:id,name,email',
            ]);

        if (!empty($filters['search'])) {
            $search = trim((string) $filters['search']);

            $query->where(function ($q) use ($search) {
                $q->where('estado', 'ilike', "%{$search}%")
                    ->orWhereHas('usuario', function ($sub) use ($search) {
                        $sub->where('name', 'ilike', "%{$search}%")
                            ->orWhere('email', 'ilike', "%{$search}%");
                    })
                    ->orWhereHas('estacion', function ($sub) use ($search) {
                        $sub->where('nombre', 'ilike', "%{$search}%")
                            ->orWhere('codigo', 'ilike', "%{$search}%");
                    });

                if (ctype_digit($search)) {
                    $q->orWhere('id', (int) $search);
                }
            });
        }

        if (isset($filters['estacion_id']) && $filters['estacion_id'] !== '') {
            $query->where('estacion_id', $filters['estacion_id']);
        }

        if (isset($filters['user_id']) && $filters['user_id'] !== '') {
            $query->where('user_id', $filters['user_id']);
        }

        if (!empty($filters['estado'])) {
            $query->where('estado', $filters['estado']);
        }

        if (!empty($filters['fecha_desde'])) {
            $query->where('fecha_apertura', '>=', $filters['fecha_desde'] . ' 00:00:00');
        }

        if (!empty($filters['fecha_hasta'])) {
            $query->where('fecha_apertura', '<=', $filters['fecha_hasta'] . ' 23:59:59');
        }

        return $query
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    public function findById(int $id): ?TurnoIslero
    {
        return TurnoIslero::with([
            'estacion',
            'usuario',
            'lecturas.manguera.bomba.estacion',
            'lecturas.manguera.producto.marca',
            'lecturas.manguera.producto.categoriaProducto',
            'lecturas.manguera.producto.unidadMedida',
            'recaudos.destinoRecaudo',
            'descargues.usuario',
            'prestamos.cliente',
            'prestamos.usuario',
        ])->find($id);
    }

    public function getTurnoAbiertoByUser(int $userId): ?TurnoIslero
    {
        return TurnoIslero::query()
            ->with(['estacion', 'usuario', 'lecturas.manguera.producto', 'descargues.usuario', 'prestamos.cliente', 'prestamos.usuario'])
            ->where('user_id', $userId)
            ->where('estado', 'abierto')
            ->first();
    }

    public function existsTurnoAbiertoByUser(int $userId): bool
    {
        return TurnoIslero::query()
            ->where('user_id', $userId)
            ->where('estado', 'abierto')
            ->exists();
    }

    public function createTurno(array $data): TurnoIslero
    {
        return TurnoIslero::create($data)->load(['estacion', 'usuario']);
    }

    public function updateTurno(TurnoIslero $turno, array $data): TurnoIslero
    {
        $turno->update($data);

        return $turno->fresh()->load(['estacion', 'usuario']);
    }

    public function getManguerasActivasByEstacion(int $estacionId): Collection
    {
        return Manguera::query()
            ->with(['bomba.estacion', 'producto'])
            ->where('is_active', true)
            ->whereHas('bomba', function ($q) use ($estacionId) {
                $q->where('estacion_id', $estacionId);
            })
            ->orderBy('codigo')
            ->get();
    }

    public function getUltimaLecturaCerradaByManguera(int $mangueraId): ?LecturaManguera
    {
        return LecturaManguera::query()
            ->where('manguera_id', $mangueraId)
            ->whereNotNull('lectura_final')
            ->orderByDesc('id')
            ->first();
    }

    public function getUltimaLecturaFinalByManguera(int $mangueraId): ?LecturaManguera
    {
        return LecturaManguera::query()
            ->where('manguera_id', $mangueraId)
            ->whereNotNull('lectura_final')
            ->whereHas('turno', function ($query) {
                $query->whereIn('estado', [
                    'pendiente_cierre',
                    'cerrado',
                ]);
            })
            ->orderByDesc('id')
            ->first();
    }

    public function createLectura(array $data): LecturaManguera
    {
        return LecturaManguera::create($data)->load(['manguera.producto', 'manguera.bomba']);
    }

    public function findLecturaByTurnoAndManguera(int $turnoId, int $mangueraId): ?LecturaManguera
    {
        return LecturaManguera::query()
            ->where('turno_islero_id', $turnoId)
            ->where('manguera_id', $mangueraId)
            ->first();
    }

    public function updateLectura(LecturaManguera $lectura, array $data): LecturaManguera
    {
        $lectura->update($data);

        return $lectura->fresh()->load(['manguera.producto', 'manguera.bomba']);
    }

    public function sumVentasCombustibleByTurno(int $turnoId): float
    {
        return (float) Venta::query()
            ->where('turno_islero_id', $turnoId)
            ->where('estado', 'confirmada')
            ->where('tipo_origen', 'combustible')
            ->sum('total');
    }

    public function sumVentasLubricantesByTurno(int $turnoId): float
    {
        return (float) Venta::query()
            ->where('turno_islero_id', $turnoId)
            ->where('estado', 'confirmada')
            ->where('tipo_origen', 'pos')
            ->sum('total');
    }

    public function sumAbonosByTurno(int $turnoId): float
    {
        return (float) AbonoCartera::query()
            ->where('turno_islero_id', $turnoId)
            ->whereIn('estado', ['registrado', 'pendiente', 'aplicado'])
            ->sum('valor');
    }

    public function sumAnticiposAplicadosByTurno(int $turnoId): float
    {
        return (float) AplicacionAnticipoCliente::query()
            ->where('estado', 'aplicada')
            ->whereHas('venta', function ($q) use ($turnoId) {
                $q->where('turno_islero_id', $turnoId)
                    ->where('estado', 'confirmada');
            })
            ->sum('monto_aplicado');
    }

    public function getPrecioVigenteProducto(int $productoId): ?float
    {
        $precio = PrecioCombustible::query()
            ->where('producto_id', $productoId)
            ->where('is_active', true)
            ->where('fecha_inicio', '<=', now())
            ->where(function ($q) {
                $q->whereNull('fecha_fin')
                ->orWhere('fecha_fin', '>=', now());
            })
            ->orderByDesc('fecha_inicio')
            ->first();

        return $precio ? (float) $precio->precio : null;
    }

    public function getManguerasOcupadasEnTurnosAbiertos(int $estacionId): Collection
    {
        return Manguera::query()
            ->whereHas('bomba', function ($q) use ($estacionId) {
                $q->where('estacion_id', $estacionId);
            })
            ->whereHas('turnosIslero', function ($q) {
                $q->where('estado', 'abierto');
            })
            ->pluck('id');
    }

    public function getManguerasDisponiblesByEstacion(int $estacionId): Collection
    {
        $ocupadas = $this->getManguerasOcupadasEnTurnosAbiertos($estacionId);

        return Manguera::query()
            ->with(['bomba.estacion', 'producto.marca', 'producto.categoriaProducto', 'producto.unidadMedida'])
            ->where('is_active', true)
            ->whereHas('bomba', function ($q) use ($estacionId) {
                $q->where('estacion_id', $estacionId);
            })
            ->whereNotIn('id', $ocupadas)
            ->orderBy('codigo')
            ->get();
    }

    public function getManguerasByIds(array $ids): Collection
    {
        return Manguera::query()
            ->with(['bomba.estacion', 'producto.marca', 'producto.categoriaProducto', 'producto.unidadMedida'])
            ->whereIn('id', $ids)
            ->get();
    }

    public function asignarMangueras(TurnoIslero $turno, array $mangueraIds): void
    {
        $turno->mangueras()->sync($mangueraIds);
    }

    public function sumVentasCreditoByTurno(int $turnoId): float
    {
        return (float) Venta::query()
            ->where('turno_islero_id', $turnoId)
            ->where('estado', 'confirmada')
            ->where(function ($q) {
                $q->where('tipo_venta', 'credito')
                    ->orWhereRaw('(total - total_pagado) > 0');
            })
            ->selectRaw('COALESCE(SUM(GREATEST(total - total_pagado, 0)), 0) as total_credito')
            ->value('total_credito');
    }

    public function sumPrestamosByTurno(int $turnoId): float
    {
        return (float) PrestamoCliente::query()
            ->where('turno_islero_id', $turnoId)
            ->where('estado', '!=', 'anulado')
            ->sum('valor_original');
    }

    public function sumPagosVentasByTurnoAndMetodo(int $turnoId, string $metodoPago): float
    {
        return (float) PagoVenta::query()
            ->whereHas('venta', function ($q) use ($turnoId) {
                $q->where('turno_islero_id', $turnoId)
                    ->where('estado', 'confirmada');
            })
            ->where('metodo_pago', $metodoPago)
            ->sum('monto');
    }

    public function sumAbonosByTurnoAndMetodo(int $turnoId, string $metodoPago): float
    {
        return (float) AbonoCartera::query()
            ->where('turno_islero_id', $turnoId)
            ->whereIn('estado', ['registrado', 'pendiente', 'aplicado'])
            ->where('medio_pago', $metodoPago)
            ->sum('valor');
    }

    public function sumGalonesCombustibleByTurnoAndManguera(int $turnoId, int $mangueraId): float
    {
        return (float) DetalleVenta::query()
            ->where('manguera_id', $mangueraId)
            ->whereHas('venta', function ($q) use ($turnoId) {
                $q->where('turno_islero_id', $turnoId)
                    ->where('tipo_origen', 'combustible')
                    ->where('estado', 'confirmada');
            })
            ->sum('cantidad');
    }

    public function sumTotalCombustibleByTurnoAndManguera(int $turnoId, int $mangueraId): float
    {
        return (float) DetalleVenta::query()
            ->where('manguera_id', $mangueraId)
            ->whereHas('venta', function ($q) use ($turnoId) {
                $q->where('turno_islero_id', $turnoId)
                    ->where('tipo_origen', 'combustible')
                    ->where('estado', 'confirmada');
            })
            ->sum('total');
    }

    public function getTotalesCombustibleAgrupadosPorManguera(int $turnoId): Collection
    {
        return DetalleVenta::query()
            ->join('ventas', 'ventas.id', '=', 'detalle_ventas.venta_id')
            ->where('ventas.turno_islero_id', $turnoId)
            ->where('ventas.tipo_origen', 'combustible')
            ->where('ventas.estado', 'confirmada')
            ->whereNotNull('detalle_ventas.manguera_id')
            ->selectRaw('detalle_ventas.manguera_id, SUM(detalle_ventas.cantidad) as galones, SUM(detalle_ventas.total) as total')
            ->groupBy('detalle_ventas.manguera_id')
            ->get()
            ->keyBy('manguera_id');
    }

    public function getVentasLubricantesDetalleByTurno(int $turnoId): Collection
    {
        return DetalleVenta::query()
            ->with('producto')
            ->whereHas('venta', function ($q) use ($turnoId) {
                $q->where('turno_islero_id', $turnoId)
                    ->where('estado', 'confirmada')
                    ->where('tipo_origen', 'pos');
            })
            ->get()
            ->map(function ($detalle) {
                return [
                    'id' => $detalle->producto_id,
                    'nombre' => $detalle->producto?->nombre,
                    'cantidad' => (float) $detalle->cantidad,
                    'precio_unitario' => (float) $detalle->precio_unitario,
                    'total' => (float) $detalle->total,
                ];
            });
    }

    public function getAbonosDetalleByTurno(int $turnoId): Collection
    {
        return AbonoCartera::query()
            ->with('cliente')
            ->where('turno_islero_id', $turnoId)
            ->whereIn('estado', ['registrado', 'pendiente', 'aplicado'])
            ->get()
            ->map(function ($abono) {
                return [
                    'id' => $abono->id,
                    'cliente' => $abono->cliente?->nombre,
                    'monto' => (float) $abono->valor,
                    'fecha' => $abono->created_at,
                ];
            });
    }

    public function getResumenPagosPorDestino(
        int $turnoId
    ): Collection {

        return \App\Models\PagoVenta::query()

            ->join(
                'ventas',
                'ventas.id',
                '=',
                'pagos_venta.venta_id'
            )

            ->join(
                'detalle_ventas',
                'detalle_ventas.venta_id',
                '=',
                'ventas.id'
            )

            ->join(
                'productos',
                'productos.id',
                '=',
                'detalle_ventas.producto_id'
            )

            ->join(
                'categorias_producto',
                'categorias_producto.id',
                '=',
                'productos.categoria_producto_id'
            )

            ->join(
                'destinos_recaudo',
                'destinos_recaudo.id',
                '=',
                'categorias_producto.destino_recaudo_id'
            )

            ->where(
                'ventas.turno_islero_id',
                $turnoId
            )

            ->selectRaw('

                destinos_recaudo.id as destino_recaudo_id,

                destinos_recaudo.codigo,

                destinos_recaudo.nombre,

                pagos_venta.metodo_pago,

                SUM(detalle_ventas.total) total

            ')

            ->groupBy(

                'destinos_recaudo.id',

                'destinos_recaudo.codigo',

                'destinos_recaudo.nombre',

                'pagos_venta.metodo_pago'

            )

            ->get();
    }

    public function getDestinosRecaudoConVentas(
        int $turnoId
    ): Collection {

        return \App\Models\DetalleVenta::query()

            ->join(
                'ventas',
                'ventas.id',
                '=',
                'detalle_ventas.venta_id'
            )

            ->join(
                'productos',
                'productos.id',
                '=',
                'detalle_ventas.producto_id'
            )

            ->join(
                'categorias_producto',
                'categorias_producto.id',
                '=',
                'productos.categoria_producto_id'
            )

            ->join(
                'destinos_recaudo',
                'destinos_recaudo.id',
                '=',
                'categorias_producto.destino_recaudo_id'
            )

            ->where(
                'ventas.turno_islero_id',
                $turnoId
            )

            ->select(

                'destinos_recaudo.id',

                'destinos_recaudo.codigo',

                'destinos_recaudo.nombre'

            )

            ->distinct()

            ->get();
    }

    public function getVentasDelTurnoConDestino(int $turnoId): Collection
    {
        return Venta::query()
            ->with([
                'pagos',
                'detalles.producto.categoriaProducto.destinoRecaudo',
            ])
            ->where('turno_islero_id', $turnoId)
            ->where('estado', 'confirmada')
            ->get();
    }

    
    public function getCajaAbiertaByTipoAndDestino(
        string $tipoCaja,
        int $destinoRecaudoId
    ): ?Caja
    {
        return Caja::query()
            ->where('estado','abierta')
            ->where('tipo_caja',$tipoCaja)
            ->where('destino_recaudo_id',$destinoRecaudoId)
            ->first();
    }

    public function createMovimientoCaja(
        array $data
    ): MovimientoCaja
    {
        return MovimientoCaja::create($data);
    }

    public function findMovimientoCajaByOrigenMedioPagoAndDestino(
        string $origenModulo,
        int $origenId,
        string $medioPago,
        int $destinoRecaudoId
    ): ?MovimientoCaja {
        return MovimientoCaja::query()
            ->where('origen_modulo', $origenModulo)
            ->where('origen_id', $origenId)
            ->where('medio_pago', $medioPago)
            ->where('categoria_movimiento', 'cierre_turno')
            ->whereHas('caja', function ($query) use ($destinoRecaudoId) {
                $query->where('destino_recaudo_id', $destinoRecaudoId);
            })
            ->first();
    }

    public function findMovimientoCajaByOrigenAndOrigenId(
        string $origenModulo,
        int $origenId,
        string $categoriaMovimiento
    ): ?MovimientoCaja {
        return MovimientoCaja::query()
            ->where('origen_modulo', $origenModulo)
            ->where('origen_id', $origenId)
            ->where('categoria_movimiento', $categoriaMovimiento)
            ->first();
    }

    public function getResumenDestinosTurno(int $turnoId): Collection
    {
        return PagoVenta::query()
            ->selectRaw("
                cajas.destino_recaudo_id,
                destinos_recaudo.codigo,
                destinos_recaudo.nombre,
                pagos_venta.metodo_pago,
                SUM(pagos_venta.monto) as total
            ")
            ->join('ventas', 'ventas.id', '=', 'pagos_venta.venta_id')
            ->join('cajas', 'cajas.id', '=', 'pagos_venta.caja_id')
            ->join('destinos_recaudo', 'destinos_recaudo.id', '=', 'cajas.destino_recaudo_id')
            ->where('ventas.turno_islero_id', $turnoId)
            ->where('ventas.estado', 'confirmada')
            ->groupBy(
                'cajas.destino_recaudo_id',
                'destinos_recaudo.codigo',
                'destinos_recaudo.nombre',
                'pagos_venta.metodo_pago'
            )
            ->get();
    }

    public function getDestinosConCajaAbierta()
    {
        return Caja::query()

            ->join(
                'destinos_recaudo',
                'destinos_recaudo.id',
                '=',
                'cajas.destino_recaudo_id'
            )

            ->where(
                'cajas.estado',
                'abierta'
            )

            ->select(

                'destinos_recaudo.id',

                'destinos_recaudo.codigo',

                'destinos_recaudo.nombre'

            )

            ->distinct()

            ->orderBy('destinos_recaudo.nombre')

            ->get();
    }

    public function recalcularTotalesTurno(int $turnoId): array
    {
        $totalVentasCombustible = $this->sumVentasCombustibleByTurno($turnoId);

        $totalVentasLubricantes = $this->sumVentasLubricantesByTurno($turnoId);

        $totalCreditos = $this->sumVentasCreditoByTurno($turnoId);

        $totalPrestamos = $this->sumPrestamosByTurno($turnoId);

        $totalAbonos = $this->sumAbonosByTurno($turnoId);

        $totalAnticipos = $this->sumAnticiposAplicadosByTurno($turnoId);

        $totalSistema = round(
            $totalVentasCombustible
            + $totalVentasLubricantes
            - $totalCreditos
            - $totalAnticipos
            - $totalPrestamos,
            2
        );

        $totalRecaudoEsperado = round(
            $totalSistema
            + $totalAbonos,
            2
        );

        return [
            'total_ventas_combustible_sistema' => round($totalVentasCombustible, 2),
            'total_ventas_lubricantes' => round($totalVentasLubricantes, 2),
            'total_creditos' => round($totalCreditos, 2),
            'total_prestamos' => round($totalPrestamos, 2),
            'total_abonos' => round($totalAbonos, 2),
            'total_anticipos' => round($totalAnticipos, 2),
            'anticipos_aplicados' => round($totalAnticipos, 2),
            'total_sistema' => $totalSistema,
            'total_recaudo_esperado' => $totalRecaudoEsperado,
        ];
    }

    public function getAbonosCarteraByTurno(int $turnoId): Collection
    {
        return AbonoCartera::query()
            ->where('turno_islero_id', $turnoId)
            ->whereIn('estado', ['registrado', 'pendiente', 'aplicado'])
            ->get();
    }

    public function getTurnoAnteriorSinCerrar(
        int $turnoId,
        array $mangueraIds
    ): ?TurnoIslero {
        $turno = TurnoIslero::query()->find($turnoId);

        if (!$turno) {
            return null;
        }

        return TurnoIslero::query()
            ->where('id', '!=', $turnoId)
            ->whereIn('estado', ['abierto', 'pendiente_cierre'])
            ->where('fecha_apertura', '<', $turno->fecha_apertura)
            ->whereHas('lecturas', function ($query) use ($mangueraIds) {
                $query->whereIn('manguera_id', $mangueraIds);
            })
            ->orderBy('fecha_apertura')
            ->first();
    }

    public function getResumenOperacionesByTurno(int $turnoId): array
    {
        $combustibleQuery = Venta::query()
            ->where('turno_islero_id', $turnoId)
            ->where('estado', 'confirmada')
            ->where('tipo_origen', 'combustible');

        $lubricantesQuery = Venta::query()
            ->where('turno_islero_id', $turnoId)
            ->where('estado', 'confirmada')
            ->where('tipo_origen', 'pos');

        $creditosQuery = Venta::query()
            ->where('turno_islero_id', $turnoId)
            ->where('estado', 'confirmada')
            ->where(function ($q) {
                $q->where('tipo_venta', 'credito')
                    ->orWhereRaw('(total - total_pagado) > 0');
            });

        $abonosQuery = AbonoCartera::query()
            ->where('turno_islero_id', $turnoId)
            ->whereIn('estado', ['registrado', 'pendiente', 'aplicado']);

        $prestamosQuery = PrestamoCliente::query()
            ->where('turno_islero_id', $turnoId)
            ->where('estado', '!=', 'anulado');

        return [
            'combustible' => [
                'cantidad' => $combustibleQuery->count(),
                'total' => round((float) $combustibleQuery->sum('total'), 2),
            ],
            'lubricantes' => [
                'cantidad' => $lubricantesQuery->count(),
                'total' => round((float) $lubricantesQuery->sum('total'), 2),
            ],
            'creditos' => [
                'cantidad' => $creditosQuery->count(),
                'total' => round((float) (clone $creditosQuery)->selectRaw('COALESCE(SUM(GREATEST(total - total_pagado, 0)), 0) as total_credito')->value('total_credito'), 2),
            ],
            'abonos' => [
                'cantidad' => $abonosQuery->count(),
                'total' => round((float) $abonosQuery->sum('valor'), 2),
            ],
            'prestamos' => [
                'cantidad' => $prestamosQuery->count(),
                'total' => round((float) $prestamosQuery->sum('valor_original'), 2),
            ],
        ];
    }

    public function getOperacionesByTurnoAndTipo(int $turnoId, string $tipo): Collection
    {
        return match ($tipo) {
            'combustible' => Venta::query()
                ->with([
                    'cliente',
                    'usuario',
                    'detalles.producto',
                    'detalles.manguera.bomba',
                    'pagos',
                    'usuarioAnulacion',
                    'turnoIslero.estacion',
                ])
                ->where('turno_islero_id', $turnoId)
                ->where('tipo_origen', 'combustible')
                ->orderByDesc('id')
                ->get(),

            'lubricantes' => Venta::query()
                ->with([
                    'cliente',
                    'usuario',
                    'detalles.producto',
                    'pagos',
                    'usuarioAnulacion',
                    'turnoIslero.estacion',
                ])
                ->where('turno_islero_id', $turnoId)
                ->where('tipo_origen', 'pos')
                ->orderByDesc('id')
                ->get(),

            'creditos' => Venta::query()
                ->with([
                    'cliente',
                    'usuario',
                    'detalles.producto',
                    'pagos',
                    'usuarioAnulacion',
                    'turnoIslero.estacion',
                ])
                ->where('turno_islero_id', $turnoId)
                ->where('estado', 'confirmada')
                ->where(function ($q) {
                    $q->where('tipo_venta', 'credito')
                        ->orWhereRaw('(total - total_pagado) > 0');
                })
                ->orderByDesc('id')
                ->get(),

            'abonos' => AbonoCartera::query()
                ->with([
                    'cliente',
                    'usuario',
                    'caja',
                    'turnoIslero.estacion',
                    'detalles.venta',
                ])
                ->where('turno_islero_id', $turnoId)
                ->orderByDesc('id')
                ->get(),

            'prestamos' => PrestamoCliente::query()
                ->with([
                    'cliente',
                    'usuario',
                    'caja',
                    'usuarioAnulacion',
                    'turnoIslero.estacion',
                ])
                ->where('turno_islero_id', $turnoId)
                ->orderByDesc('id')
                ->get(),

            default => collect(),
        };
    }

    public function getDescarguesByTurno(int $turnoId): Collection
    {
        return TurnoIsleroDescargue::query()
            ->with('usuario')
            ->where('turno_islero_id', $turnoId)
            ->orderBy('fecha_descargue')
            ->orderBy('id')
            ->get();
    }

    public function createDescargue(array $data): TurnoIsleroDescargue
    {
        return TurnoIsleroDescargue::create($data)->load('usuario');
    }

    public function findDescargueByIdAndTurno(int $descargueId, int $turnoId): ?TurnoIsleroDescargue
    {
        return TurnoIsleroDescargue::query()
            ->with('usuario')
            ->where('id', $descargueId)
            ->where('turno_islero_id', $turnoId)
            ->first();
    }

    public function updateDescargue(TurnoIsleroDescargue $descargue, array $data): TurnoIsleroDescargue
    {
        $descargue->update($data);

        return $descargue->fresh(['usuario']);
    }
}