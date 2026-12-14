<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Articulo;
use App\Models\GrupoOpcion;
use App\Models\Local;
use App\Models\OpcionGrupo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class GrupoOpcionController extends Controller
{
    private function getLocal(): ?Local
    {
        $user = Auth::user();
        if (!$user) return null;
        return Local::where('id_user', $user->id)->first();
    }

    /**
     * GET /api/grupos-opciones
     */
    public function index()
    {
        if (!Schema::hasTable('grupos_opciones')) {
            return response()->json(['grupos' => []]);
        }

        $local = $this->getLocal();
        if (!$local) {
            return response()->json(['message' => 'No tenés un local asignado.'], 403);
        }

        $grupos = GrupoOpcion::with('opciones')
            ->where('id_local', $local->id)
            ->orderBy('orden')
            ->orderBy('nombre')
            ->get()
            ->map(fn($g) => $this->formatGrupo($g));

        return response()->json(['grupos' => $grupos]);
    }

    /**
     * POST /api/grupos-opciones
     */
    public function store(Request $request)
    {
        $local = $this->getLocal();
        if (!$local) {
            return response()->json(['message' => 'No tenés un local asignado.'], 403);
        }

        $request->validate([
            'nombre'                  => 'required|string|max:120',
            'min_selecciones'         => 'nullable|integer|min:0|max:99',
            'max_selecciones'         => 'nullable|integer|min:1|max:99',
            'permite_repetir'         => 'nullable|boolean',
            'activo'                  => 'nullable|boolean',
            'opciones'                => 'nullable|array',
            'opciones.*.nombre'       => 'required_with:opciones|string|max:120',
            'opciones.*.precio_extra' => 'nullable|numeric|min:0',
            'opciones.*.disponible'   => 'nullable|boolean',
        ]);

        $min = (int) ($request->min_selecciones ?? 0);
        $max = max($min, (int) ($request->max_selecciones ?? 1));

        DB::beginTransaction();
        try {
            $grupo = GrupoOpcion::create([
                'id_local'        => $local->id,
                'nombre'          => trim($request->nombre),
                'min_selecciones' => $min,
                'max_selecciones' => $max,
                'permite_repetir' => $request->boolean('permite_repetir', false),
                'activo'          => $request->boolean('activo', true),
                'orden'           => (int) ($request->orden ?? 0),
            ]);

            if (is_array($request->opciones)) {
                foreach ($request->opciones as $idx => $op) {
                    $nombre = trim((string) ($op['nombre'] ?? ''));
                    if ($nombre === '') continue;
                    OpcionGrupo::create([
                        'grupo_id'     => $grupo->id,
                        'nombre'       => $nombre,
                        'precio_extra' => (float) ($op['precio_extra'] ?? 0),
                        'disponible'   => isset($op['disponible']) ? (bool) $op['disponible'] : true,
                        'orden'        => $idx,
                    ]);
                }
            }

            DB::commit();
            $grupo->load('opciones');

            return response()->json([
                'message' => 'Grupo de opciones creado',
                'grupo'   => $this->formatGrupo($grupo),
            ], 201);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['message' => 'Error al crear grupo', 'error' => $e->getMessage()], 500);
        }
    }

    /**
     * PUT /api/grupos-opciones/{id}
     */
    public function update(Request $request, $id)
    {
        $local = $this->getLocal();
        if (!$local) {
            return response()->json(['message' => 'No tenés un local asignado.'], 403);
        }

        $grupo = GrupoOpcion::where('id_local', $local->id)->findOrFail($id);

        $request->validate([
            'nombre'                  => 'sometimes|required|string|max:120',
            'min_selecciones'         => 'nullable|integer|min:0|max:99',
            'max_selecciones'         => 'nullable|integer|min:1|max:99',
            'permite_repetir'         => 'nullable|boolean',
            'activo'                  => 'nullable|boolean',
            'opciones'                => 'nullable|array',
            'opciones.*.id'           => 'nullable|integer',
            'opciones.*.nombre'       => 'required_with:opciones|string|max:120',
            'opciones.*.precio_extra' => 'nullable|numeric|min:0',
            'opciones.*.disponible'   => 'nullable|boolean',
        ]);

        DB::beginTransaction();
        try {
            $min = $request->has('min_selecciones') ? (int) $request->min_selecciones : $grupo->min_selecciones;
            $max = $request->has('max_selecciones') ? (int) $request->max_selecciones : $grupo->max_selecciones;
            $max = max($min, max(1, $max));

            $grupo->update([
                'nombre'          => $request->has('nombre') ? trim($request->nombre) : $grupo->nombre,
                'min_selecciones' => $min,
                'max_selecciones' => $max,
                'permite_repetir' => $request->has('permite_repetir') ? $request->boolean('permite_repetir') : $grupo->permite_repetir,
                'activo'          => $request->has('activo') ? $request->boolean('activo') : $grupo->activo,
            ]);

            if ($request->has('opciones') && is_array($request->opciones)) {
                $keepIds = [];
                foreach ($request->opciones as $idx => $op) {
                    $nombre = trim((string) ($op['nombre'] ?? ''));
                    if ($nombre === '') continue;

                    if (!empty($op['id'])) {
                        $existing = OpcionGrupo::where('grupo_id', $grupo->id)->find($op['id']);
                        if ($existing) {
                            $existing->update([
                                'nombre'       => $nombre,
                                'precio_extra' => (float) ($op['precio_extra'] ?? 0),
                                'disponible'   => isset($op['disponible']) ? (bool) $op['disponible'] : $existing->disponible,
                                'orden'        => $idx,
                            ]);
                            $keepIds[] = $existing->id;
                            continue;
                        }
                    }

                    $created = OpcionGrupo::create([
                        'grupo_id'     => $grupo->id,
                        'nombre'       => $nombre,
                        'precio_extra' => (float) ($op['precio_extra'] ?? 0),
                        'disponible'   => isset($op['disponible']) ? (bool) $op['disponible'] : true,
                        'orden'        => $idx,
                    ]);
                    $keepIds[] = $created->id;
                }

                OpcionGrupo::where('grupo_id', $grupo->id)
                    ->whereNotIn('id', $keepIds)
                    ->delete();
            }

            DB::commit();
            $grupo->load('opciones');

            return response()->json([
                'message' => 'Grupo actualizado',
                'grupo'   => $this->formatGrupo($grupo),
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['message' => 'Error al actualizar grupo', 'error' => $e->getMessage()], 500);
        }
    }

    /**
     * DELETE /api/grupos-opciones/{id}
     */
    public function destroy($id)
    {
        $local = $this->getLocal();
        if (!$local) {
            return response()->json(['message' => 'No tenés un local asignado.'], 403);
        }

        $grupo = GrupoOpcion::where('id_local', $local->id)->findOrFail($id);

        DB::beginTransaction();
        try {
            DB::table('articulo_grupo_opcion')->where('grupo_id', $grupo->id)->delete();
            OpcionGrupo::where('grupo_id', $grupo->id)->delete();
            $grupo->delete();
            DB::commit();

            return response()->json(['message' => 'Grupo eliminado']);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['message' => 'Error al eliminar grupo', 'error' => $e->getMessage()], 500);
        }
    }

    /**
     * PATCH /api/opciones-grupo/{id}/disponible
     * Apagado/encendido rápido de un sabor u opción (ej. "Sin stock de Pistacho").
     */
    public function toggleOpcionDisponible(Request $request, $id)
    {
        $local = $this->getLocal();
        if (!$local) {
            return response()->json(['message' => 'No tenés un local asignado.'], 403);
        }

        $opcion = OpcionGrupo::with('grupo')->findOrFail($id);
        if (!$opcion->grupo || (int) $opcion->grupo->id_local !== (int) $local->id) {
            return response()->json(['message' => 'No autorizado'], 403);
        }

        $opcion->disponible = $request->has('disponible')
            ? $request->boolean('disponible')
            : !$opcion->disponible;
        $opcion->save();

        return response()->json([
            'message'    => $opcion->disponible ? 'Opción disponible' : 'Opción marcada sin stock',
            'disponible' => $opcion->disponible,
            'id'         => $opcion->id,
        ]);
    }

    /**
     * PUT /api/articulos/{id}/grupos-opciones
     * Vincula uno o más grupos de opciones a un producto (con max_override / min_override opcionales).
     */
    public function syncArticuloGrupos(Request $request, $articuloId)
    {
        $local = $this->getLocal();
        if (!$local) {
            return response()->json(['message' => 'No tenés un local asignado.'], 403);
        }

        $articulo = Articulo::where('id_local', $local->id)->findOrFail($articuloId);

        $request->validate([
            'grupos'                => 'present|array',
            'grupos.*.grupo_id'     => 'required|integer',
            'grupos.*.min_override' => 'nullable|integer|min:0|max:99',
            'grupos.*.max_override' => 'nullable|integer|min:1|max:99',
        ]);

        $validIds = GrupoOpcion::where('id_local', $local->id)
            ->pluck('id')
            ->all();

        $syncData = [];
        foreach ($request->grupos as $idx => $item) {
            $gid = (int) $item['grupo_id'];
            if (!in_array($gid, $validIds, true)) continue;
            $syncData[$gid] = [
                'min_override' => isset($item['min_override']) && $item['min_override'] !== '' ? (int) $item['min_override'] : null,
                'max_override' => isset($item['max_override']) && $item['max_override'] !== '' ? (int) $item['max_override'] : null,
                'orden'        => $idx,
            ];
        }

        $articulo->gruposOpciones()->sync($syncData);

        return response()->json([
            'message' => 'Opciones vinculadas al producto',
        ]);
    }

    private function formatGrupo(GrupoOpcion $g): array
    {
        return [
            'id'              => $g->id,
            'nombre'          => $g->nombre,
            'min_selecciones' => (int) $g->min_selecciones,
            'max_selecciones' => (int) $g->max_selecciones,
            'permite_repetir' => (bool) $g->permite_repetir,
            'activo'          => (bool) $g->activo,
            'orden'           => (int) $g->orden,
            'opciones'        => $g->opciones->map(fn($o) => [
                'id'           => $o->id,
                'nombre'       => $o->nombre,
                'precio_extra' => (float) $o->precio_extra,
                'disponible'   => (bool) $o->disponible,
                'orden'        => (int) $o->orden,
            ])->values()->toArray(),
        ];
    }
}
