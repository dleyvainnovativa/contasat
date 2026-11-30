<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Extra fiscal + address fields for the client register form.
 *
 * Note: the existing `regimen_fiscal` enum already holds the person type
 * (fisica/moral) and is relabelled "Tipo persona" in the UI. `regimen_sat` is
 * the new field for the actual SAT fiscal regime. `tipo_sociedad` applies only
 * to personas morales.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            // Identidad fiscal y legal
            $table->string('tipo_sociedad', 150)->nullable()->after('regimen_fiscal');
            $table->string('regimen_sat', 150)->nullable()->after('tipo_sociedad');
            $table->string('registro_patronal', 50)->nullable()->after('regimen_sat');

            // Ubicación y contacto
            $table->string('nombre_vialidad', 255)->nullable()->after('codigo_postal');
            $table->string('num_ext', 30)->nullable()->after('nombre_vialidad');
            $table->string('num_int', 30)->nullable()->after('num_ext');
            $table->string('nombre_colonia', 255)->nullable()->after('num_int');
            $table->string('municipio', 255)->nullable()->after('nombre_colonia');
            $table->string('entidad_federativa', 255)->nullable()->after('municipio');
        });
    }

    public function down(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->dropColumn([
                'tipo_sociedad', 'regimen_sat', 'registro_patronal',
                'nombre_vialidad', 'num_ext', 'num_int', 'nombre_colonia',
                'municipio', 'entidad_federativa',
            ]);
        });
    }
};
