<?php

namespace App\Modules\Dashboard\Presentation\Controllers;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Shared\Responses\ApiResponse;
use App\Modules\Dashboard\Application\Services\DashboardService;

class DashboardController extends Controller
{
    public function __construct(
        protected DashboardService $dashboardService
    ) {}

    public function index(
        Request $request
    )
    {

        return ApiResponse::success(

             $this->dashboardService->getDashboard(
                    $request->user(),
                    $request->get('fecha_desde'),
                    $request->get('fecha_hasta')
                ),
            'Dashboard.'

        );
    }

    public function savePreferences(Request $request)
    {
        try {
            $validated = $request->validate([
                'widgets' => ['required', 'array'],
                'widgets.*.dashboard_widget_id' => ['required', 'integer', 'exists:dashboard_widgets,id'],
                'widgets.*.visible' => ['required', 'boolean'],
                'widgets.*.orden' => ['required', 'integer', 'min:0'],
                'widgets.*.ancho' => ['nullable', 'integer', 'in:4,6,12'],
            ]);

            $this->dashboardService->saveUserPreferences(
                $request->user(),
                $validated['widgets']
            );

            return ApiResponse::success(
                null,
                'Preferencias del dashboard guardadas correctamente.'
            );
        } catch (\Illuminate\Validation\ValidationException $e) {
            return ApiResponse::error('Error de validación.', 422, $e->errors());
        } catch (\Throwable $e) {
            return ApiResponse::error('Error al guardar preferencias del dashboard.', 500);
        }
    }
}