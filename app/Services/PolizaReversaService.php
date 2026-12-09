<?php

namespace App\Services;

use App\Models\Poliza;
use App\Models\PolizaLine;
use Illuminate\Support\Facades\DB;

/**
 * Reverses a posted póliza (the client's "como git revert"): the original is
 * marked cancelada — never deleted — and a new póliza is booked with every
 * cargo/abono swapped, so the two net to zero in the period.
 *
 * The reversa is a real póliza: it takes its OWN new folio from the shared
 * per-month counter, and the original's folio stays burned (folios are never
 * reused). Both stay in the books and flow to the SAT XML.
 */
class PolizaReversaService
{
    public function __construct(private readonly PolizaConsecutivoService $consecutivos) {}

    public function reverse(Poliza $original, int $userId): Poliza
    {
        return DB::transaction(function () use ($original, $userId) {
            $original->loadMissing('lines');

            $label = $original->numero_poliza ?? $original->num_iden ?? ('#' . $original->id);

            $reversa = Poliza::create([
                'client_id'     => $original->client_id,
                'period_id'     => $original->period_id,
                'invoice_id'    => null,
                'tipo'          => 'reversa',
                'tipo_sat'      => $original->tipo_sat,     // a reversa keeps the type
                'origen'        => 'reversa',
                'estado'        => 'guardada',
                'capturado_por' => $userId,
                'reversa_de_id' => $original->id,
                'fecha'         => optional($original->fecha)->format('Y-m-d'),
                'concepto'      => 'Reversa de ' . $label . ' — ' . $original->concepto,
            ]);

            $cargo = 0.0;
            $abono = 0.0;

            foreach ($original->lines as $line) {
                // Swap sides.
                $c = round((float) $line->abono, 2);
                $a = round((float) $line->cargo, 2);

                PolizaLine::create([
                    'poliza_id'     => $reversa->id,
                    'account_id'    => $line->account_id,
                    'numero_cuenta' => $line->numero_cuenta,
                    'nombre_cuenta' => $line->nombre_cuenta,
                    'concepto'      => 'Reversa: ' . $line->concepto,
                    'uuid'          => null,
                    'cargo'         => $c,
                    'abono'         => $a,
                ]);

                $cargo += $c;
                $abono += $a;
            }

            $reversa->update([
                'total_cargo' => round($cargo, 2),
                'total_abono' => round($abono, 2),
                'cuadra'      => abs($cargo - $abono) < 0.01,
            ]);

            // New consecutivos for the reversa; the original's stay burned.
            $this->consecutivos->assign($reversa);
            $reversa->num_iden = $reversa->num_iden_sat;
            $reversa->save();

            // The original is cancelled, not deleted.
            $original->update(['estado' => 'cancelada']);

            return $reversa->refresh();
        });
    }
}
