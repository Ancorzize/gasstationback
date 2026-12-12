<?php

namespace App\Modules\Cartera\Presentation\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Cartera\Application\Services\SobrantesFaltantesService;
use App\Shared\Responses\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class SobrantesFaltantesController extends Controller
{
    public function __construct(
        protected SobrantesFaltantesService $service
    ) {}

    public function resumen(Request $request)
    {
        try {
            if (!$request->user()->can('ver_sobrantes_faltantes')) {
                return ApiResponse::error('Sin permisos para ver sobrantes y faltantes.', 403);
            }

            $filters = [
                'fecha_desde' => $request->get('fecha_desde'),
                'fecha_hasta' => $request->get('fecha_hasta'),
                'search' => $request->get('search'),
            ];

            return ApiResponse::success(
                $this->service->resumenGeneral($filters),
                'Resumen de sobrantes y faltantes por empleado.'
            );
        } catch (HttpException $e) {
            return ApiResponse::error($e->getMessage(), $e->getStatusCode());
        } catch (\Throwable $e) {
            return ApiResponse::error('Error interno del servidor.', 500);
        }
    }

    public function historico(Request $request, int $userId)
    {
        try {
            if (!$request->user()->can('ver_sobrantes_faltantes')) {
                return ApiResponse::error('Sin permisos para ver sobrantes y faltantes.', 403);
            }

            $filters = [
                'tipo' => $request->get('tipo'),
                'fecha_desde' => $request->get('fecha_desde'),
                'fecha_hasta' => $request->get('fecha_hasta'),
            ];

            return ApiResponse::success(
                $this->service->historicoEmpleado($userId, $filters),
                'Histórico de sobrantes y faltantes del empleado.'
            );
        } catch (HttpException $e) {
            return ApiResponse::error($e->getMessage(), $e->getStatusCode());
        } catch (\Throwable $e) {
            return ApiResponse::error('Error interno del servidor.', 500);
        }
    }

    public function storeMovimiento(Request $request)
    {
        try {
            if (!$request->user()->can('gestionar_sobrantes_faltantes')) {
                return ApiResponse::error('Sin permisos para gestionar sobrantes y faltantes.', 403);
            }

            $validated = $request->validate([
                'user_id' => ['required', 'integer', 'exists:users,id'],
                'tipo' => ['required', 'string', 'in:abono_caja,descuento_nomina,ajuste_favor,ajuste_cargo'],
                'valor' => ['required', 'numeric', 'gt:0'],
                'caja_id' => ['nullable', 'integer', 'exists:cajas,id'],
                'medio_pago' => ['nullable', 'string', 'in:efectivo,transferencia,qr,datafono,consignacion'],
                'observacion' => ['nullable', 'string', 'max:500'],
            ]);

            $movimiento = $this->service->registrarMovimientoManual(
                $validated,
                $request->user()
            );

            return ApiResponse::success(
                $movimiento,
                'Movimiento registrado correctamente en cartera de empleados.',
                201
            );
        } catch (ValidationException $e) {
            return ApiResponse::error('Error de validación.', 422, $e->errors());
        } catch (HttpException $e) {
            return ApiResponse::error($e->getMessage(), $e->getStatusCode());
        } catch (\Throwable $e) {
            return ApiResponse::error('Error interno del servidor.', 500);
        }
    }
}
