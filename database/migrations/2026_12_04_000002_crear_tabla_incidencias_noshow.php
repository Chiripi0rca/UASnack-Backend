<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// #117 (HU-17): una falta por cada pedido LISTO que el alumno no recogió (§8, capa 2).
// La consecuencia se guarda en el renglón al registrarla: si después cambian las reglas,
// las faltas viejas conservan la que se les aplicó (HU-32, CA-02: nunca retroactivo).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('incidencias_noshow', function (Blueprint $table) {
            $table->id();
            $table->foreignId('id_usuario')->constrained('usuarios');
            $table->foreignId('id_pedido')->constrained('pedidos');
            $table->string('tipo')->default('no_recogido');
            // advertencia | ventana_reducida | bloqueo_temporal | bloqueo_periodo
            $table->string('penalizacion_aplicada');
            // hasta cuándo no puede pedir; null si la falta no bloquea
            $table->timestamp('bloqueado_hasta')->nullable();
            // se borra una falta por cada N pedidos recogidos (§8); no se elimina el renglón
            $table->timestamp('caducada_en')->nullable();
            $table->timestamp('fecha')->useCurrent();

            // un pedido no recogido es una sola falta, aunque el comando corra dos veces
            $table->unique('id_pedido', 'uq_incidencias_pedido');
            $table->index(['id_usuario', 'fecha'], 'ix_incidencias_usuario_fecha');
        });

        Schema::table('usuarios', function (Blueprint $table) {
            // pedidos recogidos desde la última falta o la última caducidad (§8: −1 falta cada 10)
            $table->unsignedSmallInteger('entregas_para_caducar')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('usuarios', function (Blueprint $table) {
            $table->dropColumn('entregas_para_caducar');
        });
        Schema::dropIfExists('incidencias_noshow');
    }
};
