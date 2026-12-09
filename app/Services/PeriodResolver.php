<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Period;
use Carbon\Carbon;

/**
 * Resolves the period (cliente + mes) that a date belongs to, creating it if
 * needed — the same routing CFDIs use by fecha_emision. Lets a manual póliza be
 * captured for any month, not only the active period.
 */
class PeriodResolver
{
    public function forDate(Client $client, Carbon|string $fecha): Period
    {
        $date = $fecha instanceof Carbon ? $fecha : Carbon::parse($fecha);

        return Period::firstOrCreate([
            'client_id' => $client->id,
            'year'      => (int) $date->year,
            'month'     => (int) $date->month,
        ]);
    }
}
