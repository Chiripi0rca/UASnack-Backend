<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// #86 (HU-14): hasta cuándo se guarda el pedido LISTO para el alumno (§6.2 y §8 E).
// Se sella una sola vez, al pasar a LISTO: listo_en + la ventana que le toca a ese alumno.
// Con eso el código de retiro deja de servir al vencer (CA-02), la entrega revisa la ventana (#120)
// y pedidos:expirar sabe cuáles ya no se recogieron (#116), sin volver a calcular nada.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pedidos', function (Blueprint $table) {
            $table->timestamp('vence_en')->nullable();

            // pedidos:expirar busca cada minuto los LISTO cuya ventana ya pasó
            $table->index(['estado', 'vence_en'], 'ix_pedidos_estado_vence');
        });

        // Los pedidos que ya estaban LISTO antes de esta migración no tienen vence_en: sin él no se
        // podrían entregar ni expirar. Se les da la ventana normal contada desde ahora.
        DB::table('pedidos')
            ->where('estado', 'LISTO')
            ->whereNull('vence_en')
            ->update(['vence_en' => now()->addMinutes((int) config('uasnack.minutos_para_recoger', 15))]);
    }

    public function down(): void
    {
        Schema::table('pedidos', function (Blueprint $table) {
            $table->dropIndex('ix_pedidos_estado_vence');
            $table->dropColumn('vence_en');
        });
    }
};
