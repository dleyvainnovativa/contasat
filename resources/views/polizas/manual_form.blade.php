@extends('layouts.app')
@section('title', ($poliza ? 'Editar póliza' : 'Nueva póliza') . ' · ContaSAT')

@section('content')
@php
    $isEdit     = (bool) $poliza;
    $action     = $isEdit ? route('asientos.update', $poliza) : route('asientos.store');
    $today      = date('Y-m-d');
    // The date is free; it defaults to today and routes to its own period.
    $defaultFecha  = old('fecha') ?? optional($poliza?->fecha)->format('Y-m-d') ?? $today;
    $tipoSatActual = old('tipo_sat', $poliza?->tipo_sat);

    // Shared <option> list for every account select.
    $accountOptions = '<option value="">Selecciona cuenta…</option>';
    foreach ($accounts as $acc) {
        $accountOptions .= '<option value="' . $acc->id . '">' . e($acc->full_label) . '</option>';
    }

    // Initial rows: from old() on a validation bounce, else the póliza, else two blanks.
    $initialLines = collect(old('lines'));
    if ($initialLines->isEmpty()) {
        $initialLines = $isEdit
            ? $poliza->lines->map(fn ($l) => [
                'account_id' => $l->account_id,
                'concepto'   => $l->concepto,
                'cargo'      => (float) $l->cargo > 0 ? rtrim(rtrim(number_format($l->cargo, 2, '.', ''), '0'), '.') : '',
                'abono'      => (float) $l->abono > 0 ? rtrim(rtrim(number_format($l->abono, 2, '.', ''), '0'), '.') : '',
            ])
            : collect([['account_id' => '', 'concepto' => '', 'cargo' => '', 'abono' => ''],
                       ['account_id' => '', 'concepto' => '', 'cargo' => '', 'abono' => '']]);
    }
@endphp

