<?php

namespace Tests\Fakes;

use App\Services\Notificaciones\AlmacenNotificaciones;
use Illuminate\Support\Collection;

// #83: el almacén de avisos sin Mongo, para las pruebas. Guarda todo en arreglos.
class AlmacenNotificacionesEnMemoria extends AlmacenNotificaciones
{
    /** @var array<string, array{id_usuario:int, plataforma:string}> */
    public array $tokens = [];

    public array $avisos = [];

    public function guardarToken(int $idUsuario, string $token, string $plataforma): void
    {
        $this->tokens[$token] = ['id_usuario' => $idUsuario, 'plataforma' => $plataforma];
    }

    public function tokensDe(int $idUsuario): array
    {
        return array_keys(array_filter($this->tokens, fn ($t) => $t['id_usuario'] === $idUsuario));
    }

    public function quitarToken(string $token): void
    {
        unset($this->tokens[$token]);
    }

    public function registrar(int $idUsuario, array $aviso): void
    {
        $this->avisos[] = ['id_usuario' => $idUsuario] + $aviso;
    }

    public function bitacora(int $idUsuario): Collection
    {
        return collect($this->avisos)->where('id_usuario', $idUsuario)->values();
    }
}
