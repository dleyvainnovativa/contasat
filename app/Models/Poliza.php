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
        return $this->hasMany(PolizaLine::class)->orderBy('orden')->orderBy('id');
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
     * The póliza number: tipo SAT + the period's año/mes + the monthly consecutive,
     * zero-padded to 4, e.g. "Ig202612-0007". Built from the period (frozen) and
     * the consecutive (frozen), so it's stable even if the fecha is later edited.
     * Null until the póliza is numbered (a borrador has no consecutivo yet).
     */
    public function getNumeroPolizaAttribute(): ?string
    {
        if (! $this->tipo_sat || ! $this->consecutivo_mensual || ! $this->period) {
            return null;
        }

        return sprintf(
            '%s%04d%02d-%04d',
            $this->tipo_sat,
            $this->period->year,
            $this->period->month,
            $this->consecutivo_mensual,
        );
    }

    /**
     * The identifier for contabilidad electrónica (NumUnIdenPol). numero_poliza is
     * already unique per client (it carries the monthly consecutive), so it is used
     * directly; falls back to num_iden for rows that predate the scheme.
     */
    public function getNumIdenSatAttribute(): ?string
    {
        return $this->numero_poliza ?? $this->num_iden;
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

    /** Pólizas that count for the books: everything except drafts and cancelled. */
    public function scopePosted($query)
    {
        return $query->whereNotIn('estado', ['borrador', 'cancelada']);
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

    /** A guardada póliza (manual or auto) can be cancelled; a cancelled one can't. */
    public function canCancel(): bool
    {
        return $this->isGuardada();
    }

    /**
     * Any póliza that isn't cancelled is editable (manual and auto alike) — except
     * its tipo and identifiers, which the form locks. A cancelled póliza is closed.
     * Note: re-generating an auto póliza from its source overwrites manual edits.
     */
    public function isEditable(): bool
    {
        return ! $this->isCancelada();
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
