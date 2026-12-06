<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Servicio;
use App\Models\ServicioArticulo;
use App\Models\Persona;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ServicioController extends Controller
{
    private function getLocalId()
    {
        $user = Auth::user();
        if (!$user) return null;

        try {
            if ($user->local && isset($user->local->id)) {
                return $user->local->id;
            }
        } catch (\Exception $e) {
        }

        $persona = Persona::where('user_id', $user->id)->first();
        if ($persona) {
            return $persona->id_local;
        }

        return $user->id_local ?? $user->local_id ?? null;
    }

    public function getEmpleados()
    {
        $localId = $this->getLocalId();
        if (!$localId) return response()->json(['message' => 'Sin local activo'], 403);

        $empleados = Persona::where('id_local', $localId)
            ->whereIn('tipo_persona', ['empleado', 'instructor', 'staff'])
            ->orderBy('nombre')
            ->get();

        return response()->json(['empleados' => $empleados]);
    }

    public function storeEmpleado(Request $request)
    {
        $localId = $this->getLocalId();
        if (!$localId) return response()->json(['message' => 'Sin local activo'], 403);

        $validated = $request->validate([
            'nombre'   => 'required|string|max:255',
            'telefono' => 'nullable|string|max:50',
            'mail'     => 'nullable|email|max:100',
        ]);

        $empleado = Persona::create([
            'id_local'     => $localId,
            'nombre'       => $validated['nombre'],
            'telefono'     => $validated['telefono'] ?? '',
            'mail'         => $validated['mail'] ?? '',
            'tipo_persona' => 'empleado',
            'estado'       => 'Activo',
        ]);

        return response()->json([
            'message'  => 'Empleado creado exitosamente',
            'empleado' => $empleado,
        ], 201);
    }

    public function index(Request $request)
    {
        $user = Auth::user();
        $localId = $this->getLocalId();

        // Default to 'plan' if not specified, or allow filtering (todos/all for all)
        $tipoServicio = $request->query('tipo_servicio', 'plan');

        $with = ['empleados'];
        if (Schema::hasTable('servicio_articulos')) {
            $with[] = 'articulosIncluidos.articulo:idarticulo,nombre,stock,stock_decimal,tipo_venta,controla_stock,precio_costo';
        }
        $query = Servicio::with($with)->where('id_local', $localId);

        if ($tipoServicio !== 'todos' && $tipoServicio !== 'all') {
            $query->where('tipo_servicio', $tipoServicio);
        }

        if ($request->has('estado')) {
            if ($request->estado === 'activo') {
                $query->where('estado', 1);
            } elseif ($request->estado === 'inactivo') {
                $query->where('estado', 0);
            }
        }

        if ($request->has('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('nombre', 'like', "%{$search}%")
                    ->orWhere('descripcion', 'like', "%{$search}%");
            });
        }

        $servicios = $query->get();

        return response()->json(['servicios' => $servicios]);
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        $localId = $this->getLocalId();

        $validated = $request->validate([
            'nombre' => 'required|string|max:255',
            'descripcion' => 'nullable|string',
            'precio' => 'required|numeric|min:0',
            'tipo_servicio' => 'required|string|in:plan,clase,servicio_general',
            'duracion_dias' => 'nullable|integer|min:1',
            'creditos' => 'nullable|integer|min:1',
            'estado' => 'boolean',
            'duracion' => 'nullable|integer|min:1',
            'buffer_tiempo' => 'nullable|integer|min:0',
            'tipo_reserva' => 'nullable|string|in:sin_reserva,coordinacion,turno_fijo,cola_virtual',
            'es_reservable' => 'nullable|boolean',
            'mostrar_feed' => 'nullable|boolean',
            'imagen' => 'nullable|image|max:2048',
            'empleado_ids' => 'nullable',
        ]);

        $estado = $request->input('estado', true);
        
        $imagenPath = null;
        if ($request->hasFile('imagen')) {
            $imagenPath = $request->file('imagen')->store('servicios', 'public');
        }

        $servicio = Servicio::create([
            'id_local' => $localId,
            'nombre' => $validated['nombre'],
            'descripcion' => $validated['descripcion'] ?? null,
            'precio' => $validated['precio'],
            'tipo_servicio' => $validated['tipo_servicio'],
            'duracion_dias' => $validated['duracion_dias'] ?? null,
            'creditos' => $validated['creditos'] ?? null,
            'duracion' => $validated['duracion'] ?? 30,
            'buffer_tiempo' => $validated['buffer_tiempo'] ?? 0,
            'tipo_reserva' => $validated['tipo_reserva'] ?? 'sin_reserva',
            'es_reservable' => $validated['es_reservable'] ?? true,
            'mostrar_feed' => $validated['mostrar_feed'] ?? true,
            'imagen' => $imagenPath,
            'estado' => $estado,
        ]);

        if ($request->has('empleado_ids')) {
            $empleados = is_string($request->empleado_ids) ? json_decode($request->empleado_ids, true) : $request->empleado_ids;
            if (is_array($empleados)) {
                $servicio->empleados()->sync($empleados);
            }
        }

        if (Schema::hasTable('servicio_articulos') && $request->filled('producto_incluido_id')) {
            $artId = (int) $request->input('producto_incluido_id');
            $cant = max(0.001, (float) ($request->input('producto_incluido_cantidad') ?: 1));
            if ($artId > 0) {
                ServicioArticulo::create([
                    'idservicio' => $servicio->idservicio,
                    'idarticulo' => $artId,
                    'cantidad'   => $cant,
                ]);
            }
        }

        $loadRels = ['empleados'];
        if (Schema::hasTable('servicio_articulos')) {
            $loadRels[] = 'articulosIncluidos.articulo:idarticulo,nombre,stock,stock_decimal,tipo_venta,controla_stock,precio_costo';
        }
        $servicio->load($loadRels);

        return response()->json([
            'message' => 'Servicio creado exitosamente',
            'servicio' => $servicio
        ], 201);
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        $localId = $this->getLocalId();
        $servicio = Servicio::with('empleados')->where('id_local', $localId)->findOrFail($id);

        return response()->json(['servicio' => $servicio]);
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id)
    {
        $localId = $this->getLocalId();
        $servicio = Servicio::where('id_local', $localId)->findOrFail($id);

        $validated = $request->validate([
            'nombre' => 'sometimes|string|max:255',
            'descripcion' => 'nullable|string',
            'precio' => 'sometimes|numeric|min:0',
            'duracion_dias' => 'nullable|integer|min:1',
            'creditos' => 'nullable|integer|min:1',
            'estado' => 'sometimes|boolean',
            'duracion' => 'nullable|integer|min:1',
            'buffer_tiempo' => 'nullable|integer|min:0',
            'tipo_reserva' => 'nullable|string|in:sin_reserva,coordinacion,turno_fijo,cola_virtual',
            'es_reservable' => 'nullable|boolean',
            'mostrar_feed' => 'nullable|boolean',
            'imagen' => 'nullable|image|max:2048',
            'empleado_ids' => 'nullable',
        ]);

        if ($request->hasFile('imagen')) {
            if ($servicio->imagen) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete($servicio->imagen);
            }
            $validated['imagen'] = $request->file('imagen')->store('servicios', 'public');
        }

        $servicio->update($validated);

        if ($request->has('empleado_ids')) {
            $empleados = is_string($request->empleado_ids) ? json_decode($request->empleado_ids, true) : $request->empleado_ids;
            if (is_array($empleados)) {
                $servicio->empleados()->sync($empleados);
            }
        }

        if (Schema::hasTable('servicio_articulos') && $request->has('producto_incluido_id')) {
            ServicioArticulo::where('idservicio', $servicio->idservicio)->delete();
            $artId = (int) $request->input('producto_incluido_id');
            $cant = max(0.001, (float) ($request->input('producto_incluido_cantidad') ?: 1));
            if ($artId > 0) {
                ServicioArticulo::create([
                    'idservicio' => $servicio->idservicio,
                    'idarticulo' => $artId,
                    'cantidad'   => $cant,
                ]);
            }
        }

        $loadRels = ['empleados'];
        if (Schema::hasTable('servicio_articulos')) {
            $loadRels[] = 'articulosIncluidos.articulo:idarticulo,nombre,stock,stock_decimal,tipo_venta,controla_stock,precio_costo';
        }
        $servicio->load($loadRels);

        return response()->json([
            'message' => 'Servicio actualizado exitosamente',
            'servicio' => $servicio
        ]);
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        $localId = $this->getLocalId();
        $servicio = Servicio::where('id_local', $localId)->findOrFail($id);

        $servicio->delete();

        return response()->json([
            'message' => 'Servicio eliminado exitosamente'
        ]);
    }

    /**
     * GET /api/servicios/recursos
     * Lista los empleados del local con su token_staff para compartir el panel
     */
    public function getRecursos()
    {
        $localId = $this->getLocalId();

        $empleados = Persona::whereIn('tipo_persona', ['empleado', 'instructor', 'staff'])
            ->where('id_local', $localId)
            ->whereNotNull('token_staff')
            ->orderBy('nombre')
            ->get(['idpersona as id', 'nombre', 'tipo_persona as tipo', 'token_staff', 'telefono']);

        return response()->json(['recursos' => $empleados]);
    }
}
