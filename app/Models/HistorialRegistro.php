<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HistorialRegistro extends Model
{
    protected $table = 'historial_registros';

    protected $fillable = [
        'id_local',
        'ficha_id',
        'idpersona',
        'pedido_id',
        'id_empleado',
        'fecha',
        'titulo',
        'detalle',
        'items_usados',
        'mano_obra',
        'total_estimado',
        'estado',
        'proximo_control',
        'proximo_km',
        'token_publico',
    ];

    protected $casts = [
        'fecha'           => 'date:Y-m-d',
        'proximo_control' => 'date:Y-m-d',
        'proximo_km'      => 'integer',
        'items_usados'    => 'array',
        'mano_obra'       => 'decimal:2',
        'total_estimado'  => 'decimal:2',
    ];

    public function ficha()
    {
        return $this->belongsTo(FichaCliente::class, 'ficha_id');
    }

    public function empleado()
    {
        return $this->belongsTo(Persona::class, 'id_empleado', 'idpersona');
    }
}
