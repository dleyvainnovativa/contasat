<?php

namespace App\Services;

use App\Models\Account;
use App\Models\AccountClientStatus;
use App\Models\Client;
use App\Models\Poliza;
use App\Models\PolizaLine;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Builds the "póliza de apertura" (Diario) from a client's saldos iniciales:
 * every afectable account with a non-zero saldo for the period is booked on its
 * natural side (naturaleza D → cargo, A → abono). A balanced trial balance makes
 * the póliza cuadre on its own; if it doesn't, the póliza is still created and
 * flagged as descuadre (no balancing account is assumed).
 *
 * It regenerates: any prior auto-apertura for the client + period is removed and
 * rebuilt from the current saldos, so a re-import always matches what's on file.
 */
class AperturaPolizaService
{
    public function __construct(
        private readonly PolizaConsecutivoService $consecutivos,
        private readonly PeriodResolver $periods,
    ) {}

    public function generate(Client $client, int $year, int $month): ?Poliza
    {
        return DB::transaction(function () use ($client, $year, $month) {
            $fecha  = Carbon::create($year, $month, 1)->toDateString();
            $period = $this->periods->forDate($client, $fecha);

            // Regenerate: drop the previous auto-apertura for this period.
            Poliza::where('client_id', $client->id)
                ->where('period_id', $period->id)
                ->where('origen', 'apertura')
                ->get()
                ->each(function (Poliza $old) {
                    $old->lines()->delete();
                    $old->delete();
                });

            $rows = $this->saldoRows($client, $year, $month);
            if ($rows->isEmpty()) {
                return null;
            }

            $poliza = Poliza::create([
                'client_id'      => $client->id,
                'period_id'      => $period->id,
                'invoice_id'     => null,
                'tipo'           => 'apertura',
                'tipo_sat'       => 'Dr',
                'origen'         => 'apertura',
                'estado'         => 'guardada',
                'capturado_por'  => null,
                'fecha'          => $fecha,
                'fecha_original' => $fecha,
                'concepto'       => sprintf('Póliza de apertura — saldos iniciales %02d/%04d', $month, $year),
            ]);

            $cargo = 0.0;
            $abono = 0.0;
            $orden = 0;

            foreach ($rows as $row) {
                [$c, $a] = $this->sides($row['account']->naturaleza, $row['saldo']);

                PolizaLine::create([
                    'poliza_id'     => $poliza->id,
                    'orden'         => $orden++,
                    'account_id'    => $row['account']->id,
                    'numero_cuenta' => $row['account']->numero_cuenta,
                    'nombre_cuenta' => $row['account']->nombre,
                    'concepto'      => 'Saldo inicial',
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

            $this->consecutivos->assign($poliza);
            $poliza->num_iden = $poliza->num_iden_sat;
            $poliza->save();

            return $poliza->refresh();
        });
    }

    /**
     * Afectable accounts carrying a non-zero saldo for this period: client-owned
     * accounts on their own row, plus global accounts via the per-client overlay.
     *
     * @return Collection<int,array{account:Account, saldo:float}>
     */
    private function saldoRows(Client $client, int $year, int $month): Collection
    {
        $rows = collect();

        Account::where('client_id', $client->id)
            ->where('es_afectable', true)
            ->where('saldo_inicial_year', $year)
            ->where('saldo_inicial_month', $month)
            ->where('saldo_inicial', '!=', 0)
            ->get()
            ->each(fn (Account $a) => $rows->push(['account' => $a, 'saldo' => (float) $a->saldo_inicial]));

        AccountClientStatus::where('client_id', $client->id)
            ->where('saldo_inicial_year', $year)
            ->where('saldo_inicial_month', $month)
            ->where('saldo_inicial', '!=', 0)
            ->with('account')
            ->get()
            ->each(function (AccountClientStatus $overlay) use ($rows) {
                $account = $overlay->account;
                if ($account && $account->es_afectable) {
                    $rows->push(['account' => $account, 'saldo' => (float) $overlay->saldo_inicial]);
                }
            });

        return $rows;
    }

    /**
     * Place the saldo on its natural side (D → cargo, A → abono). A negative saldo
     * is contra-natural, so it flips to the other side with its absolute value.
     */
    private function sides(?string $naturaleza, float $saldo): array
    {
        $amount  = round(abs($saldo), 2);
        $isDebit = $naturaleza === 'D';

        if ($saldo < 0) {
            $isDebit = ! $isDebit;
        }

        return $isDebit ? [$amount, 0.0] : [0.0, $amount];
    }
}
