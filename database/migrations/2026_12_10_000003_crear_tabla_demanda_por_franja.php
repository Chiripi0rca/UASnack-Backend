<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// #143 (HU-29, T-90): la curva de demanda de cada tienda, un renglón por día de la semana y franja.
// La llena cada noche "demanda:agregar" con las últimas 4 semanas; el panel solo la lee.
//   pedidos_promedio            → pedidos que se recogieron en esa franja (promedio por día)
//   minutos_cocina_promedio     → demanda atendida: minutos de cocina vendidos en esa franja
//   minutos_rechazados_promedio → demanda rechazada: minutos que se perdieron por franja llena (§7.5)
//   semanas                     → cuántas semanas de historia hay; con menos de 4 no se sugiere nada
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('demanda_por_franja', function (Blueprint $table) {
            $table->id();
            $table->foreignId('id_tienda')->constrained('tiendas')->cascadeOnDelete();
            $table->unsignedTinyInteger('dia_semana'); // 0 = domingo … 6 = sábado
            $table->time('franja');                    // hora de pared de Mazatlán, como capacidad_franjas
            $table->decimal('pedidos_promedio', 8, 2)->default(0);
            $table->decimal('minutos_cocina_promedio', 8, 2)->default(0);
            $table->decimal('minutos_rechazados_promedio', 8, 2)->default(0);
            $table->unsignedTinyInteger('semanas')->default(0);
            $table->timestamp('actualizado_en')->nullable();

            $table->unique(['id_tienda', 'dia_semana', 'franja'], 'uq_demanda_tienda_dia_franja');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('demanda_por_franja');
    }
};