<style>
    .mp-wrap { max-width: 1100px; margin: 0 auto; }
    .mp-card { border: 1px solid var(--border); border-radius: var(--radius-lg); background: var(--surface); padding: 1.1rem 1.25rem; }
    .mp-head { display: grid; grid-template-columns: 160px 170px 1fr; gap: 1rem; }
    .mp-grid { width: 100%; border-collapse: separate; border-spacing: 0; font-size: 13px; margin-top: .4rem; }
    .mp-grid th { text-align: left; font-size: 11px; text-transform: uppercase; letter-spacing: .03em; color: var(--muted); padding: .4rem .5rem; border-bottom: 1px solid var(--border); }
    .mp-grid td { padding: .35rem .5rem; vertical-align: top; }
    .mp-grid td.num input { text-align: right; }
    .mp-grid .form-control, .mp-grid .form-select { width: 100%; }
    .mp-foot { display: flex; justify-content: flex-end; gap: 2rem; align-items: center; margin-top: .6rem; padding-top: .6rem; border-top: 1px solid var(--border); font-size: 13px; }
    .mp-foot .amt { font-variant-numeric: tabular-nums; font-weight: 600; min-width: 120px; text-align: right; display: inline-block; }
    .mp-diff.ok { color: var(--success, #19c37d); }
    .mp-diff.bad { color: var(--danger, #e5484d); }
    .mp-actions { display: flex; justify-content: space-between; align-items: center; margin-top: 1rem; }
    .mp-errors { border: 1px solid var(--danger, #e5484d); border-radius: var(--radius-lg); padding: .6rem .9rem; margin-bottom: 1rem; color: var(--danger, #e5484d); font-size: 13px; }
    .mp-col-h { width: 26px; text-align: center; }
    .mp-col-acc { width: 38%; } .mp-col-con { width: 26%; } .mp-col-amt { width: 13%; } .mp-col-x { width: 84px; white-space: nowrap; }
    .mp-handle { cursor: grab; user-select: none; color: var(--muted); font-size: 16px; line-height: 1; }
    .mp-row.mp-dragging { opacity: .45; }
    .mp-calc-pad { display: grid; grid-template-columns: repeat(4, 1fr); gap: .35rem; }
    .mp-calc-pad button { padding: .55rem 0; font-size: 15px; }
    /* Restore Bootstrap input-group flex (the width:100% rule above breaks it). */
    .mp-grid .input-group { flex-wrap: nowrap; }
    .mp-grid .input-group .form-control { width: 1%; min-width: 0; }
</style>

<div class="mp-wrap">
    <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:1rem;">
        <h1 style="font-size:19px; margin:0;">{{ $isEdit ? 'Editar póliza' : 'Nueva póliza' }}@if($isEdit && $poliza->numero_poliza) <span class="as-muted" style="font-size:13px;">· {{ $poliza->numero_poliza }}</span>@endif</h1>
        <a href="{{ route('asientos.index') }}" class="btn btn-soft btn-sm">Volver</a>
    </div>

    @if ($errors->any())
        <div class="mp-errors">
            @foreach ($errors->unique() as $message)
                <div>{{ $message }}</div>
            @endforeach
        </div>
    @endif

    <form method="POST" action="{{ $action }}" id="mpForm">
        @csrf
        @if ($isEdit) @method('PUT') @endif

        <div class="mp-card">
            @if ($isEdit)
            <div class="as-muted" style="font-size:12px; margin-bottom:.85rem; display:flex; gap:1.5rem; align-items:center; flex-wrap:wrap;">
                <span>Cons. mensual: <strong>{{ $poliza->consecutivo_mensual ?? '—' }}</strong></span>
                <span>Cons. global: <strong>{{ $poliza->consecutivo_global ?? '—' }}</strong></span>
                @if ($poliza->fechaModificada())
                <span class="badge-status s-warning" style="font-size:10px;">Fecha modificada</span>
                @endif
            </div>
            @endif
            <div class="mp-head">
                <div>
                    <label class="form-label">Tipo SAT</label>
                    @if ($isEdit)
                        {{-- Locked on edit: tipo never changes once numbered. --}}
                        <select class="form-select" disabled>
                            @foreach ($tiposSat as $code => $label)
                                <option @selected($tipoSatActual === $code)>{{ $code }} · {{ $label }}</option>
                            @endforeach
                        </select>
                        <input type="hidden" name="tipo_sat" value="{{ $tipoSatActual }}">
                    @else
                        <select name="tipo_sat" class="form-select" required>
                            @foreach ($tiposSat as $code => $label)
                                <option value="{{ $code }}" @selected($tipoSatActual === $code)>{{ $code }} · {{ $label }}</option>
                            @endforeach
                        </select>
                    @endif
                </div>
                <div>
                    <label class="form-label">Fecha</label>
                    <input type="date" name="fecha" class="form-control" value="{{ $defaultFecha }}" required>
                </div>
                <div>
                    <label class="form-label">Concepto</label>
                    <input type="text" name="concepto" class="form-control" maxlength="255"
                           value="{{ old('concepto', $poliza?->concepto) }}" placeholder="Concepto de la póliza" required>
                </div>
            </div>

            <table class="mp-grid">
                <thead>
                    <tr>
                        <th class="mp-col-h"></th>
                        <th class="mp-col-acc">Cuenta</th>
                        <th class="mp-col-con">Concepto del movimiento</th>
                        <th class="mp-col-amt" style="text-align:right;">Cargo</th>
                        <th class="mp-col-amt" style="text-align:right;">Abono</th>
                        <th class="mp-col-x"></th>
                    </tr>
                </thead>
                <tbody id="mpLines">
                    @foreach ($initialLines as $i => $l)
                    <tr class="mp-row">
                        <td class="mp-col-h"><span class="mp-handle" title="Arrastrar para reordenar"><i class="fa-solid fa-grip-vertical"></i></span></td>
                        <td class="mp-col-acc">
                            <select class="form-select mp-acc" data-account="{{ $l['account_id'] ?? '' }}">{!! $accountOptions !!}</select>
                        </td>
                        <td class="mp-col-con"><input type="text" class="form-control mp-con" maxlength="255" value="{{ $l['concepto'] ?? '' }}"></td>
                        <td class="mp-col-amt num">
                            <div class="input-group input-group-sm">
                                <input type="number" step="0.01" min="0" class="form-control mp-cargo" value="{{ $l['cargo'] ?? '' }}">
                                <button type="button" class="btn btn-soft mp-calc" tabindex="-1" title="Calculadora"><i class="fa-solid fa-calculator"></i></button>
                            </div>
                        </td>
                        <td class="mp-col-amt num">
                            <div class="input-group input-group-sm">
                                <input type="number" step="0.01" min="0" class="form-control mp-abono" value="{{ $l['abono'] ?? '' }}">
                                <button type="button" class="btn btn-soft mp-calc" tabindex="-1" title="Calculadora"><i class="fa-solid fa-calculator"></i></button>
                            </div>
                        </td>
                        <td class="mp-col-x">
                            <button type="button" class="btn btn-soft btn-sm mp-adj" title="Ajustar diferencia en esta partida"><i class="fa-solid fa-scale-balanced"></i></button>
                            <button type="button" class="btn btn-soft btn-sm mp-del" title="Quitar"><i class="fa-solid fa-xmark"></i></button>
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>

            <div style="margin-top:.5rem;">
                <button type="button" class="btn btn-soft btn-sm" id="mpAddRow">+ Agregar partida</button>
            </div>

            <div class="mp-foot">
                <div>No. de partidas: <span class="amt" id="mpCount">0</span></div>
                <div>Cargos: <span class="amt" id="mpCargo">0.00</span></div>
                <div>Abonos: <span class="amt" id="mpAbono">0.00</span></div>
                <div>Diferencia: <span class="amt mp-diff" id="mpDiff">0.00</span></div>
            </div>
        </div>

        <div class="mp-actions">
            <span class="as-muted" style="font-size:12px;">Un borrador puede quedar incompleto. Guardar asigna los consecutivos y exige que la póliza cuadre.</span>
            <div style="display:flex; gap:.6rem;">
                <button type="submit" name="action" value="borrador" class="btn btn-soft">Guardar borrador</button>
                <button type="submit" name="action" value="guardar" class="btn btn-brand" id="mpSave">Guardar</button>
            </div>
        </div>
    </form>
</div>

<div class="modal fade" id="mpCalcModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-sm modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" style="font-size:15px;">Calculadora</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <input type="text" id="mpCalcDisplay" class="form-control mb-2" readonly value="0"
                       style="text-align:right; font-size:18px; font-variant-numeric:tabular-nums;">
                <div class="mp-calc-pad">
                    <button type="button" class="btn btn-soft" data-k="7">7</button>
                    <button type="button" class="btn btn-soft" data-k="8">8</button>
                    <button type="button" class="btn btn-soft" data-k="9">9</button>
                    <button type="button" class="btn btn-soft" data-k="/">÷</button>
                    <button type="button" class="btn btn-soft" data-k="4">4</button>
                    <button type="button" class="btn btn-soft" data-k="5">5</button>
                    <button type="button" class="btn btn-soft" data-k="6">6</button>
                    <button type="button" class="btn btn-soft" data-k="*">×</button>
                    <button type="button" class="btn btn-soft" data-k="1">1</button>
                    <button type="button" class="btn btn-soft" data-k="2">2</button>
                    <button type="button" class="btn btn-soft" data-k="3">3</button>
                    <button type="button" class="btn btn-soft" data-k="-">−</button>
                    <button type="button" class="btn btn-soft" data-k="0">0</button>
                    <button type="button" class="btn btn-soft" data-k=".">.</button>
                    <button type="button" class="btn btn-soft" data-k="C">C</button>
                    <button type="button" class="btn btn-soft" data-k="+">+</button>
                    <button type="button" class="btn btn-brand" data-k="=" style="grid-column: span 4;">=</button>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-soft" data-bs-dismiss="modal">Cerrar</button>
                <button type="button" class="btn btn-brand" id="mpCalcInsert">Insertar</button>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script type="module">
(function () {
    const tbody   = document.getElementById('mpLines');
    const addBtn  = document.getElementById('mpAddRow');
    const optsHtml = {!! json_encode($accountOptions) !!};
    let rowIndex = 0;
    let dragging = null;
    let calcTarget = null;
    let calcExpr = '';
    const calcModalEl = document.getElementById('mpCalcModal');
    const calcModal   = (calcModalEl && window.bootstrap) ? new bootstrap.Modal(calcModalEl) : null;
    const calcDisplay = document.getElementById('mpCalcDisplay');

    function money(v) { return (Math.round((parseFloat(v) || 0) * 100) / 100); }

    function recalc() {
        let cargo = 0, abono = 0, count = 0;
        tbody.querySelectorAll('.mp-row').forEach(row => {
            const acc = row.querySelector('.mp-acc').value;
            const c = money(row.querySelector('.mp-cargo').value);
            const a = money(row.querySelector('.mp-abono').value);
            if (acc && (c > 0 || a > 0)) count++;
            cargo += c; abono += a;
        });
        const diff = Math.round((cargo - abono) * 100) / 100;
        document.getElementById('mpCount').textContent = count;
        document.getElementById('mpCargo').textContent = cargo.toFixed(2);
        document.getElementById('mpAbono').textContent = abono.toFixed(2);
        const diffEl = document.getElementById('mpDiff');
        diffEl.textContent = diff.toFixed(2);
        diffEl.classList.toggle('ok', diff === 0 && count >= 2);
        diffEl.classList.toggle('bad', diff !== 0);
    }

    // Re-index every row's input names so they POST as lines[i][...].
    function reindex() {
        rowIndex = 0;
        tbody.querySelectorAll('.mp-row').forEach(row => {
            const i = rowIndex++;
            row.querySelector('.mp-acc').setAttribute('name', `lines[${i}][account_id]`);
            row.querySelector('.mp-con').setAttribute('name', `lines[${i}][concepto]`);
            row.querySelector('.mp-cargo').setAttribute('name', `lines[${i}][cargo]`);
            row.querySelector('.mp-abono').setAttribute('name', `lines[${i}][abono]`);
        });
    }

    function initRow(row) {
        const sel = row.querySelector('.mp-acc');
        const preset = sel.getAttribute('data-account');
        const choices = new Choices(sel, { searchEnabled: true, itemSelectText: '', shouldSort: false, searchPlaceholderValue: 'Buscar cuenta…' });
        if (preset) choices.setChoiceByValue(String(preset));

        // Cargo and abono are mutually exclusive — entering one clears the other.
        const cargo = row.querySelector('.mp-cargo');
        const abono = row.querySelector('.mp-abono');
        cargo.addEventListener('input', () => { if (money(cargo.value) > 0) abono.value = ''; recalc(); });
        abono.addEventListener('input', () => { if (money(abono.value) > 0) cargo.value = ''; recalc(); });
        sel.addEventListener('change', recalc);

        // Drag handle: enable row dragging only while the handle is held.
        const handle = row.querySelector('.mp-handle');
        if (handle) {
            handle.addEventListener('mousedown', () => row.setAttribute('draggable', 'true'));
            handle.addEventListener('mouseup', () => row.removeAttribute('draggable'));
        }
        row.addEventListener('dragstart', () => { dragging = row; row.classList.add('mp-dragging'); });
        row.addEventListener('dragend', () => {
            dragging = null;
            row.classList.remove('mp-dragging');
            row.removeAttribute('draggable');
            reindex(); recalc();
        });

        // Calculator button on each amount field.
        row.querySelectorAll('.mp-calc').forEach(btn => {
            btn.addEventListener('click', () => openCalc(btn.closest('.input-group').querySelector('input')));
        });

        // Ajustar: make THIS partida the balancing one, so the póliza cuadres.
        row.querySelector('.mp-adj').addEventListener('click', () => {
            let otherCargo = 0, otherAbono = 0;
            tbody.querySelectorAll('.mp-row').forEach(r => {
                if (r === row) return;
                otherCargo += money(r.querySelector('.mp-cargo').value);
                otherAbono += money(r.querySelector('.mp-abono').value);
            });
            const diff = Math.round((otherCargo - otherAbono) * 100) / 100;
            if (diff > 0) { abono.value = diff.toFixed(2); cargo.value = ''; }
            else if (diff < 0) { cargo.value = Math.abs(diff).toFixed(2); abono.value = ''; }
            else { cargo.value = ''; abono.value = ''; }
            recalc();
        });

        row.querySelector('.mp-del').addEventListener('click', () => {
            if (tbody.querySelectorAll('.mp-row').length <= 1) return;
            row.remove(); reindex(); recalc();
        });
    }

    function addRow() {
        const tr = document.createElement('tr');
        tr.className = 'mp-row';
        tr.innerHTML =
            `<td class="mp-col-h"><span class="mp-handle" title="Arrastrar para reordenar"><i class="fa-solid fa-grip-vertical"></i></span></td>` +
            `<td class="mp-col-acc"><select class="form-select mp-acc" data-account="">${optsHtml}</select></td>` +
            `<td class="mp-col-con"><input type="text" class="form-control mp-con" maxlength="255"></td>` +
            `<td class="mp-col-amt num"><div class="input-group input-group-sm"><input type="number" step="0.01" min="0" class="form-control mp-cargo"><button type="button" class="btn btn-soft mp-calc" tabindex="-1" title="Calculadora"><i class="fa-solid fa-calculator"></i></button></div></td>` +
            `<td class="mp-col-amt num"><div class="input-group input-group-sm"><input type="number" step="0.01" min="0" class="form-control mp-abono"><button type="button" class="btn btn-soft mp-calc" tabindex="-1" title="Calculadora"><i class="fa-solid fa-calculator"></i></button></div></td>` +
            `<td class="mp-col-x"><button type="button" class="btn btn-soft btn-sm mp-adj" title="Ajustar diferencia en esta partida"><i class="fa-solid fa-scale-balanced"></i></button> <button type="button" class="btn btn-soft btn-sm mp-del" title="Quitar"><i class="fa-solid fa-xmark"></i></button></td>`;
        tbody.appendChild(tr);
        initRow(tr); reindex(); recalc();
    }

    // Row drag-and-drop ordering: move the dragged row under the cursor; the new
    // DOM order is what POSTs (reindex), so the server stores it as `orden`.
    tbody.addEventListener('dragover', (e) => {
        if (!dragging) return;
        e.preventDefault();
        const rows = [...tbody.querySelectorAll('.mp-row:not(.mp-dragging)')];
        const after = rows.find(r => {
            const box = r.getBoundingClientRect();
            return e.clientY < box.top + box.height / 2;
        });
        if (after) tbody.insertBefore(dragging, after);
        else tbody.appendChild(dragging);
    });

    // Calculator — inserts its result into whichever amount field opened it.
    function openCalc(target) {
        calcTarget = target;
        calcExpr = (money(target.value) > 0) ? String(money(target.value)) : '';
        renderCalc();
        if (calcModal) calcModal.show();
    }
    function renderCalc() {
        calcDisplay.value = calcExpr === '' ? '0' : calcExpr.replace(/\*/g, '×').replace(/\//g, '÷');
    }
    function calcValue() {
        if (calcExpr.trim() === '' || !/^[0-9+\-*/.() ]+$/.test(calcExpr)) return null;
        try {
            const v = Function('"use strict";return (' + calcExpr + ')')();
            return (typeof v === 'number' && isFinite(v)) ? v : null;
        } catch (e) { return null; }
    }
    function calcEquals() {
        const v = calcValue();
        calcExpr = (v === null) ? '' : String(Math.round(v * 100) / 100);
        renderCalc();
    }
    function insertCalc() {
        const v = calcValue();
        if (v !== null && calcTarget) {
            calcTarget.value = (Math.round(v * 100) / 100).toFixed(2);
            calcTarget.dispatchEvent(new Event('input', { bubbles: true }));
        }
        if (calcModal) calcModal.hide();
    }
    if (calcModalEl) {
        calcModalEl.querySelectorAll('.mp-calc-pad [data-k]').forEach(b => {
            b.addEventListener('click', () => {
                const k = b.getAttribute('data-k');
                if (k === 'C') { calcExpr = ''; renderCalc(); }
                else if (k === '=') calcEquals();
                else { calcExpr += k; renderCalc(); }
            });
        });
        document.getElementById('mpCalcInsert').addEventListener('click', insertCalc);

        // Focus the modal on open so keystrokes reach the handler, not a button.
        calcModalEl.addEventListener('shown.bs.modal', () => calcDisplay.focus());

        // Keyboard: digits and + - * / . type; Enter inserts & closes; = computes;
        // Backspace deletes; C clears; Esc closes.
        document.addEventListener('keydown', (e) => {
            if (!calcModalEl.classList.contains('show')) return;
            const k = e.key;
            if (/^[0-9]$/.test(k) || k === '+' || k === '-' || k === '*' || k === '/' || k === '.') {
                calcExpr += k; renderCalc(); e.preventDefault();
            } else if (k === 'Enter') {
                e.preventDefault(); insertCalc();
            } else if (k === '=') {
                e.preventDefault(); calcEquals();
            } else if (k === 'Backspace') {
                calcExpr = calcExpr.slice(0, -1); renderCalc(); e.preventDefault();
            } else if (k === 'Escape') {
                if (calcModal) calcModal.hide();
            } else if (k === 'c' || k === 'C') {
                calcExpr = ''; renderCalc(); e.preventDefault();
            }
        });
    }

    // Initialize the server-rendered rows.
    tbody.querySelectorAll('.mp-row').forEach(initRow);
    reindex(); recalc();
    addBtn.addEventListener('click', addRow);
})();
</script>
@endpush
