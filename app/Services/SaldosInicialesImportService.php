<?php

namespace App\Services;

use App\Models\Account;
use App\Models\AccountClientStatus;
use App\Models\Client;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;

/**
 * Imports a client's "Saldos Iniciales" workbook into their chart of accounts.
 *
 * File format (4 columns, header row):
 *   Código agrupador | Descripción de la cuenta | RFC | Saldo Inicial
 *
 * Each row becomes a CHILD subaccount of the account named in "Código agrupador"
 * (resolved by numero_cuenta, global or client-owned). The child inherits the
 * parent's naturaleza / nivel / agrupador, takes the row's Descripción as its
 * name, and stores the Saldo Inicial. es_afectable = true, auto_generada = false.
 *
 * De-duplication ladder (per parent). A row is matched to an existing child by
 * identity, strongest first:
 *   1. RFC — if the row carries an RFC and a child under the same parent has it
 *      (including subaccounts previously minted from invoices by
 *      CounterpartyAccountService), that is the SAME account. RFC wins: a row
 *      whose RFC matches nobody is NEW even if a name collides (different entity).
 *      If the file's description differs from the stored name, it's surfaced
 *      (name_differs) but the stored name is kept.
 *   2. Name — a row WITHOUT an RFC matches by normalized name (case/accent
 *      insensitive) under the parent, so re-importing a no-RFC file updates the
 *      same child instead of minting duplicates. Two children sharing that name
 *      is ambiguous: the row is flagged and not importable.
 * A match resolves to:
 *   - existing saldo is 0/empty  -> set it (status "update")
 *   - existing saldo is non-zero -> conflict; the user chooses override / ignore
 *
 * Two steps, stateless (no file is persisted): parse() returns a preview the
 * user checks/unchecks; commit() applies exactly the rows the browser sends back,
 * re-resolving everything server-side.
 */
class SaldosInicialesImportService
{
    public function __construct(private readonly AperturaPolizaService $apertura) {}

