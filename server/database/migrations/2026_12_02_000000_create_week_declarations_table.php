<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Un consultor avisa que en una semana no trabajó (o no hay horas que facturar): la web deja de reclamarle esa semana.
        // No es una hoja: no pasa por aprobación, ni por facturas, ni por reportes de horas.
        Schema::create('week_declarations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('week_ending');
            $table->string('kind', 20)->default('no_work');
            $table->timestamps();
            $table->unique(['user_id', 'week_ending']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('week_declarations');
    }
};
