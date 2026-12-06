<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ServicioArticulo extends Model
{
    use HasFactory;

    protected $table = 'servicio_articulos';

    protected $fillable = [
        'idservicio',
        'idarticulo',
        'cantidad',
    ];

    protected $casts = [
        'cantidad' => 'decimal:3',
    ];

    public function servicio()
    {
        return $this->belongsTo(Servicio::class, 'idservicio', 'idservicio');
    }

    public function articulo()
    {
        return $this->belongsTo(Articulo::class, 'idarticulo', 'idarticulo');
    }
}