    /**
     * Parse the file into preview rows for the confirm screen.
     *
     * @return array<int, array<string,mixed>>
     */
    public function parse(string $absolutePath, Client $client): array
    {
        $raw = $this->readRows($absolutePath);
        if (empty($raw)) {
            throw new RuntimeException('El archivo no contiene filas legibles.');
        }

        // Running per-parent suffix counters so the proposed numbers in the
        // preview don't collide with each other within the same file.
        $nextByParent = [];
        $preview = [];

        foreach ($raw as $i => $row) {
            $codigo = $row['codigo'];
            $rfc    = $row['rfc'];
            $parent = $this->resolveParent($codigo, $client->id);

            $entry = [
                'line'        => $i + 2,            // human row number (after header)
                'codigo'      => $codigo,
                'descripcion' => $row['descripcion'],
                'rfc'         => $rfc,
                'saldo'       => $row['saldo'],
                'year'        => $row['year'],
                'month'       => $row['month'],
                'parent_nombre' => $parent?->nombre,
                'status'      => 'new',
                'importable'  => true,
                'default_checked' => true,
                'existing_saldo'  => null,
                'proposed_numero' => null,
                'note'        => null,
            ];

            if (! $parent) {
                $preview[] = array_merge($entry, [
                    'status'     => 'error',
                    'importable' => false,
                    'default_checked' => false,
                    'note'       => "No existe la cuenta padre {$codigo} en el catálogo.",
                ]);
                continue;
            }

            // If the código points to an afectable (postable) account, the saldo
            // is charged directly on it — no child subaccount is created. For a
            // GLOBAL account the saldo is per-client (overlay); for a client-owned
            // account it lives on the row.
            if ($parent->es_afectable) {
                if ($parent->client_id === null) {
                    $overlay = AccountClientStatus::where('client_id', $client->id)
                        ->where('account_id', $parent->id)->first();
                    $current = (float) ($overlay->saldo_inicial ?? 0);
                    $scope = ' (global, saldo por cliente)';
                } else {
                    $current = (float) $parent->saldo_inicial;
                    $scope = '';
                }
                $hasSaldo = $current != 0.0;
                $preview[] = array_merge($entry, [
                    'status'          => $hasSaldo ? 'conflict' : 'self',
                    'existing_numero' => $parent->numero_cuenta,
                    'existing_saldo'  => $current,
                    'default_checked' => ! $hasSaldo,
                    'proposed_numero' => $parent->numero_cuenta,
                    'note'            => $hasSaldo
                        ? "{$parent->numero_cuenta} (afectable{$scope}) ya tiene saldo. Marca para sobrescribir."
                        : "Afectable: el saldo se asigna directamente a {$parent->numero_cuenta}{$scope}.",
                ]);
                continue;
            }

            // Identity match under this parent (RFC first, then name).
            $match = $this->findExisting($parent->id, $client->id, $rfc, $row['descripcion']);

            if ($match['ambiguous']) {
                $preview[] = array_merge($entry, [
                    'status'          => 'ambiguous',
                    'importable'      => false,
                    'default_checked' => false,
                    'note'            => "Hay más de una cuenta llamada «{$row['descripcion']}» bajo {$codigo}. Resuélvelo manualmente.",
                ]);
                continue;
            }

            $existing = $match['account'];

            if ($existing) {
                $hasSaldo  = (float) $existing->saldo_inicial != 0.0;
                $nameNote  = $match['name_differs']
                    ? " El nombre del archivo difiere del registrado («{$existing->nombre}»); se conserva el actual."
                    : '';
                $preview[] = array_merge($entry, [
                    'status'          => $hasSaldo ? 'conflict' : 'update',
                    'existing_numero' => $existing->numero_cuenta,
                    'existing_saldo'  => (float) $existing->saldo_inicial,
                    'default_checked' => ! $hasSaldo,  // conflict defaults to ignore
                    'name_differs'    => $match['name_differs'],
                    'note'            => ($hasSaldo
                        ? "Ya existe {$existing->numero_cuenta} con saldo. Marca para sobrescribir."
                        : "Coincide con {$existing->numero_cuenta}; se asignará el saldo.") . $nameNote,
                ]);
                continue;
            }

            // New child — propose the next suffix (display only; commit recomputes).
            if (! isset($nextByParent[$parent->id])) {
                $nextByParent[$parent->id] = $this->maxSuffix($parent->id, $client->id);
            }
            $nextByParent[$parent->id]++;
            $preview[] = array_merge($entry, [
                'proposed_numero' => $parent->numero_cuenta . '.' . $nextByParent[$parent->id],
            ]);
        }

        return $preview;
    }

