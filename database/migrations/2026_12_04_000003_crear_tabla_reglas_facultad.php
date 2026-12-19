<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// #126 (HU-32): reglas de cada facultad (§16.3: configuración por facultad, no global).
// Las edita el administrador (#127). Una facultad sin renglón usa los valores de config/uasnack.php.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reglas_facultad', function (Blueprint $table) {
            $table->id();
            $table->foreignId('id_facultad')->constrained('facultades');

            // Ventana para recoger un pedido LISTO (§8 E) y la reducida de la escalera
            $table->unsignedSmallInteger('ventana_recogida_min')->default(15);
            $table->unsignedSmallInteger('ventana_reducida_min')->default(10);

            // Escalera de penalización (§8, capa 2): con cuántas faltas empieza cada consecuencia
            $table->unsignedSmallInteger('faltas_ventana_reducida')->default(2);
            $table->unsignedSmallInteger('faltas_bloqueo')->default(3);
            $table->unsignedSmallInteger('dias_bloqueo')->default(7);
            $table->unsignedSmallInteger('faltas_bloqueo_periodo')->default(4);
            $table->unsignedSmallInteger('pedidos_para_caducar')->default(10);

            // Valores por omisión para las tiendas nuevas de la facultad (T-77)
            $table->time('horario_apertura')->default('07:00');
            $table->time('horario_cierre')->default('19:00');
            $table->unsignedSmallInteger('duracion_franja_min')->default(10);

            $table->foreignId('actualizado_por')->nullable()->constrained('usuarios');
            $table->timestamp('actualizado_en')->nullable();

            $table->unique('id_facultad', 'uq_reglas_facultad');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reglas_facultad');
    }
};
