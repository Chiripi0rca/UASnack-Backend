<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// #133 (HU-19): calificación de 1 a 5 estrellas de un pedido ya entregado (§5.1).
// Un pedido se califica una sola vez (CA-03): id_pedido es único.
// id_tienda va repetido aquí para sacar el promedio de una tienda sin pasar por pedidos.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calificaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('id_pedido')->unique('uq_calificaciones_pedido')->constrained('pedidos');
            $table->foreignId('id_usuario')->constrained('usuarios');
            $table->foreignId('id_tienda')->constrained('tiendas');
            $table->unsignedTinyInteger('estrellas'); // 1 a 5
            $table->string('comentario', 500)->nullable();
            $table->timestamp('creado_en')->useCurrent();

            // promedio y últimas calificaciones de la tienda
            $table->index(['id_tienda', 'creado_en'], 'ix_calificaciones_tienda');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calificaciones');
    }
};