    /**
     * Apply the selected rows. Each row carries codigo, descripcion, rfc, saldo
     * and an action ('create' | 'update' | 'override'). Everything is re-resolved
     * here — the browser's account identities are not trusted.
     *
     * @param  array<int, array<string,mixed>>  $rows
     * @return array{imported:int, updated:int, skipped:int, errors:array<int,string>}
     */
    public function commit(Client $client, array $rows): array
    {
        $summary = ['imported' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => []];
        $counters = [];   // parent_id => last suffix used this commit

        DB::transaction(function () use ($client, $rows, &$summary, &$counters) {
            foreach ($rows as $row) {
                $codigo      = $this->canonicalCode($row['codigo'] ?? '');
                $descripcion = trim((string) ($row['descripcion'] ?? ''));
                $rfc         = $this->cleanRfc($row['rfc'] ?? null);
                $saldo       = $this->toFloat($row['saldo'] ?? 0);
                $year        = $this->parseYear($row['year'] ?? null);
                $month       = $this->parseMonth($row['month'] ?? null);
                $action      = $row['action'] ?? 'create';

                $parent = $this->resolveParent($codigo, $client->id);
                if (! $parent) {
                    $summary['skipped']++;
                    $summary['errors'][] = "Cuenta padre {$codigo} no encontrada.";
                    continue;
                }

                // Afectable código => charge the saldo directly on that account.
                if ($parent->es_afectable) {
                    if ($parent->client_id === null) {
                        // Global account → per-client saldo in the overlay.
                        $overlay = AccountClientStatus::firstOrNew([
                            'client_id'  => $client->id,
                            'account_id' => $parent->id,
                        ]);
                        $current = (float) ($overlay->saldo_inicial ?? 0);
                        if ($current != 0.0 && $action !== 'override') {
                            $summary['skipped']++;
                            continue;
                        }
                        if (! $overlay->exists) {
                            $overlay->activo = (bool) $parent->activo;   // keep current visibility
                        }
                        $overlay->saldo_inicial       = $saldo;
                        $overlay->saldo_inicial_year  = $year;
                        $overlay->saldo_inicial_month = $month;
                        $overlay->save();
                    } else {
                        // Client-owned account → saldo on its own row.
                        if ((float) $parent->saldo_inicial != 0.0 && $action !== 'override') {
                            $summary['skipped']++;
                            continue;
                        }
                        $parent->update([
                            'saldo_inicial'       => $saldo,
                            'saldo_inicial_year'  => $year,
                            'saldo_inicial_month' => $month,
                        ]);
                    }
                    $summary['updated']++;
                    continue;
                }

                // Identity match (RFC first, then name) => update existing.
                $match = $this->findExisting($parent->id, $client->id, $rfc, $descripcion);
                if ($match['ambiguous']) {
                    $summary['skipped']++;
                    $summary['errors'][] = "Nombre ambiguo «{$descripcion}» bajo {$codigo}; no se importó.";
                    continue;
                }
                $existing = $match['account'];
                if ($existing) {
                    $hasSaldo = (float) $existing->saldo_inicial != 0.0;
                    if ($hasSaldo && $action !== 'override') {
                        $summary['skipped']++;      // ignore
                        continue;
                    }
                    // The stored name is kept; only the saldo (and its period) move.
                    $existing->update([
                        'saldo_inicial'       => $saldo,
                        'saldo_inicial_year'  => $year,
                        'saldo_inicial_month' => $month,
                    ]);
                    $summary['updated']++;
                    continue;
                }

                // New child under the parent.
                if (! isset($counters[$parent->id])) {
                    $counters[$parent->id] = $this->maxSuffix($parent->id, $client->id);
                }
                $counters[$parent->id]++;
                $numero = $parent->numero_cuenta . '.' . $counters[$parent->id];

                Account::create([
                    'client_id'        => $client->id,
                    'parent_id'        => $parent->id,
                    'codigo_agrupador' => $parent->codigo_agrupador,
                    'numero_cuenta'    => $numero,
                    'nombre'           => $descripcion !== '' ? mb_substr($descripcion, 0, 200) : $numero,
                    'rfc_asociado'     => $rfc,
                    'nivel'            => min((int) ($parent->nivel ?? 1) + 1, 6),
                    'naturaleza'       => $parent->naturaleza,
                    'tipo'             => 'Afectable',
                    'es_afectable'     => true,
                    'auto_generada'    => false,
                    'activo'           => true,
                    'saldo_inicial'    => $saldo,
                    'saldo_inicial_year'  => $year,
                    'saldo_inicial_month' => $month,
                ]);
                $summary['imported']++;
            }
        });

        // Regenerate the póliza de apertura for each period the file touched.
        $summary['aperturas'] = [];
        $periods = [];
        foreach ($rows as $row) {
            $y = $this->parseYear($row['year'] ?? null);
            $m = $this->parseMonth($row['month'] ?? null);
            if ($y && $m) {
                $periods["$y-$m"] = [$y, $m];
            }
        }
        foreach ($periods as [$y, $m]) {
            if ($this->apertura->generate($client, $y, $m)) {
                $summary['aperturas'][] = sprintf('%02d/%04d', $m, $y);
            }
        }

        return $summary;
    }

    /** Resolve the parent account named by a código agrupador (global or client). */
    private function resolveParent(string $codigo, int $clientId): ?Account
    {
        return Account::forClient($clientId)
            ->where('numero_cuenta', $codigo)
            ->orderByRaw('client_id IS NULL')   // prefer a client-owned match over global
            ->first();
    }

