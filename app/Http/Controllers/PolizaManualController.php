<?php

namespace App\Http\Controllers;

use App\Models\Period;
use App\Models\Poliza;
use App\Services\ManualPolizaService;
use App\Services\PolizaReversaService;
use App\Services\WorkContext;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Manual póliza capture (pólizas de diario). A COI-style form: header
 * (tipo SAT / fecha / concepto) plus partidas (cuenta / concepto / cargo / abono),
 * saved as a borrador or guardada. Only manual borradores are editable — a saved
 * póliza is corrected with a reversa (Round C).
 */
class PolizaManualController extends Controller
{
    public function __construct(
        private readonly WorkContext $context,
        private readonly ManualPolizaService $service,
        private readonly PolizaReversaService $reversas,
    ) {}

    public function create(): View|RedirectResponse
    {
        if (! $this->context->hasPeriod()) {
            return $this->noContext();
        }

        return view('polizas.manual_form', [
            'poliza'   => null,
            'period'   => $this->context->period(),
            'accounts' => $this->service->postableAccounts($this->context->client()->id),
            'tiposSat' => Poliza::TIPOS_SAT,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        if (! $this->context->hasPeriod()) {
            return $this->noContext();
        }

        $client = $this->context->client();
        $period = $this->context->period();
        $estado = $request->input('action') === 'guardar' ? 'guardada' : 'borrador';

        $data = $this->validatePayload($request, $client->id, $period, $estado);

        $poliza = $this->service->store($client, $period, (int) auth()->id(), $data, $estado);

        return redirect()->route('asientos.index')
            ->with('toast', ['type' => 'success', 'message' => $this->savedMessage($poliza)]);
    }

    public function edit(Poliza $poliza): View|RedirectResponse
    {
        if ($redirect = $this->guard($poliza)) {
            return $redirect;
        }

        return view('polizas.manual_form', [
            'poliza'   => $poliza->load('lines'),
            'period'   => $this->context->period(),
            'accounts' => $this->service->postableAccounts($this->context->client()->id),
            'tiposSat' => Poliza::TIPOS_SAT,
        ]);
    }

    public function update(Request $request, Poliza $poliza): RedirectResponse
    {
        if ($redirect = $this->guard($poliza)) {
            return $redirect;
        }

        $client = $this->context->client();
        $period = $this->context->period();
        $estado = $request->input('action') === 'guardar' ? 'guardada' : 'borrador';

        $data = $this->validatePayload($request, $client->id, $period, $estado);

        $poliza = $this->service->update($poliza, $data, $estado);

        return redirect()->route('asientos.index')
            ->with('toast', ['type' => 'success', 'message' => $this->savedMessage($poliza)]);
    }

    /** Reverse a posted póliza (auto or manual): cancels it and books its mirror. */
    public function reverse(Poliza $poliza): RedirectResponse
    {
        if (! $this->context->hasPeriod()) {
            return $this->noContext();
        }
        if ($poliza->client_id !== $this->context->client()->id) {
            abort(404);
        }
        if (! $poliza->canReverse()) {
            return redirect()->route('asientos.index')->with('toast', [
                'type'    => 'warning',
                'message' => 'Solo se puede reversar una póliza guardada que no sea ya una reversa.',
            ]);
        }

        $reversa = $this->reversas->reverse($poliza, (int) auth()->id());

        return redirect()->route('asientos.index')->with('toast', [
            'type'    => 'success',
            'message' => "Póliza reversada. Se generó la reversa {$reversa->tipo_sat} {$reversa->folio}.",
        ]);
    }

    /** Delete a manual draft (borradores aren't booked, so they can be removed). */
    public function destroy(Poliza $poliza): RedirectResponse
    {
        if ($redirect = $this->guard($poliza)) {
            return $redirect;
        }

        $poliza->lines()->delete();
        $poliza->delete();

        return redirect()->route('asientos.index')->with('toast', [
            'type'    => 'success',
            'message' => 'Borrador eliminado.',
        ]);
    }

    /** Stream the póliza as a COI-style PDF. */
    public function pdf(Poliza $poliza): Response
    {
        if (! $this->context->hasPeriod() || $poliza->client_id !== $this->context->client()->id) {
            abort(404);
        }

        $poliza->load('lines', 'capturadoPor');

        $pdf = Pdf::loadView('pdf.poliza', [
            'poliza' => $poliza,
            'client' => $this->context->client(),
            'period' => $this->context->period(),
        ])->setPaper('letter');

        $folio = $poliza->folio ?? $poliza->num_iden ?? $poliza->id;

        return $pdf->stream("poliza_{$poliza->tipo_sat}_{$folio}.pdf");
    }

    /** Only a manual borrador belonging to the active client may be edited. */
    private function guard(Poliza $poliza): ?RedirectResponse
    {
        if (! $this->context->hasPeriod()) {
            return $this->noContext();
        }

        if ($poliza->client_id !== $this->context->client()->id) {
            abort(404);
        }

        if (! $poliza->isEditable()) {
            return redirect()->route('asientos.index')->with('toast', [
                'type'    => 'warning',
                'message' => 'Solo las pólizas manuales en borrador pueden editarse. Para corregir una guardada, usa una reversa.',
            ]);
        }

        return null;
    }

    /**
     * Normalize and validate the form. A borrador is permissive; guardar enforces
     * the full partida-doble rules (>= 2 partidas, cargo xor abono, cuadre = 0).
     *
     * @return array{tipo_sat:string, fecha:string, concepto:string, lines:array}
     */
    private function validatePayload(Request $request, int $clientId, Period $period, string $estado): array
    {
        $allowedAccountIds = $this->service->postableAccounts($clientId)->pluck('id')->all();

        // Fecha must fall inside the active period's month.
        $monthStart = sprintf('%04d-%02d-01', $period->year, $period->month);
        $monthEnd   = date('Y-m-t', strtotime($monthStart));

        $validated = $request->validate([
            'tipo_sat'           => ['required', Rule::in(array_keys(Poliza::TIPOS_SAT))],
            'fecha'              => ['required', 'date', "after_or_equal:{$monthStart}", "before_or_equal:{$monthEnd}"],
            'concepto'           => ['required', 'string', 'max:255'],
            'lines'              => ['array'],
            'lines.*.account_id' => ['nullable', Rule::in($allowedAccountIds)],
            'lines.*.concepto'   => ['nullable', 'string', 'max:255'],
            'lines.*.cargo'      => ['nullable', 'numeric', 'min:0'],
            'lines.*.abono'      => ['nullable', 'numeric', 'min:0'],
        ], [
            'fecha.after_or_equal'  => 'La fecha debe caer dentro del periodo activo.',
            'fecha.before_or_equal' => 'La fecha debe caer dentro del periodo activo.',
            'lines.*.account_id.in' => 'Una de las cuentas seleccionadas no es válida para este cliente.',
        ]);

        $lines = $this->normalizeLines($validated['lines'] ?? []);

        if ($estado === 'guardada') {
            $this->assertBalanced($lines);
        }

        return [
            'tipo_sat' => $validated['tipo_sat'],
            'fecha'    => $validated['fecha'],
            'concepto' => $validated['concepto'],
            'lines'    => $lines,
        ];
    }

    /** Keep only rows that carry an account and at least one positive side. */
    private function normalizeLines(array $lines): array
    {
        $clean = [];

        foreach ($lines as $l) {
            $accountId = (int) ($l['account_id'] ?? 0);
            $cargo = round((float) ($l['cargo'] ?? 0), 2);
            $abono = round((float) ($l['abono'] ?? 0), 2);

            if ($accountId <= 0 || ($cargo <= 0 && $abono <= 0)) {
                continue;
            }

            $clean[] = [
                'account_id' => $accountId,
                'concepto'   => $l['concepto'] ?? null,
                'cargo'      => $cargo,
                'abono'      => $abono,
            ];
        }

        return $clean;
    }

    /** Partida-doble rules for a guardada póliza. */
    private function assertBalanced(array $lines): void
    {
        $errors = [];

        if (count($lines) < 2) {
            $errors['lines'] = 'Una póliza requiere al menos dos partidas.';
        }

        foreach ($lines as $i => $l) {
            if ($l['cargo'] > 0 && $l['abono'] > 0) {
                $errors["lines.$i"] = 'Cada partida lleva cargo o abono, no ambos.';
            }
        }

        $cargo = array_sum(array_column($lines, 'cargo'));
        $abono = array_sum(array_column($lines, 'abono'));

        if (abs($cargo - $abono) >= 0.01) {
            $errors['cuadre'] = 'La póliza no cuadra: los cargos deben igualar a los abonos.';
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function savedMessage(Poliza $poliza): string
    {
        return $poliza->isBorrador()
            ? 'Borrador guardado.'
            : "Póliza {$poliza->tipo_sat} {$poliza->folio} guardada.";
    }

    private function noContext(): RedirectResponse
    {
        return redirect()->route('dashboard')->with('toast', [
            'type'    => 'warning',
            'message' => 'Selecciona un cliente y periodo primero.',
        ]);
    }
}
