<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Client;
use App\Models\Poliza;
use App\Models\PolizaLine;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Manual póliza capture (COI-style). Builds and persists a hand-entered póliza
 * and its partidas.
 *
 *   borrador  — may be incomplete/unbalanced; no consecutivos assigned yet.
 *   guardada  — validated (>= 2 lines, cuadre = 0, each line account + one side);
 *               the two consecutives are assigned and frozen.
 *
 * Numbering & dates:
 *   - The date is free: the póliza routes to the period of its fecha (created if
 *     needed), set once at creation and not moved by a later date edit.
 *   - consecutivo_mensual / consecutivo_global are assigned on guardar and are
 *     immutable; numero_poliza (tipo + fecha) is derived, so it follows the date.
 *   - fecha_original is stamped at creation so an edited date can be flagged.
 *
 * Manual pólizas are editable (draft or guardada); tipo_sat and the identifiers
 * are locked. Auto-generated pólizas are not edited here (they use a reversa).
 */
class ManualPolizaService
{
    public function __construct(
        private readonly PolizaConsecutivoService $consecutivos,
        private readonly PeriodResolver $periods,
    ) {}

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

    public function store(Client $client, int $userId, array $data, string $estado): Poliza
    {
        return DB::transaction(function () use ($client, $userId, $data, $estado) {
            $period = $this->periods->forDate($client, $data['fecha']);

            $poliza = Poliza::create([
                'client_id'      => $client->id,
                'period_id'      => $period->id,
                'invoice_id'     => null,
                'tipo'           => 'manual',
                'tipo_sat'       => $data['tipo_sat'],
                'origen'         => 'manual',
                'estado'         => 'borrador',   // numberless until finalize()
                'capturado_por'  => $userId,
                'fecha'          => $data['fecha'],
                'fecha_original' => $data['fecha'],
                'concepto'       => $data['concepto'],
            ]);

            $this->syncLines($poliza, $data['lines']);
            $this->finalize($poliza, $estado);

            return $poliza->refresh();
        });
    }

    /**
     * Edit a manual póliza. tipo_sat, the period and the consecutives are frozen;
     * the date may move (flagged via fecha_original) and the partidas/concepto are
     * rewritten. A borrador being saved as guardada gets its consecutives here.
     */
    public function update(Poliza $poliza, array $data, string $estado): Poliza
    {
        return DB::transaction(function () use ($poliza, $data, $estado) {
            $wasBorrador = $poliza->isBorrador();

            // A numbered póliza can't be sent back to borrador by an edit.
            if (! $wasBorrador) {
                $estado = 'guardada';
            }

            $poliza->update([
                'fecha'    => $data['fecha'],
                'concepto' => $data['concepto'],
            ]);

            // While still a borrador (unnumbered), keep fecha_original in step with
            // the date, so the "fecha modificada" flag only appears once the póliza
            // is numbered (guardada) and its date is changed afterward.
            if ($wasBorrador) {
                $poliza->fecha_original = $data['fecha'];
                $poliza->save();
            }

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
        $orden = 0;

        foreach ($lines as $l) {
            $account = $accounts->get((int) ($l['account_id'] ?? 0));
            $c = round((float) ($l['cargo'] ?? 0), 2);
            $a = round((float) ($l['abono'] ?? 0), 2);

            if (! $account || ($c <= 0 && $a <= 0)) {
                continue;
            }

            PolizaLine::create([
                'poliza_id'     => $poliza->id,
                'orden'         => $orden++,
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

            // Idempotent: no-op if this póliza was already numbered.
            $this->consecutivos->assign($poliza);
            $poliza->num_iden = $poliza->num_iden_sat;
            $poliza->save();

            return;
        }

        $poliza->estado = 'borrador';
        $poliza->save();
    }
}
