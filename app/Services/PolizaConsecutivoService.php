<?php

namespace App\Services;

use App\Models\Poliza;
use Illuminate\Support\Facades\DB;

/**
 * Stamps the SAT type layer and assigns a póliza's two consecutives:
 *
 *   consecutivo_mensual  next within (client_id, period_id)  — per cliente + mes
 *   consecutivo_global   next within (client_id)             — per cliente, de por vida
 *
 * Both are assigned once, under a lock so concurrent saves can't collide, and are
 * immutable afterward (they survive a date edit). Shared by the auto generators,
 * manual capture, reversa and apertura so numbering is consistent everywhere.
 */
class PolizaConsecutivoService
{
    /** Stamp tipo_sat/origen (from `tipo`) and assign both consecutives. */
    public function stamp(Poliza $poliza): void
    {
        $this->stampType($poliza);
        $this->assign($poliza);
    }

    /**
     * Derive tipo_sat and origen from the origen `tipo` when not already set.
     * Manual/reversa/apertura set these explicitly, so this no-ops there.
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
     * Assign the monthly and global consecutives. No-op for a value already set,
     * so it's safe to call once per póliza. The monthly one needs a period.
     */
    public function assign(Poliza $poliza): void
    {
        if ($poliza->consecutivo_global !== null && $poliza->consecutivo_mensual !== null) {
            return;
        }

        DB::transaction(function () use ($poliza) {
            if ($poliza->consecutivo_global === null) {
                $maxGlobal = Poliza::where('client_id', $poliza->client_id)
                    ->lockForUpdate()
                    ->max('consecutivo_global');
                $poliza->consecutivo_global = ((int) $maxGlobal) + 1;
            }

            if ($poliza->consecutivo_mensual === null && $poliza->period_id !== null) {
                $maxMensual = Poliza::where('client_id', $poliza->client_id)
                    ->where('period_id', $poliza->period_id)
                    ->lockForUpdate()
                    ->max('consecutivo_mensual');
                $poliza->consecutivo_mensual = ((int) $maxMensual) + 1;
            }

            $poliza->save();
        });
    }
}
