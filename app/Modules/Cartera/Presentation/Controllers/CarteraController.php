<?php

namespace App\Modules\Cartera\Presentation\Controllers;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Shared\Responses\ApiResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use App\Modules\Cartera\Application\Services\CarteraService;
use App\Modules\Cartera\Infrastructure\Mappers\CarteraMapper;
use App\Modules\Cartera\Presentation\Requests\StoreAbonoCarteraRequest;
use App\Modules\Cartera\Presentation\Resources\AbonoCarteraResource;
use App\Modules\Cartera\Presentation\Resources\MovimientoCarteraResource;
use App\Modules\Cartera\Presentation\Requests\StoreSaldoInicialCarteraRequest;
use App\Modules\Cartera\Presentation\Requests\AnularAbonoCarteraRequest;
use App\Modules\Cartera\Presentation\Requests\UpdateAbonoCarteraRequest;

class CarteraController extends Controller
{
    public function __construct(
        protected CarteraService $carteraService
    ) {}

    public function resumen(Request $request)
    {
        try {
            if (!$request->user()->can('ver_reporte_cartera')) {
                return ApiResponse::error('Sin permisos.', 403);
            }

            return ApiResponse::success(
                $this->carteraService->resumen(),
                'Resumen de cartera.'
            );
        } catch (\Throwable $e) {
            return ApiResponse::error('Error interno del servidor.', 500);
        }
    }

    public function movimientos(Request $request)
    {
        try {
            if (!$request->user()->can('ver_movimientos_cartera')) {
                return ApiResponse::error('Sin permisos.', 403);
            }

            $filters = [
                'cliente_id' => $request->get('cliente_id'),
                'tipo_movimiento' => $request->get('tipo_movimiento'),
                'medio_pago' => $request->get('medio_pago'),
                'fecha_desde' => $request->get('fecha_desde'),
                'fecha_hasta' => $request->get('fecha_hasta'),
                'search' => $request->get('search'),
            ];

            $perPage = min(max((int) $request->input('per_page', 50), 1), 200);
            $movimientos = $this->carteraService->paginateMovimientos(
                $filters,
                $perPage
            );

            return ApiResponse::success([
                'items' => MovimientoCarteraResource::collection($movimientos->items()),
                'pagination' => [
                    'current_page' => $movimientos->currentPage(),
                    'last_page' => $movimientos->lastPage(),
                    'per_page' => $movimientos->perPage(),
                    'total' => $movimientos->total(),
                ],
            ], 'Listado de movimientos de cartera.');
        } catch (\Throwable $e) {
            return ApiResponse::error('Error interno del servidor.', 500);
        }
    }

    public function registrarAbono(StoreAbonoCarteraRequest $request)
    {
        try {
            if (!$request->user()->can('registrar_abonos_cartera')) {
                return ApiResponse::error('Sin permisos.', 403);
            }

            $dto = CarteraMapper::fromArrayToCreateAbonoDTO(
                $request->validated(),
                $request->user()->id
            );

            $abono = $this->carteraService->registrarAbono($dto);

            return ApiResponse::success(
                new AbonoCarteraResource($abono),
                'Abono registrado correctamente.',
                201
            );
        } catch (HttpException $e) {
            return ApiResponse::error($e->getMessage(), $e->getStatusCode());
        } catch (\Throwable $e) {
            return ApiResponse::error('Error interno del servidor.', 500);
        }
    }

    public function registrarSaldoInicial(
        StoreSaldoInicialCarteraRequest $request
    )
    {
        try {

            if (!$request->user()->can('crear_saldos_iniciales_cartera')) {
                return ApiResponse::error(
                    'Sin permisos.',
                    403
                );
            }

            $dto = CarteraMapper::fromArrayToCreateSaldoInicialDTO(
                $request->validated(),
                $request->user()->id
            );

            $saldoInicial = $this->carteraService
                ->registrarSaldoInicial($dto);

            return ApiResponse::success(
                $saldoInicial,
                'Saldo inicial de cartera registrado correctamente.',
                201
            );

        } catch (HttpException $e) {

            return ApiResponse::error(
                $e->getMessage(),
                $e->getStatusCode()
            );

        } catch (\Throwable $e) {

            return ApiResponse::error(
                'Error interno del servidor.',
                500
            );
        }
    }

