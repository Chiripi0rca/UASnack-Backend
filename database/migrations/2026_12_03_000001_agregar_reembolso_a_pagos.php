<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// #73 (HU-10): datos del reembolso en pagos. El renglón no se borra ni se duplica (§5.1):
// un reembolso solo llena estas columnas y cambia pagos.estado a "reembolsado".
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pagos', function (Blueprint $table) {
            // Id del reembolso en Stripe (re_…). Se guarda al pedirlo: si ya tiene uno, no se pide otro.
            $table->string('id_reembolso')->nullable();

            // Cuándo Stripe confirmó que devolvió el dinero.
            $table->timestamp('reembolsado_en')->nullable();

            $table->unique('id_reembolso', 'uq_pagos_id_reembolso');
        });
    }

    public function down(): void
    {
        Schema::table('pagos', function (Blueprint $table) {
            $table->dropUnique('uq_pagos_id_reembolso');
            $table->dropColumn(['id_reembolso', 'reembolsado_en']);
        });
    }
};
