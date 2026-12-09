<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A persisted póliza. Provisión (accrual) and cobro (cash) for the same invoice
 * are two rows sharing invoice_id, distinguished by tipo.
 */
class Poliza extends Model
{
    protected $fillable = [
        'client_id',
        'period_id',
        'invoice_id',
        'tipo',
        'tipo_sat',
        'folio',
        'consecutivo_mensual',
        'consecutivo_global',
        'estado',
        'origen',
        'capturado_por',
        'reversa_de_id',
        'num_iden',
        'fecha',
        'fecha_original',
        'concepto',
        'origen_pago',
        'bank_movement_id',
        'payment_uuid',
        'total_cargo',
        'total_abono',
        'cuadra',
    ];

    protected function casts(): array
    {
        return [
            'fecha'               => 'date',
            'fecha_original'      => 'date',
            'folio'               => 'integer',
            'consecutivo_mensual' => 'integer',
            'consecutivo_global'  => 'integer',
            'total_cargo'         => 'decimal:2',
            'total_abono'         => 'decimal:2',
            'cuadra'              => 'boolean',
        ];
    }

    /** SAT póliza types: código => label. */
    public const TIPOS_SAT = [
        'Dr' => 'Diario',
        'Ig' => 'Ingreso',
        'Eg' => 'Egreso',
    ];

    /**
     * The SAT type (Dr/Ig/Eg) for an origen `tipo`. Provisión and provisión de
     * gasto (nómina included) are Diario; cobro is Ingreso; every pago/egreso is
     * Egreso. Unknown => null. Centralized here so the backfill and the póliza
     * generators agree.
     */
    public static function tipoSatFor(string $tipo): ?string
    {
        return match ($tipo) {
            'provision', 'provision_gasto', 'apertura' => 'Dr',
            'cobro'                        => 'Ig',
            'pago_gasto', 'egreso', 'pago' => 'Eg',
            default                        => null,
        };
    }

    /** The origen bucket for an auto-generated póliza's `tipo`. */
    public static function origenFor(string $tipo): ?string
    {
        return match ($tipo) {
            'provision', 'provision_gasto' => 'factura',
            'cobro', 'pago_gasto', 'egreso', 'pago' => 'conciliacion',
            'apertura' => 'apertura',
            default => null,
        };
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }
    public function period(): BelongsTo
    {
        return $this->belongsTo(Period::class);
    }
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
    public function lines(): HasMany
    {
        return $this->hasMany(PolizaLine::class);
    }

    public function capturadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'capturado_por');
    }

    /** The póliza this one reverses (null for an ordinary póliza). */
    public function reversaDe(): BelongsTo
    {
        return $this->belongsTo(Poliza::class, 'reversa_de_id');
    }

    /** Human label for the SAT type, e.g. 'Dr' => 'Diario'. */
    public function tipoSatLabel(): ?string
    {
        return $this->tipo_sat ? (self::TIPOS_SAT[$this->tipo_sat] ?? $this->tipo_sat) : null;
    }

    /**
     * The human-readable póliza number: tipo SAT + fecha (yyyymmdd), e.g.
     * "Ig20261202". Derived from the current date, so it follows a date edit.
     */
    public function getNumeroPolizaAttribute(): ?string
    {
        if (! $this->tipo_sat || ! $this->fecha) {
            return null;
        }

        return $this->tipo_sat . $this->fecha->format('Ymd');
    }

    /**
     * The unique identifier for contabilidad electrónica (NumUnIdenPol):
     * numero_poliza + the monthly consecutive, e.g. "Ig20261202-7". Unique per
     * client because the monthly consecutive is. Falls back to num_iden for rows
     * that predate the consecutive scheme.
     */
    public function getNumIdenSatAttribute(): ?string
    {
        if ($this->numero_poliza && $this->consecutivo_mensual) {
            return $this->numero_poliza . '-' . $this->consecutivo_mensual;
        }

        return $this->num_iden;
    }

    /** True when the date was changed after the póliza was first numbered. */
    public function fechaModificada(): bool
    {
        return $this->fecha_original
            && $this->fecha
            && $this->fecha->format('Y-m-d') !== $this->fecha_original->format('Y-m-d');
    }

    public function scopeManual($query)
    {
        return $query->where('origen', 'manual');
    }

    /** Pólizas that count for the books: everything except drafts. */
    public function scopePosted($query)
    {
        return $query->where('estado', '!=', 'borrador');
    }

    public function isManual(): bool
    {
        return $this->origen === 'manual';
    }

    public function isReversa(): bool
    {
        return $this->origen === 'reversa';
    }

    public function isBorrador(): bool
    {
        return $this->estado === 'borrador';
    }

    public function isGuardada(): bool
    {
        return $this->estado === 'guardada';
    }

    public function isCancelada(): bool
    {
        return $this->estado === 'cancelada';
    }

    /** A posted póliza that isn't itself a reversa can be reversed. */
    public function canReverse(): bool
    {
        return $this->isGuardada() && ! $this->isReversa();
    }

    /**
     * Manual pólizas are editable (draft or guardada) — except their tipo and
     * identifiers, which the form locks. Auto-generated pólizas (facturas,
     * conciliación, apertura) regenerate from their source and are corrected with
     * a reversa, not edited. A cancelled póliza is closed.
     */
    public function isEditable(): bool
    {
        return $this->isManual() && ! $this->isCancelada();
    }

    public function tipoLabel(): string
    {
        return match ($this->tipo) {
            'provision'       => 'Provisión',
            'cobro'           => 'Cobro',
            'egreso'          => 'Egreso',
            'pago'            => 'Pago',
            'provision_gasto' => 'Provisión de gasto',
            'pago_gasto'      => 'Pago de gasto',
            'manual'          => 'Manual',
            'reversa'         => 'Reversa',
            'apertura'        => 'Apertura',
            default           => $this->tipo,
        };
    }
}
