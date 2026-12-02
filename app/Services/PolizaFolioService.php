<?php

namespace App\Services;

use App\Models\Poliza;
use Illuminate\Support\Facades\DB;

/**
 * Stamps the SAT type layer on a póliza and assigns its folio.
 *
 * The folio is consecutive within (client_id, tipo_sat, period_id) and is SHARED
 * by auto-generated and manual pólizas alike, so two pólizas of the same type in
 * the same month never collide. Call stamp() once per póliza, after its lines and
 * totals are written.
 */
class PolizaFolioService
{
    /** Stamp tipo_sat/origen (from the origen `tipo`) and assign the folio. */
    public function stamp(Poliza $poliza): void
    {
        $this->stampType($poliza);
        $this->assignFolio($poliza);
    }

    /**
     * Derive tipo_sat and origen from the póliza's origen `tipo` when they are
     * not already set. Manual pólizas set these explicitly, so this no-ops there.
     */
    public function stampType(Poliza $poliza): void
    {
        $dirty = false;

        if ($poliza->tipo_sat === null && ($sat = Poliza::tipoSatFor((string) $poliza->tipo)) !== null) {
            $poliza->tipo_sat = $sat;
            $dirty = true;
        }

        if ($poliza->origen === null && ($origen = Poliza::origenFor((string) $poliza->tipo)) !== null) {
            $poliza->origen = $origen;
            $dirty = true;
        }

        if ($dirty) {
            $poliza->save();
        }
    }

    /**
     * Assign the next consecutive folio within (client_id, tipo_sat, period_id).
     * No-op if the póliza already has a folio or lacks a tipo_sat / period_id
     * (e.g. a borrador still being captured). The max+lock runs in a transaction
     * so concurrent saves can't hand out the same number.
     */
    public function assignFolio(Poliza $poliza): void
    {
        if ($poliza->folio !== null || $poliza->tipo_sat === null || $poliza->period_id === null) {
            return;
        }

        DB::transaction(function () use ($poliza) {
            $max = Poliza::where('client_id', $poliza->client_id)
                ->where('tipo_sat', $poliza->tipo_sat)
                ->where('period_id', $poliza->period_id)
                ->lockForUpdate()
                ->max('folio');

            $poliza->folio = ((int) $max) + 1;
            $poliza->save();
        });
    }
}
