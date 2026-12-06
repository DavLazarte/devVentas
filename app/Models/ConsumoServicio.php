<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ConsumoServicio extends Model
{
    use HasFactory;

    protected $table = 'consumos_servicio';

    protected $fillable = [
        'id_local',
        'pedido_id',
        'idservicio',
        'idarticulo',
        'cantidad',
        'costo_unitario',
    ];

    protected $casts = [
        'cantidad' => 'decimal:3',
        'costo_unitario' => 'decimal:2',
    ];

    public function articulo()
    {
        return $this->belongsTo(Articulo::class, 'idarticulo', 'idarticulo');
    }

    public function servicio()
    {
        return $this->belongsTo(Servicio::class, 'idservicio', 'idservicio');
    }

    public function pedido()
    {
        return $this->belongsTo(Pedido::class, 'pedido_id');
    }
}