    public function anularAbono(AnularAbonoCarteraRequest $request, int $id)
    {
        try {
            if (!$request->user()->can('anular_abonos_cartera') && !$request->user()->can('registrar_abonos_cartera')) {
                return ApiResponse::error('Sin permisos.', 403);
            }

            $abono = $this->carteraService->anularAbono(
                $id,
                $request->validated()['motivo_anulacion'],
                $request->user()->id
            );

            return ApiResponse::success(
                new AbonoCarteraResource($abono),
                'Abono de cartera anulado correctamente.'
            );
        } catch (HttpException $e) {
            return ApiResponse::error($e->getMessage(), $e->getStatusCode());
        } catch (\Throwable $e) {
            return ApiResponse::error('Error interno del servidor.', 500);
        }
    }

    public function updateAbono(UpdateAbonoCarteraRequest $request, int $id)
    {
        try {
            if (!$request->user()->can('editar_abonos_cartera') && !$request->user()->can('registrar_abonos_cartera')) {
                return ApiResponse::error('Sin permisos.', 403);
            }

            $abono = $this->carteraService->updateAbono(
                $id,
                $request->validated(),
                $request->user()->id
            );

            return ApiResponse::success(
                new AbonoCarteraResource($abono),
                'Abono de cartera actualizado correctamente.'
            );
        } catch (HttpException $e) {
            return ApiResponse::error($e->getMessage(), $e->getStatusCode());
        } catch (\Throwable $e) {
            return ApiResponse::error('Error interno del servidor.', 500);
        }
    }

    public function prestamos(Request $request)
    {
        try {
            $user = $request->user();
            if (
                !$user->can('ver_cartera')
                && !$user->can('ver_cartera_clientes')
                && !$user->can('registrar_prestamos_cliente')
                && !$user->can('registrar_prestamos_desde_caja')
                && !$user->can('ver_turnos_islero')
            ) {
                return ApiResponse::error('Sin permisos.', 403);
            }

            $filters = [
                'cliente_id' => $request->get('cliente_id'),
                'turno_islero_id' => $request->get('turno_islero_id'),
                'estado' => $request->get('estado'),
                'search' => $request->get('search'),
            ];

            $prestamos = $this->carteraService->listarPrestamos($filters);

            return ApiResponse::success(
                $prestamos,
                'Listado de préstamos a clientes.'
            );
        } catch (HttpException $e) {
            return ApiResponse::error($e->getMessage(), $e->getStatusCode());
        } catch (\Throwable $e) {
            return ApiResponse::error('Error interno del servidor.', 500);
        }
    }

    public function registrarPrestamo(Request $request)
    {
        try {
            $validated = $request->validate([
                'cliente_id' => ['required', 'integer', 'exists:clientes,id'],
                'valor' => ['required', 'numeric', 'gt:0'],
                'observacion' => ['nullable', 'string', 'max:500'],
                'desde_caja' => ['nullable', 'boolean'],
                'caja_id' => ['nullable', 'integer', 'exists:cajas,id'],
                'medio_pago' => ['nullable', 'string', 'in:efectivo,transferencia,qr,datafono,consignacion'],
            ]);

            $prestamo = $this->carteraService->registrarPrestamo(
                $validated,
                $request->user()
            );

            return ApiResponse::success(
                $prestamo,
                'Préstamo registrado correctamente.',
                201
            );
        } catch (\Illuminate\Validation\ValidationException $e) {
            return ApiResponse::error('Error de validación.', 422, $e->errors());
        } catch (HttpException $e) {
            return ApiResponse::error($e->getMessage(), $e->getStatusCode());
        } catch (\Throwable $e) {
            return ApiResponse::error('Error interno del servidor.', 500);
        }
    }

    public function anularPrestamo(Request $request, int $id)
    {
        try {
            $validated = $request->validate([
                'motivo_anulacion' => ['required', 'string', 'min:3', 'max:500'],
            ]);

            $prestamo = $this->carteraService->anularPrestamo(
                $id,
                $validated['motivo_anulacion'],
                $request->user()
            );

            return ApiResponse::success(
                $prestamo,
                'Préstamo anulado correctamente.'
            );
        } catch (\Illuminate\Validation\ValidationException $e) {
            return ApiResponse::error('Error de validación.', 422, $e->errors());
        } catch (HttpException $e) {
            return ApiResponse::error($e->getMessage(), $e->getStatusCode());
        } catch (\Throwable $e) {
            return ApiResponse::error('Error interno del servidor.', 500);
        }
    }
}