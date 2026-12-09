<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds an explicit display order to póliza lines so the partidas can be
 * reordered (drag & drop) in the capture/edit form and render in that order
 * everywhere (pantalla, PDF, XML).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('poliza_lines', function (Blueprint $table) {
            $table->unsignedInteger('orden')->default(0)->after('poliza_id');
            $table->index(['poliza_id', 'orden']);
        });
    }

    public function down(): void
    {
        Schema::table('poliza_lines', function (Blueprint $table) {
            $table->dropIndex(['poliza_id', 'orden']);
            $table->dropColumn('orden');
        });
    }
};
