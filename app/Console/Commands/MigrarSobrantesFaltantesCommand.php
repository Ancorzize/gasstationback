<?php

namespace App\Console\Commands;

use App\Models\MovimientoSobranteFaltante;
use App\Models\TurnoIslero;
use App\Modules\Cartera\Application\Services\SobrantesFaltantesService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class MigrarSobrantesFaltantesCommand extends Command
{
    protected $signature = 'cartera:migrar-sobrantes-faltantes
                            {--dry-run : Simula la migración sin escribir en la base de datos}
                            {--desde= : Fecha mínima de cierre (YYYY-MM-DD) opcional}';

    protected $description = 'Migra de forma idempotente los sobrantes y faltantes históricos de turnos cerrados (tolerancia +/- $100 COP).';

    public function handle(SobrantesFaltantesService $service): int
    {
        if (!Schema::hasTable('movimientos_sobrantes_faltantes')) {
            $this->error('La tabla movimientos_sobrantes_faltantes no existe. Ejecuta primero: php artisan migrate');
            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $desde = $this->option('desde');

        $query = TurnoIslero::query()
            ->with('usuario')
            ->where('estado', 'cerrado')
            ->orderByRaw('COALESCE(fecha_cierre, updated_at) ASC')
            ->orderBy('id', 'asc');

        if (!empty($desde)) {
            $query->whereDate('fecha_cierre', '>=', $desde);
        }

        $turnos = $query->get();

        $this->info(($dryRun ? '[DRY-RUN] ' : '') . "Turnos cerrados encontrados: {$turnos->count()}");

        $migradosFaltantes = 0;
        $migradosSobrantes = 0;
        $omitidosTolerancia = 0;
        $omitidosYaExistentes = 0;

        $resumenPorEmpleado = [];

        foreach ($turnos as $turno) {
            $balance = round((float) ($turno->balance_final ?? 0), 2);

            if ($balance > -SobrantesFaltantesService::TOLERANCIA_PESOS && $balance < SobrantesFaltantesService::TOLERANCIA_PESOS) {
                $omitidosTolerancia++;
                continue;
            }

            $yaExiste = MovimientoSobranteFaltante::query()
                ->where('turno_islero_id', $turno->id)
                ->whereIn('tipo', ['faltante', 'sobrante'])
                ->exists();

            if ($yaExiste) {
                $omitidosYaExistentes++;
                continue;
            }

            $esFaltante = $balance <= -SobrantesFaltantesService::TOLERANCIA_PESOS;
            $valor = round(abs($balance), 2);
            $efecto = $esFaltante ? $valor : -$valor;

            if (!$dryRun) {
                $fecha = ($turno->fecha_solicitud_cierre ?? $turno->fecha_apertura ?? $turno->fecha_cierre ?? $turno->updated_at ?? now())->toDateTimeString();
                $service->registrarDesdeCierreTurno($turno, null, $fecha);
            }

            if ($esFaltante) {
                $migradosFaltantes++;
            } else {
                $migradosSobrantes++;
            }

            $uid = (int) $turno->user_id;
            if (!isset($resumenPorEmpleado[$uid])) {
                $resumenPorEmpleado[$uid] = [
                    'nombre' => $turno->usuario?->name ?? "Usuario #{$uid}",
                    'faltantes_cnt' => 0,
                    'faltantes_val' => 0.0,
                    'sobrantes_cnt' => 0,
                    'sobrantes_val' => 0.0,
                    'neto' => 0.0,
                ];
            }

            if ($esFaltante) {
                $resumenPorEmpleado[$uid]['faltantes_cnt']++;
                $resumenPorEmpleado[$uid]['faltantes_val'] += $valor;
            } else {
                $resumenPorEmpleado[$uid]['sobrantes_cnt']++;
                $resumenPorEmpleado[$uid]['sobrantes_val'] += $valor;
            }
            $resumenPorEmpleado[$uid]['neto'] = round($resumenPorEmpleado[$uid]['neto'] + $efecto, 2);
        }

        $this->newLine();
        $this->table(
            ['Empleado', 'Faltantes (#)', 'Total Faltantes', 'Sobrantes (#)', 'Total Sobrantes', 'Saldo Neto'],
            collect($resumenPorEmpleado)->map(fn ($r) => [
                $r['nombre'],
                $r['faltantes_cnt'],
                '$' . number_format($r['faltantes_val'], 0, ',', '.'),
                $r['sobrantes_cnt'],
                '$' . number_format($r['sobrantes_val'], 0, ',', '.'),
                ($r['neto'] < 0 ? '-$' : '$') . number_format(abs($r['neto']), 0, ',', '.'),
            ])->toArray()
        );

        $this->newLine();
        $this->info("Faltantes procesados: {$migradosFaltantes}");
        $this->info("Sobrantes procesados: {$migradosSobrantes}");
        $this->line("Omitidos por tolerancia (-$99.99 a +$99.99): {$omitidosTolerancia}");
        $this->line("Omitidos por ya existir: {$omitidosYaExistentes}");

        if ($dryRun) {
            $this->warn('Modo --dry-run activo: no se escribió ningún registro. Ejecuta sin --dry-run para aplicar.');
        } else {
            $this->info('Migración histórica completada correctamente.');
        }

        return self::SUCCESS;
    }
}
