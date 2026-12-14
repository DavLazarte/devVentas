<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FichaCliente;
use App\Models\HistorialRegistro;
use App\Models\Local;
use App\Models\Persona;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class FichaClienteController extends Controller
{
    private function getLocal(): ?Local
    {
        $user = Auth::user();
        if (!$user) return null;
        return Local::where('id_user', $user->id)->first();
    }

    /**
     * GET /api/clientes-pos/{idpersona}/fichas
     */
    public function index($idpersona)
    {
        if (!Schema::hasTable('fichas_cliente')) {
            return response()->json(['fichas' => []]);
        }

        $local = $this->getLocal();
        if (!$local) {
            return response()->json(['message' => 'No tenés un local asignado.'], 403);
        }

        Persona::where('id_local', $local->id)->findOrFail($idpersona);

        $fichas = FichaCliente::with('registros')
            ->where('id_local', $local->id)
            ->where('idpersona', $idpersona)
            ->orderByDesc('id')
            ->get()
            ->map(fn($f) => $this->formatFicha($f));

        return response()->json(['fichas' => $fichas]);
    }

    /**
     * POST /api/clientes-pos/{idpersona}/fichas
     */
    public function store(Request $request, $idpersona)
    {
        $local = $this->getLocal();
        if (!$local) {
            return response()->json(['message' => 'No tenés un local asignado.'], 403);
        }

        $persona = Persona::where('id_local', $local->id)->findOrFail($idpersona);

        $request->validate([
            'tipo'          => 'required|in:paciente,vehiculo,equipo,mascota,general',
            'titulo'        => 'required|string|max:150',
            'identificador' => 'nullable|string|max:80',
            'datos_extra'   => 'nullable|array',
        ]);

        $ficha = FichaCliente::create([
            'id_local'      => $local->id,
            'idpersona'     => $persona->idpersona,
            'tipo'          => $request->tipo,
            'titulo'        => trim($request->titulo),
            'identificador' => $request->identificador ? trim($request->identificador) : null,
            'datos_extra'   => $request->datos_extra ?: null,
            'estado'        => 'activo',
        ]);

        $ficha->load('registros');

        return response()->json([
            'message' => 'Ficha creada correctamente',
            'ficha'   => $this->formatFicha($ficha),
        ], 201);
    }

    /**
     * PUT /api/fichas/{id}
     */
    public function update(Request $request, $id)
    {
        $local = $this->getLocal();
        if (!$local) {
            return response()->json(['message' => 'No tenés un local asignado.'], 403);
        }

        $ficha = FichaCliente::where('id_local', $local->id)->findOrFail($id);

        $request->validate([
            'tipo'          => 'sometimes|in:paciente,vehiculo,equipo,mascota,general',
            'titulo'        => 'sometimes|required|string|max:150',
            'identificador' => 'nullable|string|max:80',
            'datos_extra'   => 'nullable|array',
        ]);

        $ficha->update([
            'tipo'          => $request->has('tipo') ? $request->tipo : $ficha->tipo,
            'titulo'        => $request->has('titulo') ? trim($request->titulo) : $ficha->titulo,
            'identificador' => $request->has('identificador') ? ($request->identificador ? trim($request->identificador) : null) : $ficha->identificador,
            'datos_extra'   => $request->has('datos_extra') ? ($request->datos_extra ?: null) : $ficha->datos_extra,
        ]);

        $ficha->load('registros');

        return response()->json([
            'message' => 'Ficha actualizada',
            'ficha'   => $this->formatFicha($ficha),
        ]);
    }

    /**
     * DELETE /api/fichas/{id}
     */
    public function destroy($id)
    {
        $local = $this->getLocal();
        if (!$local) {
            return response()->json(['message' => 'No tenés un local asignado.'], 403);
        }

        $ficha = FichaCliente::where('id_local', $local->id)->findOrFail($id);

        DB::beginTransaction();
        try {
            HistorialRegistro::where('ficha_id', $ficha->id)->delete();
            $ficha->delete();
            DB::commit();

            return response()->json(['message' => 'Ficha eliminada']);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['message' => 'Error al eliminar ficha', 'error' => $e->getMessage()], 500);
        }
    }

    /**
     * POST /api/fichas/{id}/registros
     */
    public function storeRegistro(Request $request, $fichaId)
    {
        $local = $this->getLocal();
        if (!$local) {
            return response()->json(['message' => 'No tenés un local asignado.'], 403);
        }

        $ficha = FichaCliente::where('id_local', $local->id)->findOrFail($fichaId);

        $request->validate([
            'fecha'                  => 'nullable|date',
            'titulo'                 => 'required|string|max:160',
            'detalle'                => 'nullable|string|max:5000',
            'estado'                 => 'nullable|in:registrado,recibido,presupuestado,en_reparacion,listo,entregado',
            'proximo_control'        => 'nullable|date',
            'proximo_km'             => 'nullable|integer|min:0',
            'pedido_id'              => 'nullable|integer',
            'id_empleado'            => 'nullable|integer',
            'mano_obra'              => 'nullable|numeric|min:0',
            'items_usados'           => 'nullable|array',
            'items_usados.*.nombre'  => 'required_with:items_usados|string|max:160',
            'items_usados.*.cantidad'=> 'required_with:items_usados|numeric|min:0.001',
            'items_usados.*.precio_unitario' => 'required_with:items_usados|numeric|min:0',
        ]);

        $itemsUsados = [];
        $subtotalItems = 0.0;
        if (is_array($request->items_usados)) {
            foreach ($request->items_usados as $it) {
                $qty = (float) ($it['cantidad'] ?? 1);
                $price = (float) ($it['precio_unitario'] ?? 0);
                $sub = round($qty * $price, 2);
                $subtotalItems += $sub;
                $itemsUsados[] = [
                    'idarticulo'      => !empty($it['idarticulo']) ? (string) $it['idarticulo'] : null,
                    'nombre'          => trim((string) $it['nombre']),
                    'cantidad'        => $qty,
                    'precio_unitario' => $price,
                    'subtotal'        => $sub,
                ];
            }
        }
        $manoObra = (float) ($request->mano_obra ?? 0);
        $totalEstimado = round($manoObra + $subtotalItems, 2);

        $attrs = [
            'id_local'        => $local->id,
            'ficha_id'        => $ficha->id,
            'idpersona'       => $ficha->idpersona,
            'pedido_id'       => $request->pedido_id ?: null,
            'id_empleado'     => $request->id_empleado ?: null,
            'fecha'           => $request->fecha ?: Carbon::today('America/Argentina/Buenos_Aires')->toDateString(),
            'titulo'          => trim($request->titulo),
            'detalle'         => $request->detalle ? trim($request->detalle) : null,
            'estado'          => $request->estado ?: 'registrado',
            'proximo_control' => $request->proximo_control ?: null,
            'proximo_km'      => $request->proximo_km !== null && $request->proximo_km !== '' ? (int) $request->proximo_km : null,
            'token_publico'   => Str::random(32),
        ];
        if (Schema::hasColumn('historial_registros', 'items_usados')) {
            $attrs['items_usados'] = !empty($itemsUsados) ? $itemsUsados : null;
            $attrs['mano_obra'] = $manoObra;
            $attrs['total_estimado'] = $totalEstimado;
        }

        $registro = HistorialRegistro::create($attrs);

        return response()->json([
            'message'  => 'Registro guardado en el historial',
            'registro' => $this->formatRegistro($registro),
        ], 201);
    }

    /**
     * PATCH /api/historial-registros/{id}
     */
    public function updateRegistro(Request $request, $id)
    {
        $local = $this->getLocal();
        if (!$local) {
            return response()->json(['message' => 'No tenés un local asignado.'], 403);
        }

        $registro = HistorialRegistro::where('id_local', $local->id)->findOrFail($id);

        $request->validate([
            'titulo'                 => 'sometimes|required|string|max:160',
            'detalle'                => 'nullable|string|max:5000',
            'estado'                 => 'nullable|in:registrado,recibido,presupuestado,en_reparacion,listo,entregado',
            'proximo_control'        => 'nullable|date',
            'proximo_km'             => 'nullable|integer|min:0',
            'mano_obra'              => 'nullable|numeric|min:0',
            'items_usados'           => 'nullable|array',
            'items_usados.*.nombre'  => 'required_with:items_usados|string|max:160',
            'items_usados.*.cantidad'=> 'required_with:items_usados|numeric|min:0.001',
            'items_usados.*.precio_unitario' => 'required_with:items_usados|numeric|min:0',
        ]);

        $updateData = [
            'titulo'          => $request->has('titulo') ? trim($request->titulo) : $registro->titulo,
            'detalle'         => $request->has('detalle') ? ($request->detalle ? trim($request->detalle) : null) : $registro->detalle,
            'estado'          => $request->has('estado') ? $request->estado : $registro->estado,
            'proximo_control' => $request->has('proximo_control') ? ($request->proximo_control ?: null) : $registro->proximo_control,
            'proximo_km'      => $request->has('proximo_km') ? ($request->proximo_km !== null && $request->proximo_km !== '' ? (int) $request->proximo_km : null) : $registro->proximo_km,
        ];

        if (Schema::hasColumn('historial_registros', 'items_usados') && ($request->has('items_usados') || $request->has('mano_obra'))) {
            $itemsUsados = is_array($registro->items_usados) ? $registro->items_usados : [];
            if ($request->has('items_usados')) {
                $itemsUsados = [];
                if (is_array($request->items_usados)) {
                    foreach ($request->items_usados as $it) {
                        $qty = (float) ($it['cantidad'] ?? 1);
                        $price = (float) ($it['precio_unitario'] ?? 0);
                        $itemsUsados[] = [
                            'idarticulo'      => !empty($it['idarticulo']) ? (string) $it['idarticulo'] : null,
                            'nombre'          => trim((string) $it['nombre']),
                            'cantidad'        => $qty,
                            'precio_unitario' => $price,
                            'subtotal'        => round($qty * $price, 2),
                        ];
                    }
                }
            }
            $manoObra = $request->has('mano_obra') ? (float) ($request->mano_obra ?? 0) : (float) ($registro->mano_obra ?? 0);
            $subtotalItems = collect($itemsUsados)->sum(fn($i) => (float) ($i['subtotal'] ?? 0));

            $updateData['items_usados'] = !empty($itemsUsados) ? $itemsUsados : null;
            $updateData['mano_obra'] = $manoObra;
            $updateData['total_estimado'] = round($manoObra + $subtotalItems, 2);
        }

        $registro->update($updateData);

        return response()->json([
            'message'  => 'Registro actualizado',
            'registro' => $this->formatRegistro($registro),
        ]);
    }

    /**
     * DELETE /api/historial-registros/{id}
     */
    public function destroyRegistro($id)
    {
        $local = $this->getLocal();
        if (!$local) {
            return response()->json(['message' => 'No tenés un local asignado.'], 403);
        }

        $registro = HistorialRegistro::where('id_local', $local->id)->findOrFail($id);
        $registro->delete();

        return response()->json(['message' => 'Registro eliminado']);
    }

    /**
     * GET /api/presupuestos/{token}/pdf
     * Genera el PDF formal de un presupuesto / orden de trabajo usando DomPDF.
     */
    public function presupuestoPdf($token)
    {
        $registro = HistorialRegistro::with(['ficha.cliente'])
            ->where('token_publico', $token)
            ->firstOrFail();

        $ficha = $registro->ficha;
        $cliente = $ficha?->cliente;
        $local = Local::find($registro->id_local);

        $items = is_array($registro->items_usados) ? $registro->items_usados : [];
        $manoObra = (float) ($registro->mano_obra ?? 0);
        $total = (float) ($registro->total_estimado ?? 0);
        if ($total <= 0 && ($manoObra > 0 || count($items) > 0)) {
            $sumItems = collect($items)->sum(fn($it) => (float) ($it['subtotal'] ?? ((float) ($it['cantidad'] ?? 1) * (float) ($it['precio_unitario'] ?? 0))));
            $total = round($manoObra + $sumItems, 2);
        }

        $fechaFmt = $registro->fecha
            ? Carbon::parse($registro->fecha)->format('d/m/Y')
            : Carbon::today('America/Argentina/Buenos_Aires')->format('d/m/Y');

        $proximoControlFmt = $registro->proximo_control
            ? Carbon::parse($registro->proximo_control)->format('d/m/Y')
            : null;

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('pdf.presupuesto', [
            'registro'          => $registro,
            'ficha'             => $ficha,
            'cliente'           => $cliente,
            'local'             => $local,
            'items'             => $items,
            'manoObra'          => $manoObra,
            'total'             => $total,
            'fechaFmt'          => $fechaFmt,
            'proximoControlFmt' => $proximoControlFmt,
        ])->setPaper('a4', 'portrait');

        $filename = 'presupuesto-' . str_pad($registro->id, 5, '0', STR_PAD_LEFT) . '.pdf';

        return $pdf->stream($filename);
    }

    private function formatFicha(FichaCliente $f): array
    {
        return [
            'id'            => $f->id,
            'idpersona'     => $f->idpersona,
            'tipo'          => $f->tipo,
            'titulo'        => $f->titulo,
            'identificador' => $f->identificador,
            'datos_extra'   => $f->datos_extra ?: (object) [],
            'estado'        => $f->estado,
            'created_at'    => $f->created_at?->toISOString(),
            'registros'     => ($f->registros ?? collect())->map(fn($r) => $this->formatRegistro($r))->values()->toArray(),
        ];
    }

    private function formatRegistro(HistorialRegistro $r): array
    {
        return [
            'id'              => $r->id,
            'ficha_id'        => $r->ficha_id,
            'fecha'           => $r->fecha ? substr((string) $r->fecha, 0, 10) : null,
            'titulo'          => $r->titulo,
            'detalle'         => $r->detalle,
            'items_usados'    => is_array($r->items_usados) ? $r->items_usados : [],
            'mano_obra'       => (float) ($r->mano_obra ?? 0),
            'total_estimado'  => (float) ($r->total_estimado ?? 0),
            'estado'          => $r->estado,
            'proximo_control' => $r->proximo_control ? substr((string) $r->proximo_control, 0, 10) : null,
            'proximo_km'      => $r->proximo_km,
            'token_publico'   => $r->token_publico,
            'created_at'      => $r->created_at?->toISOString(),
        ];
    }
}
