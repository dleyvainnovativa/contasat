<?php

namespace App\Services;

use App\Models\Poliza;
use Illuminate\Support\Facades\DB;

/**
 * Cancels a póliza in place. It stays as a single record marked 'cancelada' with
 * every partida and the totals set to 0, so it nets to nothing and drops out of
 * the contabilidad electrónica and the totals (scopePosted excludes it). No
 * separate reversing póliza is created; the número stays burned.
 */
class PolizaCancelService
{
    public function cancel(Poliza $poliza): Poliza
    {
        return DB::transaction(function () use ($poliza) {
            $poliza->lines()->update(['cargo' => 0, 'abono' => 0]);

            $poliza->update([
                'estado'      => 'cancelada',
                'total_cargo' => 0,
                'total_abono' => 0,
                'cuadra'      => true,
            ]);

            return $poliza->refresh();
        });
    }
}
