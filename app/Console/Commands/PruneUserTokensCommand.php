<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class PruneUserTokensCommand extends Command
{
    protected $signature = 'auth:prune-tokens
                            {--keep=3 : Cantidad máxima de tokens recientes a conservar por usuario}
                            {--dry-run : Simula cuántos tokens se eliminarían sin borrar nada}';

    protected $description = 'Depura tokens antiguos de Sanctum conservando solo los últimos N tokens activos por usuario.';

    public function handle(): int
    {
        $keep = max(1, (int) $this->option('keep'));
        $dryRun = (bool) $this->option('dry-run');

        $totalEliminados = 0;

        User::query()->chunkById(100, function ($users) use ($keep, $dryRun, &$totalEliminados) {
            foreach ($users as $user) {
                $keepIds = $user->tokens()
                    ->orderByDesc('id')
                    ->limit($keep)
                    ->pluck('id')
                    ->toArray();

                $query = $user->tokens()->whereNotIn('id', $keepIds);
                $count = (int) $query->count();

                if ($count > 0) {
                    if (!$dryRun) {
                        $query->delete();
                    }
                    $totalEliminados += $count;
                }
            }
        });

        if ($dryRun) {
            $this->warn("[DRY-RUN] Se eliminarían {$totalEliminados} tokens antiguos (conservando los últimos {$keep} por usuario).");
        } else {
            $this->info("Depuración completada: {$totalEliminados} tokens antiguos eliminados (se conservaron hasta {$keep} por usuario).");
        }

        return self::SUCCESS;
    }
}
