<?php

namespace App\Console\Commands;

use App\Models\Poliza;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Backfills the Dr/Ig/Eg layer added in the pólizas-de-diario foundation:
 *
 *   tipo_sat  derived from the origen `tipo` (Poliza::tipoSatFor)
 *   origen    derived from the origen `tipo` (Poliza::origenFor)
 *   folio     consecutive per (client_id, tipo_sat, period_id), ordered by
 *             (fecha, id). The counter is SHARED by every póliza in that scope —
 *             auto-generated and (future) manual alike — so folios never collide.
 *   estado    normalized to 'guardada' if somehow null (column default already
 *             covers existing rows).
 *
 * Idempotent: by default only fills rows missing tipo_sat / origen / folio, so
 * it's safe to re-run. --force recomputes tipo_sat / origen and renumbers every
 * folio from 1 within each scope.
 *
 *   php artisan polizas:backfill-diario             # fill only missing values
 *   php artisan polizas:backfill-diario --force     # recompute + renumber
 *   php artisan polizas:backfill-diario --client=5  # limit to one client
 */
class BackfillPolizaDiario extends Command
{
    protected $signature = 'polizas:backfill-diario
        {--force : Recompute tipo_sat/origen and renumber all folios}
        {--client= : Limit to a single client id}';

    protected $description = 'Derive tipo_sat/origen and assign per-month folios for existing pólizas';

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

        $stampedTipo = 0;
        $stampedOrigen = 0;
        $foliated = 0;

        foreach ($clientIds as $clientId) {
            DB::transaction(function () use ($clientId, $force, &$stampedTipo, &$stampedOrigen, &$foliated) {
                // Ordered once here; groupBy below preserves this order within groups.
                $polizas = Poliza::where('client_id', $clientId)
                    ->orderBy('fecha')
                    ->orderBy('id')
                    ->get();

                // 1) Stamp tipo_sat / origen / estado.
                foreach ($polizas as $p) {
                    if ($force || $p->tipo_sat === null) {
                        $sat = Poliza::tipoSatFor($p->tipo);
                        if ($sat !== null && $sat !== $p->tipo_sat) {
                            $p->tipo_sat = $sat;
                            $stampedTipo++;
                        }
                    }
                    if ($force || $p->origen === null) {
                        $og = Poliza::origenFor($p->tipo);
                        if ($og !== null && $og !== $p->origen) {
                            $p->origen = $og;
                            $stampedOrigen++;
                        }
                    }
                    if ($p->estado === null) {
                        $p->estado = 'guardada';
                    }
                    if ($p->isDirty()) {
                        $p->save();
                    }
                }

                // 2) Assign folios per (tipo_sat, period_id). Rows without a
                //    tipo_sat or period_id can't be scoped to a month — skip them.
                $groups = $polizas
                    ->filter(fn ($p) => $p->tipo_sat !== null && $p->period_id !== null)
                    ->groupBy(fn ($p) => $p->tipo_sat . '|' . $p->period_id);

                foreach ($groups as $group) {
                    $ordered = $group->values();   // already in (fecha, id) order

                    if ($force) {
                        $n = 0;
                        foreach ($ordered as $p) {
                            $n++;
                            if ($p->folio !== $n) {
                                $p->folio = $n;
                                $p->save();
                                $foliated++;
                            }
                        }
                    } else {
                        // Continue after any folios already assigned in this scope.
                        $n = (int) $group->max('folio');
                        foreach ($ordered as $p) {
                            if ($p->folio === null) {
                                $p->folio = ++$n;
                                $p->save();
                                $foliated++;
                            }
                        }
                    }
                }
            });
        }

        $this->info("Listo. tipo_sat: {$stampedTipo} · origen: {$stampedOrigen} · folios: {$foliated} (clientes: {$clientIds->count()}).");

        return self::SUCCESS;
    }
}
