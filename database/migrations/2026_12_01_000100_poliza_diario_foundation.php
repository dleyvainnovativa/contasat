<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pólizas de diario — foundation (Round A).
 *
 * Layers the formal SAT póliza type (Dr / Ig / Eg) on top of the existing origen
 * `tipo`, and adds the fields a manual-capture flow needs: a per-month folio,
 * a draft/saved/cancelled state, who captured it, where it came from, and a link
 * to the póliza this one reverses.
 *
 *   tipo_sat       Dr (Diario) | Ig (Ingreso) | Eg (Egreso)
 *   folio          consecutive per (client_id, tipo_sat, period_id) — shared by
 *                  auto-generated and manual pólizas so folios never collide
 *   estado         borrador | guardada | cancelada  (existing rows => guardada)
 *   origen         factura | conciliacion | edc | manual
 *   capturado_por  user who captured a manual póliza (null = system-generated)
 *   reversa_de_id  the póliza this one reverses (set by the cancel flow, Round C)
 *
 * It also widens `polizas.tipo` from an enum to a string. The column was declared
 * enum('provision','cobro','egreso','pago') but the app already writes
 * 'provision_gasto' / 'pago_gasto'; under MySQL strict mode those are invalid
 * enum members (they only survive because local dev runs on SQLite, where the
 * enum is stored as unconstrained TEXT). The conversion is MySQL-only; on SQLite
 * there is nothing to change.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Widen `tipo` enum -> VARCHAR on MySQL. SQLite already stores it as TEXT.
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE polizas MODIFY tipo VARCHAR(30) NOT NULL');
        }

        Schema::table('polizas', function (Blueprint $table) {
            $table->char('tipo_sat', 2)->nullable()->after('tipo');
            $table->unsignedInteger('folio')->nullable()->after('tipo_sat');
            $table->string('estado', 12)->default('guardada')->after('folio');
            $table->string('origen', 20)->nullable()->after('estado');

            // Who captured a manual póliza (system-generated ones stay null).
            $table->foreignId('capturado_por')->nullable()->after('origen')
                ->constrained('users')->nullOnDelete();

            // Link to the póliza this one reverses. Plain column + index (no DB
            // FK): a self-referential foreign key added to an existing table
            // forces a full SQLite rebuild on local dev, and this pointer is not
            // exercised until the cancel/reversa flow in Round C.
            $table->unsignedBigInteger('reversa_de_id')->nullable()->after('capturado_por');
            $table->index('reversa_de_id');

            // Folio assignment and the Dr/Ig/Eg filter both scan on this scope.
            $table->index(['client_id', 'tipo_sat', 'period_id'], 'polizas_folio_scope_idx');
        });
    }

    public function down(): void
    {
        Schema::table('polizas', function (Blueprint $table) {
            $table->dropForeign(['capturado_por']);
            $table->dropIndex('polizas_folio_scope_idx');
            $table->dropIndex(['reversa_de_id']);
            $table->dropColumn([
                'tipo_sat', 'folio', 'estado', 'origen', 'capturado_por', 'reversa_de_id',
            ]);
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE polizas MODIFY tipo ENUM('provision','cobro','egreso','pago') NOT NULL");
        }
    }
};
