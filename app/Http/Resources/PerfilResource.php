<?php

namespace App\Http\Resources;

use App\Services\ReputacionService;
use Illuminate\Http\Request;

class PerfilResource extends UsuarioResource
{
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'facultad' => [
                'id' => $this->facultad->id,
                'nombre' => $this->facultad->nombre,
                'clave' => $this->facultad->clave,
            ],
            // #117 (HU-17): faltas del semestre, sin las que ya caducaron
            'faltas' => app(ReputacionService::class)->faltasActivas($this->resource)->count(),
        ];
    }
}