    /**
     * Resolve an incoming row to an existing child account under $parentId.
     * RFC is the strongest identity and wins outright: if the row has an RFC,
     * only an RFC match counts (a name collision is a different entity, so the
     * row is treated as new). Without an RFC, fall back to a normalized-name
     * match; two children sharing that name is ambiguous.
     *
     * @return array{account:?Account, ambiguous:bool, name_differs:bool}
     */
    private function findExisting(int $parentId, int $clientId, ?string $rfc, string $descripcion): array
    {
        $none = ['account' => null, 'ambiguous' => false, 'name_differs' => false];

        // 1) RFC — authoritative. No fallback to name when an RFC is present.
        if ($rfc) {
            $byRfc = Account::clientOwned($clientId)
                ->where('parent_id', $parentId)
                ->where('rfc_asociado', $rfc)
                ->first();

            if (! $byRfc) {
                return $none;
            }

            $nameDiffers = $descripcion !== ''
                && $this->norm($byRfc->nombre) !== $this->norm($descripcion);

            return ['account' => $byRfc, 'ambiguous' => false, 'name_differs' => $nameDiffers];
        }

        // 2) Name — normalized, case/accent-insensitive, scoped to the parent.
        $target = $this->norm($descripcion);
        if ($target === '') {
            return $none;
        }

        $candidates = Account::clientOwned($clientId)
            ->where('parent_id', $parentId)
            ->get()
            ->filter(fn (Account $a) => $this->norm($a->nombre) === $target)
            ->values();

        if ($candidates->count() > 1) {
            return ['account' => null, 'ambiguous' => true, 'name_differs' => false];
        }

        return ['account' => $candidates->first(), 'ambiguous' => false, 'name_differs' => false];
    }

    /** Highest numeric suffix already used by children of $parentId (global + client). */
    private function maxSuffix(int $parentId, int $clientId): int
    {
        $max = 0;
        $codes = Account::where('parent_id', $parentId)
            ->where(fn ($q) => $q->whereNull('client_id')->orWhere('client_id', $clientId))
            ->pluck('numero_cuenta');

        foreach ($codes as $code) {
            if (preg_match('/\.(\d+)$/', (string) $code, $m)) {
                $max = max($max, (int) $m[1]);
            }
        }

        return $max;
    }

    /**
     * Read the file into normalized rows. Columns are located by header name
     * (Código agrupador · Descripción · RFC · Saldo inicial, plus optional
     * Mes/Month and Año/Year), with positional fallback for the core four.
     *
     * @return array<int, array{codigo:string, descripcion:string, rfc:?string, saldo:float, year:?int, month:?int}>
     */
    private function readRows(string $path): array
    {
        if (! is_file($path)) {
            throw new RuntimeException('Archivo no encontrado.');
        }

        try {
            $spreadsheet = IOFactory::load($path);
        } catch (\Throwable $e) {
            throw new RuntimeException('No se pudo leer el archivo: ' . $e->getMessage(), previous: $e);
        }

        // Read RAW values (formatData = false). A numeric código like 102.01 must
        // not come through the General formatter, which on some PHP builds leaks
        // the binary-float form "102.010000000000005"; canonicalCode normalizes it.
        $cells = $spreadsheet->getActiveSheet()->toArray(null, true, false);
        if (empty($cells)) {
            return [];
        }

        $map = $this->mapColumns($cells);
        $out = [];

        foreach ($cells as $i => $r) {
            if ($i === $map['_headerRow']) {
                continue;
            }

            $codigo = $this->canonicalCode($r[$map['codigo']] ?? '');
            if ($codigo === '' || ! preg_match('/^\d+(\.\d+)*$/', $codigo)) {
                continue;
            }

            $out[] = [
                'codigo'      => $codigo,
                'descripcion' => isset($r[$map['descripcion']]) ? trim((string) $r[$map['descripcion']]) : '',
                'rfc'         => $this->cleanRfc($r[$map['rfc']] ?? null),
                'saldo'       => $this->toFloat($r[$map['saldo']] ?? 0),
                'year'        => $map['year'] !== null ? $this->parseYear($r[$map['year']] ?? null) : null,
                'month'       => $map['month'] !== null ? $this->parseMonth($r[$map['month']] ?? null) : null,
            ];
        }

        return $out;
    }

