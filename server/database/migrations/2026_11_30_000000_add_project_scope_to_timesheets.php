<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('timesheets', function (Blueprint $table) {
            // Hoja de un solo proyecto: nace cuando un aprobador devuelve un proyecto de una hoja y el resto sigue su curso. Cubre los mismos
            // días que la hoja de la que salió, pero solo las líneas de ese proyecto.
            $table->foreignId('project_id')->nullable()->after('period_end')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('timesheets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('project_id');
        });
    }
};
