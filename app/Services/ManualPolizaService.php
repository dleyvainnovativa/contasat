<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Client;
use App\Models\Period;
use App\Models\Poliza;
use App\Models\PolizaLine;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Manual póliza capture (COI-style). Builds and persists a hand-entered póliza
 * and its partidas, in two states:
 *
 *   borrador  — may be incomplete/unbalanced; no folio assigned yet.
 *   guardada  — validated (>= 2 lines, cuadre = 0, each line account + one side);
 *               a folio is assigned from the shared per-month counter.
 *
 * Correcting a guardada póliza is a reversa (Round C), never an in-place edit;
 * only borradores are editable.
 */
class ManualPolizaService
{
    public function __construct(private readonly PolizaFolioService $folios) {}

    /**
     * The accounts a manual partida may post to: afectables that are active for
     * this client (honoring the per-client overlay), in natural catalog order.
     *
     * @return Collection<int,Account>
     */
    public function postableAccounts(int $clientId): Collection
    {
        return Account::forClient($clientId)
            ->where('es_afectable', true)
            ->activeFor($clientId)
            ->orderBy('sort_key')
            ->get();
    }

    public function store(Client $client, Period $period, int $userId, array $data, string $estado): Poliza
    {
        return DB::transaction(function () use ($client, $period, $userId, $data, $estado) {
            $poliza = Poliza::create([
                'client_id'     => $client->id,
                'period_id'     => $period->id,
                'invoice_id'    => null,
                'tipo'          => 'manual',
                'tipo_sat'      => $data['tipo_sat'],
                'origen'        => 'manual',
                'estado'        => 'borrador',   // folio-less until finalize()
                'capturado_por' => $userId,
                'fecha'         => $data['fecha'],
                'concepto'      => $data['concepto'],
            ]);

            $this->syncLines($poliza, $data['lines']);
            $this->finalize($poliza, $estado);

            return $poliza->refresh();
        });
    }

    public function update(Poliza $poliza, array $data, string $estado): Poliza
    {
        return DB::transaction(function () use ($poliza, $data, $estado) {
            $poliza->update([
                'tipo_sat' => $data['tipo_sat'],
                'fecha'    => $data['fecha'],
                'concepto' => $data['concepto'],
            ]);

            $poliza->lines()->delete();
            $this->syncLines($poliza, $data['lines']);
            $this->finalize($poliza, $estado);

            return $poliza->refresh();
        });
    }

    /**
     * Write the partidas and roll up the totals. Lines without an account or with
     * no amount are dropped (lets a borrador carry half-filled rows). The caller's
     * validation enforces the stricter rules when guardando.
     *
     * @param array<int,array{account_id:mixed,concepto:?string,cargo:mixed,abono:mixed}> $lines
     */
    private function syncLines(Poliza $poliza, array $lines): void
    {
        $accounts = $this->postableAccounts($poliza->client_id)->keyBy('id');

        $cargo = 0.0;
        $abono = 0.0;

        foreach ($lines as $l) {
            $account = $accounts->get((int) ($l['account_id'] ?? 0));
            $c = round((float) ($l['cargo'] ?? 0), 2);
            $a = round((float) ($l['abono'] ?? 0), 2);

            // Skip empty rows (no account, or no amount on either side).
            if (! $account || ($c <= 0 && $a <= 0)) {
                continue;
            }

            PolizaLine::create([
                'poliza_id'     => $poliza->id,
                'account_id'    => $account->id,
                'numero_cuenta' => $account->numero_cuenta,
                'nombre_cuenta' => $account->nombre,
                'concepto'      => trim((string) ($l['concepto'] ?? '')) ?: $poliza->concepto,
                'uuid'          => null,
                'cargo'         => $c,
                'abono'         => $a,
            ]);

            $cargo += $c;
            $abono += $a;
        }

        $poliza->update([
            'total_cargo' => round($cargo, 2),
            'total_abono' => round($abono, 2),
            'cuadra'      => abs($cargo - $abono) < 0.01,
        ]);
    }

    private function finalize(Poliza $poliza, string $estado): void
    {
        if ($estado === 'guardada') {
            $poliza->estado = 'guardada';
            $poliza->save();

            $this->folios->assignFolio($poliza);     // tipo_sat already set on create
            $poliza->num_iden = (string) $poliza->folio;
            $poliza->save();

            return;
        }

        $poliza->estado = 'borrador';
        $poliza->save();
    }
}
