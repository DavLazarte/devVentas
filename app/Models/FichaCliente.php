<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FichaCliente extends Model
{
    protected $table = 'fichas_cliente';

    protected $fillable = [
        'id_local',
        'idpersona',
        'tipo',
        'titulo',
        'identificador',
        'datos_extra',
        'estado',
    ];

    protected $casts = [
        'datos_extra' => 'array',
    ];

    public function cliente()
    {
        return $this->belongsTo(Persona::class, 'idpersona', 'idpersona');
    }

    public function registros()
    {
        return $this->hasMany(HistorialRegistro::class, 'ficha_id')
            ->orderByDesc('fecha')
            ->orderByDesc('id');
    }
}
