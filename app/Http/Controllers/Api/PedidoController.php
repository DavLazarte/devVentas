<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Articulo;
use App\Models\ArticuloVariante;
use App\Models\DetalleVenta;
use App\Models\DetallePedido;
use App\Models\Ingreso;
use App\Models\Local;
use App\Models\Pedido;
use App\Models\Persona;
use App\Models\Venta;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PedidoController extends Controller
{
    private function getLocal(): ?Local
    {
        $user = Auth::user();
        if (!$user) return null;
        return Local::where('id_user', $user->id)->first();
    }

    /**
     * GET /api/pedidos
     * Lista pedidos del local con filtros de estado
     */
    public function index(Request $request)
    {
        $local = $this->getLocal();
        if (!$local) {
            return response()->json(['message' => 'No tenés un local asignado.'], 403);
        }

        $query = Pedido::with(['detalles.producto', 'detalles.variantesArticulos', 'cliente'])
            ->where('id_local', $local->id)
            ->where(function ($q) {
                $q->where('tipo_pedido', '!=', 'servicio')
                  ->orWhereNull('tipo_pedido');
            })
            ->whereDoesntHave('detalles', function ($qd) {
                $qd->whereNotNull('idservicio');
            });

        if ($request->has('estado') && $request->estado !== 'todos') {
            $query->where('estado', $request->estado);
        }

        $entrega = $request->query('entrega', 'todos');
        $hoy     = Carbon::today('America/Argentina/Buenos_Aires')->toDateString();
        $manana  = Carbon::today('America/Argentina/Buenos_Aires')->addDay()->toDateString();

        if ($entrega === 'hoy') {
            $query->whereDate('fecha_servicio', $hoy);
        } elseif ($entrega === 'manana') {
            $query->whereDate('fecha_servicio', $manana);
        } elseif ($entrega === 'atrasados') {
            $query->whereNotNull('fecha_servicio')
                ->whereDate('fecha_servicio', '<', $hoy)
                ->whereIn('estado', ['pendiente', 'en_proceso']);
        } elseif ($entrega === 'con_fecha') {
            $query->whereNotNull('fecha_servicio');
        }

        if ($request->has('search') && $request->search) {
            $s = $request->search;
            $query->where(function ($q) use ($s) {
                $q->where('nombre_cliente', 'like', "%{$s}%")
                  ->orWhere('telefono', 'like', "%{$s}%")
                  ->orWhere('id', 'like', "%{$s}%");
            });
        }

        if (in_array($entrega, ['hoy', 'manana', 'atrasados', 'con_fecha'], true)) {
            $query->orderBy('fecha_servicio', 'asc')
                ->orderByRaw('CASE WHEN hora_inicio IS NULL THEN 1 ELSE 0 END, hora_inicio ASC')
                ->orderByDesc('created_at');
        } else {
            $query->orderByDesc('created_at');
        }

        $perPage = $request->input('per_page', 10);
        $paginator = $query->paginate($perPage);

        $pedidos = collect($paginator->items())->map(fn($p) => $this->formatPedido($p));

        return response()->json([
            'orders' => $pedidos,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
            ]
        ]);
    }

    /**
     * GET /api/pedidos/counts
     * Devuelve el total de pedidos agrupados por estado en UNA sola query.
     * Mucho más eficiente que hacer 4 requests separados desde el frontend.
     */
    public function counts()
    {
        $local = $this->getLocal();
        if (!$local) {
            return response()->json([
                'todos' => 0, 'pendiente' => 0, 'en_proceso' => 0, 'entregado' => 0, 'cancelado' => 0,
                'entrega' => ['hoy' => 0, 'manana' => 0, 'atrasados' => 0],
            ]);
        }

        $baseScope = function ($q) {
            $q->where(function ($sub) {
                $sub->where('tipo_pedido', '!=', 'servicio')
                    ->orWhereNull('tipo_pedido');
            })->whereDoesntHave('detalles', function ($qd) {
                $qd->whereNotNull('idservicio');
            });
        };

        $rows = Pedido::where('id_local', $local->id)
            ->tap($baseScope)
            ->selectRaw('estado, COUNT(*) as total')
            ->groupBy('estado')
            ->pluck('total', 'estado');

        $hoy    = Carbon::today('America/Argentina/Buenos_Aires')->toDateString();
        $manana = Carbon::today('America/Argentina/Buenos_Aires')->addDay()->toDateString();

        $entregaCounts = Pedido::where('id_local', $local->id)
            ->tap($baseScope)
            ->whereIn('estado', ['pendiente', 'en_proceso'])
            ->whereNotNull('fecha_servicio')
            ->selectRaw(
                "SUM(CASE WHEN DATE(fecha_servicio) = ? THEN 1 ELSE 0 END) as hoy, " .
                "SUM(CASE WHEN DATE(fecha_servicio) = ? THEN 1 ELSE 0 END) as manana, " .
                "SUM(CASE WHEN DATE(fecha_servicio) < ? THEN 1 ELSE 0 END) as atrasados",
                [$hoy, $manana, $hoy]
            )
            ->first();

        $total = $rows->sum();

        return response()->json([
            'todos'      => (int) $total,
            'pendiente'  => (int) $rows->get('pendiente', 0),
            'en_proceso' => (int) $rows->get('en_proceso', 0),
            'entregado'  => (int) $rows->get('entregado', 0),
            'cancelado'  => (int) $rows->get('cancelado', 0),
            'entrega'    => [
                'hoy'       => (int) ($entregaCounts->hoy ?? 0),
                'manana'    => (int) ($entregaCounts->manana ?? 0),
                'atrasados' => (int) ($entregaCounts->atrasados ?? 0),
            ],
        ]);
    }

    /**
     * GET /api/pedidos/hoja-ruta?fecha=YYYY-MM-DD&incluir_entregados=0
     * Consolidado de mercadería a preparar/cargar y listado de entregas para una fecha.
     */
    public function hojaRuta(Request $request)
    {
        $local = $this->getLocal();
        if (!$local) {
            return response()->json(['message' => 'No tenés un local asignado.'], 403);
        }

        $fecha = $request->query('fecha') ?: Carbon::today('America/Argentina/Buenos_Aires')->toDateString();
        $incluirEntregados = $request->boolean('incluir_entregados', false);

        $estados = $incluirEntregados
            ? ['pendiente', 'en_proceso', 'entregado']
            : ['pendiente', 'en_proceso'];

        $pedidos = Pedido::with(['detalles.producto', 'detalles.variantesArticulos', 'cliente'])
            ->where('id_local', $local->id)
            ->where(function ($q) {
                $q->where('tipo_pedido', '!=', 'servicio')
                  ->orWhereNull('tipo_pedido');
            })
            ->whereDoesntHave('detalles', function ($qd) {
                $qd->whereNotNull('idservicio');
            })
            ->whereIn('estado', $estados)
            ->whereDate('fecha_servicio', $fecha)
            ->orderByRaw('CASE WHEN hora_inicio IS NULL THEN 1 ELSE 0 END, hora_inicio ASC')
            ->orderBy('id', 'asc')
            ->get();

        $consolidadoMap = [];
        $totalVentas = 0.0;
        $totalSenas = 0.0;
        $totalACobrar = 0.0;

        foreach ($pedidos as $p) {
            $t = (float) $p->total;
            $sena = isset($p->sena_monto) ? (float) $p->sena_monto : 0.0;
            $restante = max(0, round($t - $sena, 2));

            $totalVentas += $t;
            $totalSenas += $sena;
            if ($p->estado !== 'entregado') {
                $totalACobrar += $restante;
            }

            foreach ($p->detalles as $d) {
                $variantName = $d->descripcion_variante
                    ?? $d->variantesArticulos?->descripcion_variante
                    ?? '';
                $key = ($d->idarticulo ?? '0') . '-' . ($d->id_variante ?? '0');
                $qty = $d->cantidad_decimal !== null ? (float) $d->cantidad_decimal : (float) $d->cantidad;
                $prodName = ($d->producto?->nombre ?? 'Producto eliminado') . ($variantName ? ' - ' . $variantName : '');

                if (!isset($consolidadoMap[$key])) {
                    $consolidadoMap[$key] = [
                        'key'                  => $key,
                        'productId'            => (string) $d->idarticulo,
                        'productName'          => $prodName,
                        'totalCantidad'        => 0.0,
                        'unidad'               => $d->producto?->unidad_medida ?? 'u',
                        'precios_por_cantidad' => $d->variantesArticulos?->precios_por_cantidad ?? $d->producto?->precios_por_cantidad ?? [],
                    ];
                }
                $consolidadoMap[$key]['totalCantidad'] = round($consolidadoMap[$key]['totalCantidad'] + $qty, 3);
            }
        }

        $consolidado = collect($consolidadoMap)
            ->sortByDesc('totalCantidad')
            ->values()
            ->all();

        return response()->json([
            'fecha'       => $fecha,
            'resumen'     => [
                'cantidadPedidos' => $pedidos->count(),
                'totalVentas'     => round($totalVentas, 2),
                'totalSenas'      => round($totalSenas, 2),
                'totalACobrar'    => round($totalACobrar, 2),
            ],
            'consolidado' => $consolidado,
            'pedidos'     => $pedidos->map(fn($p) => $this->formatPedido($p))->values()->all(),
        ]);
    }

    /**
     * POST /api/pedidos
     */
    public function store(Request $request)
    {
        $local = $this->getLocal();
        if (!$local) {
            return response()->json(['message' => 'No tenés un local asignado.'], 403);
        }

        $request->validate([
            'customerName'       => 'required|string|max:255',
            'customerPhone'      => 'nullable|string',
            'clienteId'          => 'nullable|integer',
            'crearCliente'       => 'nullable|boolean',
            'direccion'          => 'nullable|string|max:255',
            'items'              => 'required|array|min:1',
            'items.*.productId'  => 'required',
            'items.*.varianteId' => 'nullable',
            'items.*.quantity'   => 'required|numeric|min:0.001',
            'items.*.price'      => 'required|numeric|min:0',
            'total'              => 'required|numeric|min:0',
            'fechaRetiro'        => 'nullable|date',
            'horaRetiro'         => 'nullable|date_format:H:i',
            'notasEntrega'       => 'nullable|string|max:500',
            'senaMonto'          => 'nullable|numeric|min:0',
            'senaMetodo'         => 'nullable|in:efectivo,transferencia',
        ]);

        // ── Pre-fetch en bulk para evitar N+1 ────────────────────────────
        $productIds  = collect($request->items)->pluck('productId')->unique()->values();
        $varianteIds = collect($request->items)
            ->filter(fn($i) => !empty($i['varianteId']))
            ->pluck('varianteId')->unique()->values();

        $articulos = Articulo::whereIn('idarticulo', $productIds)->get()->keyBy('idarticulo');
        $variantes = $varianteIds->isNotEmpty()
            ? ArticuloVariante::whereIn('id_variante', $varianteIds)->get()->keyBy('id_variante')
            : collect();

        DB::beginTransaction();
        try {
            $clienteId = null;
            $telefonoFinal = trim((string) ($request->customerPhone ?? ''));
            $direccionFinal = $request->direccion ? trim((string) $request->direccion) : null;

            if ($request->filled('clienteId')) {
                $persona = Persona::where('id_local', $local->id)->find($request->clienteId);
                if ($persona) {
                    $clienteId = $persona->idpersona;
                    if ($telefonoFinal === '' && $persona->telefono) {
                        $telefonoFinal = $persona->telefono;
                    }
                    if (!$direccionFinal && $persona->direccion) {
                        $direccionFinal = $persona->direccion;
                    }
                }
            } elseif ($request->boolean('crearCliente')) {
                $persona = Persona::create([
                    'tipo_persona' => 'cliente',
                    'nombre'       => trim($request->customerName),
                    'telefono'     => $telefonoFinal,
                    'direccion'    => $direccionFinal,
                    'mail'         => '',
                    'estado'       => 'Activo',
                    'id_local'     => $local->id,
                ]);
                $clienteId = $persona->idpersona;
            }

            $totalPedido = (float) $request->total;
            $senaMonto = min($totalPedido, max(0, (float) ($request->senaMonto ?? 0)));
            $senaMetodo = $senaMonto > 0 ? ($request->senaMetodo ?: 'efectivo') : null;

            $pedidoData = [
                'id_local'       => $local->id,
                'id_user'        => Auth::id(),
                'nombre_cliente' => trim($request->customerName),
                'telefono'       => $telefonoFinal,
                'direccion'      => $direccionFinal,
                'notas_entrega'  => $request->notasEntrega,
                'subtotal'       => $totalPedido,
                'descuento'      => 0,
                'envio'          => 0,
                'total'          => $totalPedido,
                'estado'         => 'pendiente',
                'tipo_pedido'    => 'producto',
                'fecha_servicio' => $request->fechaRetiro,
                'hora_inicio'    => $request->horaRetiro,
            ];
            if (Schema::hasColumn('pedidos', 'idcliente')) {
                $pedidoData['idcliente'] = $clienteId;
            }
            if (Schema::hasColumn('pedidos', 'sena_monto')) {
                $pedidoData['sena_monto']  = $senaMonto;
                $pedidoData['sena_metodo'] = $senaMetodo;
            }

            $pedido = Pedido::create($pedidoData);

            foreach ($request->items as $item) {
                $varianteId = $item['varianteId'] ?? null;
                $variante   = $varianteId ? $variantes->get($varianteId) : null;
                $articulo   = $articulos->get($item['productId']);
                $qty        = (float) $item['quantity'];
                $esEntero   = abs($qty - round($qty)) < 0.0001;

                $detAttrs = [
                    'pedido_id'            => $pedido->id,
                    'idarticulo'           => $item['productId'],
                    'id_variante'          => $varianteId,
                    'sku_vendido'          => $variante?->sku ?? $articulo?->codigo,
                    'descripcion_variante' => $variante?->descripcion_variante,
                    'cantidad'             => $esEntero ? (int) round($qty) : 0,
                    'cantidad_decimal'     => $esEntero ? null : $qty,
                    'precio_unitario'      => $item['price'],
                    'subtotal'             => $item['price'] * $qty,
                ];
                if (!empty($item['opciones']) && Schema::hasColumn('detalle_pedidos', 'opciones_seleccionadas')) {
                    $detAttrs['opciones_seleccionadas'] = $item['opciones'];
                }
                DetallePedido::create($detAttrs);
            }

            // Registrar ingreso en caja si dejó seña/adelanto
            if ($senaMonto > 0) {
                Ingreso::create([
                    'idpersona'    => $clienteId,
                    'monto'        => $senaMonto,
                    'tipo_pago'    => $senaMetodo,
                    'tipo_ingreso' => 'sena_pedido',
                    'origen'       => 'mostrador',
                    'descripcion'  => "Seña pedido #{$pedido->id} - {$pedido->nombre_cliente}",
                    'saldo'        => 0,
                    'estado'       => 'activo',
                    'id_local'     => $local->id,
                ]);
            }

            DB::commit();

            $pedido->load(['detalles.producto', 'detalles.variantesArticulos', 'cliente']);

            return response()->json([
                'message' => 'Pedido creado exitosamente',
                'order'   => $this->formatPedido($pedido),
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Error al crear pedido',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * PATCH /api/pedidos/{id}/estado
     */
    public function updateEstado(Request $request, $id)
    {
        $local  = $this->getLocal();
        $pedido = Pedido::with(['detalles.producto', 'detalles.variantesArticulos', 'cliente'])->where('id_local', $local?->id)->findOrFail($id);

        $request->validate([
            'status' => 'required|string|in:pendiente,en_proceso,entregado,cancelado',
        ]);

        $pedido->estado = $request->status;
        $pedido->save();

        return response()->json([
            'message' => 'Estado actualizado',
            'order'   => $this->formatPedido($pedido),
        ]);
    }

    /**
     * DELETE /api/pedidos/{id}
     * Elimina un pedido y sus detalles
     */
    public function destroy($id)
    {
        $local = $this->getLocal();
        $pedido = Pedido::where('id_local', $local?->id)->findOrFail($id);

        DB::beginTransaction();
        try {
            $pedido->detalles()->delete();
            $pedido->delete();
            DB::commit();
            return response()->json(['message' => 'Pedido eliminado exitosamente']);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Error al eliminar pedido', 'error' => $e->getMessage()], 500);
        }
    }

    /**
     * PATCH /api/pedidos/{id}
     * Edita los datos del cliente y retiro de un pedido
     */
    public function update(Request $request, $id)
    {
        $local = $this->getLocal();
        $pedido = Pedido::with(['detalles.producto', 'detalles.variantesArticulos', 'cliente'])->where('id_local', $local?->id)->findOrFail($id);

        $request->validate([
            'customerName'  => 'required|string|max:255',
            'customerPhone' => 'nullable|string|max:50',
            'direccion'     => 'nullable|string|max:255',
            'fechaRetiro'   => 'nullable|date',
            'horaRetiro'    => 'nullable',
            'notasEntrega'  => 'nullable|string|max:500',
        ]);

        $pedido->nombre_cliente = $request->customerName;
        $pedido->telefono       = $request->customerPhone ?? '';
        if ($request->has('direccion')) {
            $pedido->direccion = $request->direccion ?: null;
        }
        $pedido->fecha_servicio = $request->fechaRetiro ?: null;
        $pedido->hora_inicio    = $request->horaRetiro ?: null;
        if ($request->has('notasEntrega')) {
            $pedido->notas_entrega = $request->notasEntrega;
        }
        $pedido->save();

        return response()->json([
            'message' => 'Pedido actualizado',
            'order'   => $this->formatPedido($pedido),
        ]);
    }

    /**
     * PUT /api/pedidos/{id}/items
     * Actualiza los items de un pedido (reemplazo completo)
     */
    public function updateItems(Request $request, $id)
    {
        $local = $this->getLocal();
        $pedido = Pedido::where('id_local', $local?->id)->findOrFail($id);

        $request->validate([
            'items'              => 'required|array|min:1',
            'items.*.productId'  => 'required',
            'items.*.varianteId' => 'nullable',
            'items.*.quantity'   => 'required|numeric|min:0.001',
            'items.*.price'      => 'required|numeric|min:0',
            'total'              => 'required|numeric|min:0',
        ]);

        DB::beginTransaction();
        try {
            // Eliminar detalles actuales
            $pedido->detalles()->delete();

            // Pre-fetch
            $productIds  = collect($request->items)->pluck('productId')->unique()->values();
            $varianteIds = collect($request->items)->filter(fn($i) => !empty($i['varianteId']))->pluck('varianteId')->unique()->values();
            $articulos = Articulo::whereIn('idarticulo', $productIds)->get()->keyBy('idarticulo');
            $variantes = $varianteIds->isNotEmpty() ? ArticuloVariante::whereIn('id_variante', $varianteIds)->get()->keyBy('id_variante') : collect();

            foreach ($request->items as $item) {
                $varianteId = $item['varianteId'] ?? null;
                $variante   = $varianteId ? $variantes->get($varianteId) : null;
                $articulo   = $articulos->get($item['productId']);
                $qty        = (float) $item['quantity'];
                $esEntero   = abs($qty - round($qty)) < 0.0001;

                $detAttrs = [
                    'pedido_id'            => $pedido->id,
                    'idarticulo'           => $item['productId'],
                    'id_variante'          => $varianteId,
                    'sku_vendido'          => $variante?->sku ?? $articulo?->codigo,
                    'descripcion_variante' => $variante?->descripcion_variante,
                    'cantidad'             => $esEntero ? (int) round($qty) : 0,
                    'cantidad_decimal'     => $esEntero ? null : $qty,
                    'precio_unitario'      => $item['price'],
                    'subtotal'             => $item['price'] * $qty,
                ];
                if (!empty($item['opciones']) && Schema::hasColumn('detalle_pedidos', 'opciones_seleccionadas')) {
                    $detAttrs['opciones_seleccionadas'] = $item['opciones'];
                }
                DetallePedido::create($detAttrs);
            }

            $pedido->total = $request->total;
            $pedido->subtotal = $request->total;
            $pedido->save();

            DB::commit();

            // Refetch para devolver formateado
            $pedido->load(['detalles.producto', 'detalles.variantesArticulos', 'cliente']);

            return response()->json([
                'message' => 'Items del pedido actualizados',
                'order'   => $this->formatPedido($pedido),
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Error al actualizar items', 'error' => $e->getMessage()], 500);
        }
    }

    /**
     * POST /api/pedidos/{id}/entregar
     * Marca el pedido como entregado y genera la Venta automáticamente
     */
    public function entregar(Request $request, $id)
    {
        $local  = $this->getLocal();
        $pedido = Pedido::with('detalles.producto', 'detalles.variantesArticulos')
            ->where('id_local', $local?->id)
            ->findOrFail($id);

        if ($pedido->estado === 'entregado') {
            return response()->json(['message' => 'Este pedido ya fue entregado'], 422);
        }

        $request->validate([
            'paymentMethod'      => 'required|in:efectivo,transferencia,mixto,otro,cuenta_corriente,cuenta',
            'clienteId'          => 'nullable|integer',
            'montoRecibido'      => 'nullable|numeric|min:0',
            'montoEfectivo'      => 'nullable|numeric|min:0',
            'montoTransferencia' => 'nullable|numeric|min:0',
        ]);

        DB::beginTransaction();
        try {
            $total         = (float) $pedido->total;
            $sena          = Schema::hasColumn('pedidos', 'sena_monto') ? (float) ($pedido->sena_monto ?? 0) : 0.0;
            $saldoACobrar  = max(0, round($total - $sena, 2));

            $rawMethod     = $request->paymentMethod;
            $formaPago     = $rawMethod === 'cuenta' ? 'cuenta_corriente' : $rawMethod;
            $esCuenta      = $formaPago === 'cuenta_corriente';
            $esMixto       = $formaPago === 'mixto';

            $clienteIdFinal = $request->clienteId ?: (Schema::hasColumn('pedidos', 'idcliente') ? $pedido->idcliente : null);

            $montoEfectivo      = (float) ($request->montoEfectivo ?? 0);
            $montoTransferencia = (float) ($request->montoTransferencia ?? 0);

            if ($esMixto) {
                $totalCobrado = $montoEfectivo + $montoTransferencia;
                $pago         = min($totalCobrado, $saldoACobrar);
                $saldo        = max(0, round($saldoACobrar - $pago, 2));
            } elseif ($esCuenta) {
                $montoAhora    = (float) ($request->montoRecibido ?? 0);
                $pago          = min($montoAhora, $saldoACobrar);
                $saldo         = max(0, round($saldoACobrar - $pago, 2));
                $montoEfectivo = $pago;
            } else {
                $montoAhora = (float) ($request->montoRecibido ?? $saldoACobrar);
                $pago       = min($montoAhora, $saldoACobrar);
                $saldo      = 0;
                if ($formaPago === 'efectivo') {
                    $montoEfectivo = $pago;
                } elseif ($formaPago === 'transferencia') {
                    $montoTransferencia = $pago;
                }
            }

            // Si quedó deuda en cuenta corriente y aún no tenía cliente asociado, crear o vincular uno para no perder la deuda
            if ($saldo > 0 && !$clienteIdFinal && !empty($pedido->nombre_cliente)) {
                $persona = Persona::where('id_local', $local->id)
                    ->where('tipo_persona', 'cliente')
                    ->where('nombre', $pedido->nombre_cliente)
                    ->first();
                if (!$persona) {
                    $persona = Persona::create([
                        'tipo_persona' => 'cliente',
                        'nombre'       => $pedido->nombre_cliente,
                        'telefono'     => $pedido->telefono ?? '',
                        'direccion'    => $pedido->direccion ?? null,
                        'mail'         => '',
                        'estado'       => 'Activo',
                        'id_local'     => $local->id,
                    ]);
                }
                $clienteIdFinal = $persona->idpersona;
                if (Schema::hasColumn('pedidos', 'idcliente')) {
                    $pedido->idcliente = $clienteIdFinal;
                }
            }

            // Crear la Venta
            $ventaData = [
                'idcliente'    => $clienteIdFinal,
                'tipo_venta'   => 'mostrador',
                'total_venta'  => $total,
                'descuento'    => 0,
                'recargo'      => 0,
                'pago'         => $pago,
                'forma_de_pago'=> $formaPago,
                'saldo'        => $saldo,
                'estado'       => 'Activo',
                'id_local'     => $local->id,
            ];
            if (Schema::hasColumn('ventas', 'monto_efectivo')) {
                $ventaData['monto_efectivo']      = $montoEfectivo;
                $ventaData['monto_transferencia'] = $montoTransferencia;
            }
            $venta = Venta::create($ventaData);

            // Crear DetalleVenta + descontar stock por cada ítem del pedido (solo si controla_stock)
            $stockWarnings = [];
            foreach ($pedido->detalles as $detalle) {
                $dvAttrs = [
                    'idventa'          => $venta->id,
                    'idarticulo'       => $detalle->idarticulo,
                    'id_variante'      => $detalle->id_variante,
                    'sku_vendido'      => $detalle->sku_vendido,
                    'descripcion_variante' => $detalle->descripcion_variante,
                    'cantidad'         => $detalle->cantidad,
                    'cantidad_decimal' => $detalle->cantidad_decimal,
                    'precio_venta'     => $detalle->precio_unitario,
                    'estado'           => 'Activo',
                ];
                if (!empty($detalle->opciones_seleccionadas) && Schema::hasColumn('detalle_ventas', 'opciones_seleccionadas')) {
                    $dvAttrs['opciones_seleccionadas'] = $detalle->opciones_seleccionadas;
                }
                DetalleVenta::create($dvAttrs);

                $articulo = $detalle->producto;
                $controlaStock = $articulo ? ($articulo->controla_stock !== false) : true;
                if (!$controlaStock) {
                    continue;
                }

                $qty = (float) ($detalle->cantidad_decimal ?? $detalle->cantidad ?? 0);
                $esDecimal = $articulo && in_array($articulo->tipo_venta, ['peso', 'volumen'], true);

                // Descontar stock
                if ($detalle->id_variante) {
                    $variante = ArticuloVariante::find($detalle->id_variante);
                    if ($variante) {
                        $disponible = $esDecimal ? (float) $variante->stock_decimal : (float) $variante->stock;
                        if ($disponible < $qty) {
                            $stockWarnings[] = ($articulo?->nombre ?? 'Producto') . ($variante->descripcion_variante ? " ({$variante->descripcion_variante})" : '') . " sin stock suficiente (había {$disponible})";
                        }
                        if ($esDecimal) {
                            $variante->stock_decimal = max(0, round((float) $variante->stock_decimal - $qty, 3));
                        } else {
                            $variante->stock = max(0, (int) $variante->stock - (int) round($qty));
                        }
                        $variante->save();
                    }
                } elseif ($detalle->idarticulo && $articulo) {
                    $disponible = $esDecimal ? (float) $articulo->stock_decimal : (float) $articulo->stock;
                    if ($disponible < $qty) {
                        $stockWarnings[] = "{$articulo->nombre} sin stock suficiente (había {$disponible})";
                    }
                    if ($esDecimal) {
                        $articulo->stock_decimal = max(0, round((float) $articulo->stock_decimal - $qty, 3));
                    } else {
                        $articulo->stock = max(0, (int) $articulo->stock - (int) round($qty));
                    }
                    $articulo->save();
                }
            }

            // Marcar pedido como entregado
            $pedido->estado = 'entregado';
            $pedido->save();

            DB::commit();

            return response()->json([
                'message'       => 'Pedido entregado y venta registrada',
                'order'         => $this->formatPedido($pedido->refresh()),
                'stockWarnings' => $stockWarnings,
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Error', 'error' => $e->getMessage()], 500);
        }
    }

    private function formatPedido(Pedido $p): array
    {
        $total = (float) $p->total;
        $senaMonto = isset($p->sena_monto) ? (float) $p->sena_monto : 0.0;
        $saldoPendiente = max(0, round($total - $senaMonto, 2));

        return [
            'id'             => (string) $p->id,
            'clienteId'      => isset($p->idcliente) && $p->idcliente ? (string) $p->idcliente : null,
            'customerName'   => $p->nombre_cliente,
            'customerPhone'  => $p->telefono,
            'direccion'      => $p->direccion ?? $p->cliente?->direccion ?? null,
            'items'          => $p->detalles->map(function($d) {
                // Usa descripcion_variante persistida; si no hay, usa la relación ya eager-loaded
                $variantName = $d->descripcion_variante
                    ?? $d->variantesArticulos?->descripcion_variante
                    ?? '';
                return [
                    'productId'   => (string) $d->idarticulo,
                    'productName' => ($d->producto?->nombre ?? 'Producto eliminado') . ($variantName ? ' - ' . $variantName : ''),
                    'quantity'    => $d->cantidad_decimal !== null ? (float) $d->cantidad_decimal : (int) $d->cantidad,
                    'price'       => (float) $d->precio_unitario,
                    'opciones'    => is_array($d->opciones_seleccionadas) ? $d->opciones_seleccionadas : [],
                ];
            })->values()->toArray(),
            'total'          => $total,
            'senaMonto'      => $senaMonto,
            'senaMetodo'     => $p->sena_metodo ?? null,
            'saldoPendiente' => $saldoPendiente,
            'status'         => $p->estado,
            'createdAt'      => $p->created_at?->toISOString(),
            'fechaRetiro'    => $p->fecha_servicio ? substr((string) $p->fecha_servicio, 0, 10) : null,
            'horaRetiro'     => $p->hora_inicio,
            'notasEntrega'   => $p->notas_entrega,
        ];
    }
}
