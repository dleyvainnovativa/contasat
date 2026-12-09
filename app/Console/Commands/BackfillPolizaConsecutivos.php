<?php

namespace App\Console\Commands;

use App\Models\Poliza;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Backfills the Round D numbering for existing pólizas:
 *
 *   consecutivo_global   per cliente, ordered by (fecha, id)
 *   consecutivo_mensual  per cliente + periodo, ordered by (fecha, id)
 *   fecha_original       set to the current fecha (no edit flagged yet)
 *
 * It also stamps tipo_sat/origen if missing, so it is safe to run standalone.
 * Idempotent by default (fills only missing values); --force renumbers from 1.
 *
 *   php artisan polizas:backfill-consecutivos
 *   php artisan polizas:backfill-consecutivos --force
 *   php artisan polizas:backfill-consecutivos --client=5
 */
class BackfillPolizaConsecutivos extends Command
{
    protected $signature = 'polizas:backfill-consecutivos
        {--force : Renumber every consecutivo from 1}
        {--client= : Limit to a single client id}';

    protected $description = 'Assign consecutivo_mensual/global and fecha_original to existing pólizas';

    public function handle(): int
    {
        $force = (bool) $this->option('force');

        $clientIds = Poliza::query()
            ->when($this->option('client'), fn ($q) => $q->where('client_id', $this->option('client')))
            ->distinct()
            ->orderBy('client_id')
            ->pluck('client_id');

        if ($clientIds->isEmpty()) {
            $this->info('No hay pólizas para procesar.');
            return self::SUCCESS;
        }

        $global = 0;
        $mensual = 0;
        $fechas = 0;

        foreach ($clientIds as $clientId) {
            DB::transaction(function () use ($clientId, $force, &$global, &$mensual, &$fechas) {
                $polizas = Poliza::where('client_id', $clientId)
                    ->orderBy('fecha')
                    ->orderBy('id')
                    ->get();

                // fecha_original + tipo_sat/origen stamping.
                foreach ($polizas as $p) {
                    $dirty = false;
                    if ($p->fecha_original === null && $p->fecha !== null) {
                        $p->fecha_original = $p->fecha;
                        $fechas++;
                        $dirty = true;
                    }
                    if ($p->tipo_sat === null && ($sat = Poliza::tipoSatFor((string) $p->tipo)) !== null) {
                        $p->tipo_sat = $sat;
                        $dirty = true;
                    }
                    if ($p->origen === null && ($og = Poliza::origenFor((string) $p->tipo)) !== null) {
                        $p->origen = $og;
                        $dirty = true;
                    }
                    if ($dirty) {
                        $p->save();
                    }
                }

                // Global consecutive (per cliente).
                if ($force) {
                    $n = 0;
                    foreach ($polizas as $p) {
                        $n++;
                        if ($p->consecutivo_global !== $n) {
                            $p->consecutivo_global = $n;
                            $p->save();
                            $global++;
                        }
                    }
                } else {
                    $n = (int) $polizas->max('consecutivo_global');
                    foreach ($polizas as $p) {
                        if ($p->consecutivo_global === null) {
                            $p->consecutivo_global = ++$n;
                            $p->save();
                            $global++;
                        }
                    }
                }

                // Monthly consecutive (per cliente + periodo).
                foreach ($polizas->filter(fn ($p) => $p->period_id !== null)->groupBy('period_id') as $group) {
                    $ordered = $group->values();
                    if ($force) {
                        $n = 0;
                        foreach ($ordered as $p) {
                            $n++;
                            if ($p->consecutivo_mensual !== $n) {
                                $p->consecutivo_mensual = $n;
                                $p->save();
                                $mensual++;
                            }
                        }
                    } else {
                        $n = (int) $group->max('consecutivo_mensual');
                        foreach ($ordered as $p) {
                            if ($p->consecutivo_mensual === null) {
                                $p->consecutivo_mensual = ++$n;
                                $p->save();
                                $mensual++;
                            }
                        }
                    }
                }
            });
        }

        $this->info("Listo. global: {$global} · mensual: {$mensual} · fecha_original: {$fechas} (clientes: {$clientIds->count()}).");

        return self::SUCCESS;
    }
}
