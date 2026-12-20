<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// #123 (HU-27, T-69): el corte de caja de cada tienda y cada día (§9.6).
// Lo llena el comando nocturno cortes:consolidar; GET /tienda/corte (#124) lo lee.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cortes_caja', function (Blueprint $table) {
            $table->id();
            $table->foreignId('id_tienda')->constrained('tiendas');

            // Día del corte en hora de Mazatlán (no UTC)
            $table->date('fecha');

            // Cobros hechos ese día (pagos que pasaron, aunque después se devolvieran)
            $table->decimal('total_vendido', 10, 2)->default(0);
            $table->unsignedInteger('pedidos_entregados')->default(0);
            $table->unsignedInteger('pedidos_no_recogidos')->default(0);
            // Devoluciones confirmadas ese día
            $table->decimal('monto_reembolsado', 10, 2)->default(0);

            // Cuándo lo consolidó la tarea nocturna
            $table->timestamp('cerrado_en')->nullable();

            // Un solo corte por tienda y día: volver a correr el comando lo actualiza, no lo duplica
            $table->unique(['id_tienda', 'fecha'], 'uq_cortes_tienda_fecha');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cortes_caja');
    }
};
