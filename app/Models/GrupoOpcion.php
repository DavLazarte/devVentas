<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GrupoOpcion extends Model
{
    protected $table = 'grupos_opciones';

    protected $fillable = [
        'id_local',
        'nombre',
        'min_selecciones',
        'max_selecciones',
        'permite_repetir',
        'activo',
        'orden',
    ];

    protected $casts = [
        'min_selecciones' => 'integer',
        'max_selecciones' => 'integer',
        'permite_repetir' => 'boolean',
        'activo'          => 'boolean',
        'orden'           => 'integer',
    ];

    public function opciones()
    {
        return $this->hasMany(OpcionGrupo::class, 'grupo_id')
            ->orderBy('orden')
            ->orderBy('nombre');
    }

    public function opcionesDisponibles()
    {
        return $this->hasMany(OpcionGrupo::class, 'grupo_id')
            ->where('disponible', true)
            ->orderBy('orden')
            ->orderBy('nombre');
    }

    public function articulos()
    {
        return $this->belongsToMany(Articulo::class, 'articulo_grupo_opcion', 'grupo_id', 'idarticulo')
            ->withPivot(['min_override', 'max_override', 'orden'])
            ->withTimestamps();
    }
}
