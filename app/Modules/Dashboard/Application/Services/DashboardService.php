<?php

namespace App\Modules\Dashboard\Application\Services;

use App\Models\User;
use App\Modules\Dashboard\Application\Interfaces\DashboardRepositoryInterface;
use Illuminate\Support\Facades\Cache;

class DashboardService
{
    public const CACHE_VERSION_KEY = 'dashboard_cache_version';
    public const CACHE_TTL_SECONDS = 60;

    public function __construct(

        protected DashboardRepositoryInterface $dashboardRepository,

        protected DashboardIndicatorService $indicatorService,

    ) {}

    public static function invalidateCache(): void
    {
        try {
            $current = (int) Cache::get(self::CACHE_VERSION_KEY, 1);
            Cache::forever(self::CACHE_VERSION_KEY, $current + 1);
        } catch (\Throwable) {
            // Nunca interrumpir flujos de negocio si falla la caché
        }
    }

    public function getDashboard(User $user, ?string $fechaDesde, ?string $fechaHasta): array
    {
        $role = $user->roles->first();
        $fechaDesde ??= now()
            ->startOfMonth()
            ->toDateString();

        $fechaHasta ??= now()
            ->toDateString();

        if (!$role) {

            return [
                'widgets' => []
            ];

        }

        $version = (int) Cache::get(self::CACHE_VERSION_KEY, 1);
        $cacheKey = sprintf(
            'dashboard_v%d_u%d_r%d_%s_%s',
            $version,
            $user->id,
            $role->id,
            $fechaDesde,
            $fechaHasta
        );

        return Cache::remember($cacheKey, self::CACHE_TTL_SECONDS, function () use ($user, $role, $fechaDesde, $fechaHasta) {
            $widgets =
                $this->dashboardRepository
                    ->getWidgetsByRole(
                        $role->id
                    );

            $userPrefs = $this->dashboardRepository->getUserWidgetPreferences($user->id);

            $catalogoUsuario = $widgets->map(function ($item) use ($userPrefs) {
                $widget = $item->widget;
                $pref = $userPrefs->get($widget->id);

                return [
                    'dashboard_widget_id' => $widget->id,
                    'codigo' => $widget->codigo,
                    'nombre' => $widget->nombre,
                    'tipo' => $widget->tipo,
                    'categoria' => $widget->categoria,
                    'icono' => $widget->icono,
                    'color' => $widget->color,
                    'descripcion' => $widget->descripcion,
                    'visible' => $pref ? (bool) $pref->visible : true,
                    'orden' => $pref ? (int) $pref->orden : (int) $item->orden,
                    'ancho' => $pref ? (int) $pref->ancho : (int) ($widget->ancho ?: 6),
                    'alto' => (int) ($widget->alto ?: 1),
                ];
            })->sortBy('orden')->values();

            $this->indicatorService->setPeriodo($fechaDesde, $fechaHasta);

            $resultado = [];

            foreach ($catalogoUsuario as $item) {
                if (!$item['visible']) {
                    continue;
                }

                $resultado[] = [
                    'dashboard_widget_id' => $item['dashboard_widget_id'],
                    'codigo' => $item['codigo'],
                    'nombre' => $item['nombre'],
                    'tipo' => $item['tipo'],
                    'categoria' => $item['categoria'],
                    'icono' => $item['icono'],
                    'color' => $item['color'],
                    'ancho' => $item['ancho'],
                    'alto' => $item['alto'],
                    'orden' => $item['orden'],
                    'data' => $this->indicatorService->getIndicator($item['codigo']),
                ];
            }

            return [
                'periodo' => [
                    'fecha_desde' => $fechaDesde,
                    'fecha_hasta' => $fechaHasta,
                ],
                'widgets' => $resultado,
                'catalogo_usuario' => $catalogoUsuario,
            ];
        });
    }

    public function saveUserPreferences(User $user, array $items): void
    {
        $role = $user->roles->first();
        if (!$role) {
            return;
        }

        $allowedIds = $this->dashboardRepository
            ->getWidgetsByRole($role->id)
            ->pluck('dashboard_widget_id')
            ->map(fn ($id) => (int) $id)
            ->toArray();

        $filtered = collect($items)
            ->filter(fn ($item) => in_array((int) ($item['dashboard_widget_id'] ?? 0), $allowedIds, true))
            ->values()
            ->toArray();

        $this->dashboardRepository->saveUserWidgetPreferences($user->id, $filtered);
        self::invalidateCache();
    }
}