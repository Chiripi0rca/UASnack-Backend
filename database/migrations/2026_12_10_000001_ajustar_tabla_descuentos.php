<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// #137 (HU-20): la tabla descuentos ya existía desde el esqueleto (§7.6). Para usarla de verdad le falta:
//   - saber cuándo se creó y cuándo se cambió cada promoción (el panel lo muestra y el corte lo explica);
//   - un índice para la consulta que corre en cada pedido y en cada lista de franjas:
//     "los descuentos activos de esta tienda" (CatalogoService::calcularTotal, CapacidadService).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('descuentos', function (Blueprint $table) {
            $table->timestamp('creado_en')->nullable()->useCurrent();
            $table->timestamp('actualizado_en')->nullable();

            $table->index(['id_tienda', 'activo'], 'ix_descuentos_tienda_activo');
        });
    }

    public function down(): void
    {
        Schema::table('descuentos', function (Blueprint $table) {
            $table->dropIndex('ix_descuentos_tienda_activo');
            $table->dropColumn(['creado_en', 'actualizado_en']);
        });
    }
};
