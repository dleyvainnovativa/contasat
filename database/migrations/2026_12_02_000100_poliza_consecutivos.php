<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pólizas de diario — Round D numbering.
 *
 * Replaces the per-(cliente, tipo, mes) `folio` with two immutable consecutives,
 * assigned at save and never changed:
 *
 *   consecutivo_mensual  per cliente + periodo (mes) — resets each month
 *   consecutivo_global   per cliente, de por vida   — never resets
 *
 * The human número de póliza (tipo SAT + fecha, e.g. "Ig20261202") and the SAT
 * NumUnIdenPol ("Ig20261202-7") are derived in the model from these + the date,
 * so they follow a date edit. `folio` stays as a dormant column (not dropped) for
 * history; new pólizas no longer set it.
 *
 *   fecha_original  the date at creation, so an edited date can be flagged.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('polizas', function (Blueprint $table) {
            $table->unsignedInteger('consecutivo_mensual')->nullable()->after('folio');
            $table->unsignedInteger('consecutivo_global')->nullable()->after('consecutivo_mensual');
            $table->date('fecha_original')->nullable()->after('fecha');

            $table->index(['client_id', 'consecutivo_global'], 'polizas_cons_global_idx');
            $table->index(['client_id', 'period_id', 'consecutivo_mensual'], 'polizas_cons_mensual_idx');
        });
    }

    public function down(): void
    {
        Schema::table('polizas', function (Blueprint $table) {
            $table->dropIndex('polizas_cons_global_idx');
            $table->dropIndex('polizas_cons_mensual_idx');
            $table->dropColumn(['consecutivo_mensual', 'consecutivo_global', 'fecha_original']);
        });
    }
};