    /**
     * Locate columns by header name. Falls back to the original positions
     * (0=código, 1=descripción, 2=rfc, 3=saldo) when no header row is found.
     *
     * @return array{codigo:int, descripcion:int, rfc:int, saldo:int, year:?int, month:?int, _headerRow:int}
     */
    private function mapColumns(array $cells): array
    {
        $map = ['codigo' => 0, 'descripcion' => 1, 'rfc' => 2, 'saldo' => 3, 'year' => null, 'month' => null, '_headerRow' => -1];

        foreach (array_slice($cells, 0, 5, true) as $i => $r) {
            $found = false;
            foreach ($r as $idx => $v) {
                $h = $this->norm($v);
                if ($h === '') {
                    continue;
                }
                if (str_contains($h, 'agrupador') || str_contains($h, 'codigo')) { $map['codigo'] = $idx; $found = true; }
                elseif (str_contains($h, 'descrip') || str_contains($h, 'nombre')) { $map['descripcion'] = $idx; $found = true; }
                elseif (str_contains($h, 'rfc')) { $map['rfc'] = $idx; $found = true; }
                elseif (str_contains($h, 'saldo')) { $map['saldo'] = $idx; $found = true; }
                elseif ($h === 'mes' || str_contains($h, 'month')) { $map['month'] = $idx; $found = true; }
                elseif (str_contains($h, 'ano') || str_contains($h, 'anio') || str_contains($h, 'year') || str_contains($h, 'ejercicio')) { $map['year'] = $idx; $found = true; }
            }
            if ($found) {
                $map['_headerRow'] = $i;
                break;
            }
        }

        return $map;
    }

    private function norm(mixed $v): string
    {
        $s = mb_strtolower(trim((string) ($v ?? '')));

        return strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n', 'ü' => 'u']);
    }

    private function parseYear(mixed $v): ?int
    {
        if ($v === null || $v === '' || ! is_numeric($v)) {
            return null;
        }
        $y = (int) $v;

        return ($y >= 2000 && $y <= 2100) ? $y : null;
    }

    /** Month as 1-12, from a number or a Spanish month name. */
    private function parseMonth(mixed $v): ?int
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_numeric($v)) {
            $m = (int) $v;

            return ($m >= 1 && $m <= 12) ? $m : null;
        }

        $s = $this->norm((string) $v);
        $names = ['ene' => 1, 'feb' => 2, 'mar' => 3, 'abr' => 4, 'may' => 5, 'jun' => 6,
                  'jul' => 7, 'ago' => 8, 'sep' => 9, 'set' => 9, 'oct' => 10, 'nov' => 11, 'dic' => 12];
        foreach ($names as $prefix => $num) {
            if (str_starts_with($s, $prefix)) {
                return $num;
            }
        }

        return null;
    }

    /**
     * Normalize a código agrupador to the catalog's canonical form, tolerant of
     * how Excel stored it: a number (102.01 -> "102.01"), an integer (100 -> "100"),
     * or text ("105.01"). Numeric values are rounded to 2 decimals so binary-float
     * noise ("102.010000000000005") can't leak in, and an all-zero decimal collapses
     * to an integer. Agrupadores are NNN.NN at most, so 2-decimal rounding is exact.
     */
    private function canonicalCode(mixed $raw): string
    {
        if (is_int($raw) || is_float($raw)) {
            $s = number_format((float) $raw, 2, '.', '');
        } else {
            $s = trim((string) $raw);
            if ($s === '') {
                return '';
            }
            if (is_numeric($s)) {
                $s = number_format(round((float) $s, 2), 2, '.', '');
            } else {
                // Non-numeric (e.g. a multi-level 105.01.3): keep digits and dots.
                return rtrim(preg_replace('/[^\d.]/', '', $s) ?? '', '.');
            }
        }

        if (preg_match('/^(\d+)\.(\d+)$/', $s, $m)) {
            return preg_match('/^0+$/', $m[2]) ? $m[1] : "{$m[1]}.{$m[2]}";
        }

        return $s;
    }

    private function cleanRfc(mixed $rfc): ?string
    {
        $rfc = strtoupper(trim((string) ($rfc ?? '')));
        return $rfc !== '' ? $rfc : null;
    }

    private function toFloat(mixed $v): float
    {
        if (is_numeric($v)) {
            return (float) $v;
        }
        // Strip currency symbols, thousands separators, spaces.
        $clean = preg_replace('/[^\d.\-]/', '', str_replace(',', '', (string) $v)) ?? '';
        return $clean === '' ? 0.0 : (float) $clean;
    }
}
