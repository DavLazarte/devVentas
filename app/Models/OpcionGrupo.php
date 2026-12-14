<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OpcionGrupo extends Model
{
    protected $table = 'opciones_grupo';

    protected $fillable = [
        'grupo_id',
        'nombre',
        'precio_extra',
        'disponible',
        'orden',
    ];

    protected $casts = [
        'precio_extra' => 'decimal:2',
        'disponible'   => 'boolean',
        'orden'        => 'integer',
    ];

    public function grupo()
    {
        return $this->belongsTo(GrupoOpcion::class, 'grupo_id');
    }
}
