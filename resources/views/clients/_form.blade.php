{{-- Shared client form fields. Included by create + edit.
     Organized into sections: Identidad fiscal y legal · Ubicación y contacto ·
     Configuraciones generales. Tipo de sociedad is enabled only for personas morales. --}}
@csrf
@php
    $sectionHead = 'font-size:12px; font-weight:650; text-transform:uppercase; letter-spacing:.05em; color:var(--text-muted,#6b7280); padding-bottom:.4rem; border-bottom:1px solid var(--border); margin-top:.5rem;';
    $esMoral = old('regimen_fiscal', $client->regimen_fiscal) === 'moral';
@endphp
<div class="row g-3">

    {{-- ───── Identidad fiscal y legal ───── --}}
    <div class="col-12"><div style="{{ $sectionHead }}">Identidad fiscal y legal</div></div>

    <div class="col-md-8">
        <label class="form-label">Razón social <span style="color:var(--danger)">*</span></label>
        <input type="text" name="razon_social" class="form-control" value="{{ old('razon_social', $client->razon_social) }}" required>
    </div>
    <div class="col-md-4">
        <label class="form-label">RFC <span style="color:var(--danger)">*</span></label>
        <input type="text" name="rfc" class="form-control data text-uppercase" value="{{ old('rfc', $client->rfc) }}" maxlength="13" required>
    </div>

    <div class="col-md-8">
        <label class="form-label">Nombre comercial</label>
        <input type="text" name="nombre_comercial" class="form-control" value="{{ old('nombre_comercial', $client->nombre_comercial) }}">
        <div class="form-hint">Opcional. Se muestra en lugar de la razón social cuando existe.</div>
    </div>
    <div class="col-md-4">
        <label class="form-label">Tipo persona</label>
        <select name="regimen_fiscal" class="form-select" id="cf-tipo-persona">
            <option value="moral" @selected(old('regimen_fiscal', $client->regimen_fiscal) === 'moral')>Persona moral</option>
            <option value="fisica" @selected(old('regimen_fiscal', $client->regimen_fiscal) === 'fisica')>Persona física</option>
        </select>
    </div>

    <div class="col-md-4">
        <label class="form-label">Tipo de sociedad</label>
        <input type="text" name="tipo_sociedad" id="cf-tipo-sociedad" class="form-control"
            value="{{ old('tipo_sociedad', $client->tipo_sociedad) }}"
            placeholder="S.A. de C.V., S. de R.L. …" @disabled(! $esMoral)>
        <div class="form-hint" id="cf-tipo-sociedad-hint">Solo para persona moral.</div>
    </div>
    <div class="col-md-4">
        <label class="form-label">Régimen fiscal</label>
        <input type="text" name="regimen_sat" class="form-control"
            value="{{ old('regimen_sat', $client->regimen_sat) }}"
            placeholder="601 - General de Ley Personas Morales">
    </div>
    <div class="col-md-4">
        <label class="form-label">Registro patronal</label>
        <input type="text" name="registro_patronal" class="form-control data"
            value="{{ old('registro_patronal', $client->registro_patronal) }}">
        <div class="form-hint">Opcional (IMSS).</div>
    </div>

    {{-- ───── Ubicación y contacto ───── --}}
    <div class="col-12"><div style="{{ $sectionHead }}">Ubicación y contacto</div></div>

    <div class="col-md-6">
        <label class="form-label">Nombre de vialidad</label>
        <input type="text" name="nombre_vialidad" class="form-control" value="{{ old('nombre_vialidad', $client->nombre_vialidad) }}">
    </div>
    <div class="col-md-3">
        <label class="form-label">Núm. exterior</label>
        <input type="text" name="num_ext" class="form-control data" value="{{ old('num_ext', $client->num_ext) }}">
    </div>
    <div class="col-md-3">
        <label class="form-label">Núm. interior</label>
        <input type="text" name="num_int" class="form-control data" value="{{ old('num_int', $client->num_int) }}">
    </div>

    <div class="col-md-5">
        <label class="form-label">Colonia</label>
        <input type="text" name="nombre_colonia" class="form-control" value="{{ old('nombre_colonia', $client->nombre_colonia) }}">
    </div>
    <div class="col-md-3">
        <label class="form-label">Código postal</label>
        <input type="text" name="codigo_postal" class="form-control data" value="{{ old('codigo_postal', $client->codigo_postal) }}" maxlength="5">
    </div>
    <div class="col-md-4">
        <label class="form-label">Municipio / Alcaldía</label>
        <input type="text" name="municipio" class="form-control" value="{{ old('municipio', $client->municipio) }}">
    </div>

    <div class="col-md-4">
        <label class="form-label">Entidad federativa</label>
        <input type="text" name="entidad_federativa" class="form-control" value="{{ old('entidad_federativa', $client->entidad_federativa) }}">
    </div>
    <div class="col-md-4">
        <label class="form-label">Teléfono</label>
        <input type="text" name="telefono" class="form-control" value="{{ old('telefono', $client->telefono) }}">
    </div>
    <div class="col-md-4">
        <label class="form-label">Correo electrónico</label>
        <input type="email" name="email" class="form-control" value="{{ old('email', $client->email) }}">
    </div>

    {{-- ───── Configuraciones generales ───── --}}
    <div class="col-12"><div style="{{ $sectionHead }}">Configuraciones generales</div></div>

    {{-- Certificados SAT: sube el .cer (se calcula el vencimiento) o captura la fecha. --}}
    <div class="col-md-6">
        <label class="form-label">Firma electrónica (e.firma) — vencimiento</label>
        <input type="date" name="efirma_expira" class="form-control data"
            value="{{ old('efirma_expira', $client->efirma_expira?->format('Y-m-d')) }}">
        <input type="file" name="efirma_cer" accept=".cer" class="form-control mt-2">
        <div class="form-hint">
            Sube el .cer para calcular la fecha automáticamente, o captúrala a mano.
            @if($client->efirma_serial)<br>Serie: <span class="data">{{ $client->efirma_serial }}</span>@endif
        </div>
    </div>
    <div class="col-md-6">
        <label class="form-label">Sello digital (CSD) — vencimiento</label>
        <input type="date" name="csd_expira" class="form-control data"
            value="{{ old('csd_expira', $client->csd_expira?->format('Y-m-d')) }}">
        <input type="file" name="csd_cer" accept=".cer" class="form-control mt-2">
        <div class="form-hint">
            Sube el .cer para calcular la fecha automáticamente, o captúrala a mano.
            @if($client->csd_serial)<br>Serie: <span class="data">{{ $client->csd_serial }}</span>@endif
        </div>
    </div>

    <div class="col-md-4">
        <label class="form-label">Inicio de operaciones</label>
        <input type="month" name="inicio_operaciones" class="form-control data"
            max="{{ now()->format('Y-m') }}"
            value="{{ old('inicio_operaciones', $client->inicio_operaciones?->format('Y-m')) }}">
        <div class="form-hint">Mes y año en que el cliente inició operaciones. No puede ser un periodo futuro.</div>
    </div>

    <div class="col-12">
        <label class="form-label">Notas</label>
        <textarea name="notas" class="form-control" rows="3">{{ old('notas', $client->notas) }}</textarea>
    </div>

    <div class="col-12">
        <div class="form-check">
            <input type="checkbox" class="form-check-input" name="activo" id="activo" value="1" @checked(old('activo', $client->activo ?? true))>
            <label class="form-check-label" for="activo">Cliente activo</label>
        </div>
    </div>
</div>

@push('scripts')
<script>
(function () {
    // Tipo de sociedad is editable only for persona moral.
    const persona  = document.getElementById('cf-tipo-persona');
    const sociedad = document.getElementById('cf-tipo-sociedad');
    const hint     = document.getElementById('cf-tipo-sociedad-hint');
    if (!persona || !sociedad) return;

    function sync() {
        const moral = persona.value === 'moral';
        sociedad.disabled = !moral;
        if (!moral) sociedad.value = '';
        sociedad.style.opacity = moral ? '' : '.55';
        if (hint) hint.textContent = moral ? 'Tipo de sociedad mercantil.' : 'Solo para persona moral.';
    }
    persona.addEventListener('change', sync);
    sync();
})();
</script>
@endpush
