<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Articulo;
use App\Models\ArticuloVariante;
use App\Models\DetallePedido;
use App\Models\DetalleVenta;
use App\Models\Ingreso;
use App\Models\Local;
use App\Models\Pedido;
use App\Models\Persona;
use App\Models\Venta;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class RepartoStaffController extends Controller
{
    /**
     * Resuelve el empleado y su local a partir del token_staff.
     * Si el local está suspendido (inactivo), devuelve 403.
     */
    private function resolveContext(string $token): array
    {
        $empleado = Persona::whereIn('tipo_persona', ['empleado', 'instructor', 'staff'])
            ->where('token_staff', $token)
            ->firstOrFail();

        $local = Local::findOrFail($empleado->id_local);

        if ($local->estado === 'inactivo') {
            abort(403, 'El servicio de este local se encuentra suspendido temporalmente.');
        }

        return [$empleado, $local];
    }

    /**
     * GET /api/reparto/{token}?fecha=YYYY-MM-DD&incluir_entregados=0
     * Portal privado del preventista / repartidor: hoja de ruta del día,
     * catálogo de productos (sin costos) y lista ligera de clientes para tomar pedidos.
     */
    public function show(string $token, Request $request)
    {
        [$empleado, $local] = $this->resolveContext($token);

        $tz = 'America/Argentina/Buenos_Aires';
        $fecha = $request->query('fecha') ?: Carbon::today($tz)->toDateString();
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

        // Productos activos del local para tomar pedidos (NUNCA exponer precio_costo)
        $productos = Articulo::with('variantes')
            ->where('id_local', $local->id)
            ->where(function ($q) {
                $q->where('estado', 'Activo')
                  ->orWhere('estado', 'activo')
                  ->orWhere('estado', 1)
                  ->orWhereNull('estado');
            })
            ->orderBy('nombre')
            ->get()
            ->map(function ($a) {
                $esDecimal = in_array($a->tipo_venta, ['peso', 'volumen'], true);
                $stock = $esDecimal ? (float) ($a->stock_decimal ?? $a->stock ?? 0) : (int) ($a->stock ?? 0);

                return [
                    'id'                   => (string) $a->idarticulo,
                    'name'                 => $a->nombre,
                    'price'                => (float) ($a->precio_venta ?? 0),
                    'stock'                => $stock,
                    'controla_stock'       => $a->controla_stock !== false,
                    'tipo_venta'           => $a->tipo_venta ?? 'unidad',
                    'unidad_medida'        => $a->unidad_medida ?? 'u',
                    'precios_por_cantidad' => $a->precios_por_cantidad ?? [],
                    'variantes'            => ($a->variantes ?? collect())->map(function ($v) use ($esDecimal) {
                        return [
                            'id'                   => (string) $v->id_variante,
                            'name'                 => $v->descripcion_variante ?: ($v->sku ?: 'Variante'),
                            'price'                => (float) ($v->precio_venta ?? 0),
                            'stock'                => $esDecimal ? (float) ($v->stock_decimal ?? $v->stock ?? 0) : (int) ($v->stock ?? 0),
                            'precios_por_cantidad' => $v->precios_por_cantidad ?? [],
                        ];
                    })->values()->toArray(),
                ];
            })
            ->values();

        // Clientes del local (solo datos de contacto/entrega, sin caja ni reportes)
        $clientes = Persona::where('id_local', $local->id)
            ->where('tipo_persona', 'cliente')
            ->orderBy('nombre')
            ->limit(300)
            ->get(['idpersona', 'nombre', 'telefono', 'direccion'])
            ->map(fn($c) => [
                'id'        => (string) $c->idpersona,
                'name'      => $c->nombre,
                'phone'     => $c->telefono ?? '',
                'direccion' => $c->direccion ?? '',
            ])
            ->values();

        return response()->json([
            'empleado' => [
                'id'       => (string) $empleado->idpersona,
                'nombre'   => $empleado->nombre,
                'telefono' => $empleado->telefono,
            ],
            'local' => [
                'id'        => $local->id,
                'nombre'    => $local->nombre,
                'telefono'  => $local->telefono,
                'direccion' => $local->direccion,
            ],
            'fecha'       => $fecha,
            'resumen'     => [
                'cantidadPedidos' => $pedidos->count(),
                'totalVentas'     => round($totalVentas, 2),
                'totalSenas'      => round($totalSenas, 2),
                'totalACobrar'    => round($totalACobrar, 2),
            ],
            'consolidado' => array_values($consolidadoMap),
            'pedidos'     => $pedidos->map(fn($p) => $this->formatPedido($p))->values(),
            'productos'   => $productos,
            'clientes'    => $clientes,
        ]);
    }

    /**
     * POST /api/reparto/{token}/pedidos
     * Permite al preventista / repartidor cargar un pedido nuevo para el local.
     */
    public function storePedido(string $token, Request $request)
    {
        [$empleado, $local] = $this->resolveContext($token);

        $request->validate([
            'customerName'       => 'required|string|max:255',
            'customerPhone'      => 'nullable|string|max:50',
            'clienteId'          => 'nullable|integer',
            'crearCliente'       => 'nullable|boolean',
            'direccion'          => 'nullable|string|max:255',
            'fechaRetiro'        => 'nullable|date',
            'horaRetiro'         => 'nullable|string|max:10',
            'notasEntrega'       => 'nullable|string|max:500',
            'senaMonto'          => 'nullable|numeric|min:0',
            'senaMetodo'         => 'nullable|in:efectivo,transferencia',
            'items'              => 'required|array|min:1',
            'items.*.productId'  => 'required|integer',
            'items.*.varianteId' => 'nullable|integer',
            'items.*.quantity'   => 'required|numeric|min:0.001',
            'items.*.price'      => 'required|numeric|min:0',
            'total'              => 'required|numeric|min:0',
        ]);

        DB::beginTransaction();
        try {
            $articuloIds = collect($request->items)->pluck('productId')->unique()->filter()->values();
            $varianteIds = collect($request->items)->pluck('varianteId')->unique()->filter()->values();

            $articulos = Articulo::where('id_local', $local->id)
                ->whereIn('idarticulo', $articuloIds)
                ->get()
                ->keyBy('idarticulo');

            $variantes = $varianteIds->isNotEmpty()
                ? ArticuloVariante::whereIn('id_variante', $varianteIds)->get()->keyBy('id_variante')
                : collect();

            $clienteId = $request->clienteId ? (int) $request->clienteId : null;
            $direccionFinal = $request->direccion ? trim($request->direccion) : null;
            $telefonoFinal = $request->customerPhone ? trim($request->customerPhone) : '';

            if ($clienteId) {
                $persona = Persona::where('id_local', $local->id)->find($clienteId);
                if ($persona) {
                    if (!$direccionFinal && $persona->direccion) {
                        $direccionFinal = $persona->direccion;
                    } elseif ($direccionFinal && !$persona->direccion) {
                        $persona->direccion = $direccionFinal;
                        $persona->save();
                    }
                    if (!$telefonoFinal && $persona->telefono) {
                        $telefonoFinal = $persona->telefono;
                    }
                } else {
                    $clienteId = null;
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

            $notaBase = trim((string) ($request->notasEntrega ?? ''));
            $tagStaff = "[Tomado por {$empleado->nombre}]";
            $notaFinal = $notaBase ? "{$notaBase} · {$tagStaff}" : $tagStaff;

            $pedidoData = [
                'id_local'       => $local->id,
                'id_user'        => $local->id_user,
                'nombre_cliente' => trim($request->customerName),
                'telefono'       => $telefonoFinal,
                'direccion'      => $direccionFinal,
                'notas_entrega'  => $notaFinal,
                'subtotal'       => $totalPedido,
                'descuento'      => 0,
                'envio'          => 0,
                'total'          => $totalPedido,
                'estado'         => 'pendiente',
                'tipo_pedido'    => 'producto',
                'fecha_servicio' => $request->fechaRetiro ?: Carbon::today('America/Argentina/Buenos_Aires')->toDateString(),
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

                DetallePedido::create([
                    'pedido_id'            => $pedido->id,
                    'idarticulo'           => $item['productId'],
                    'id_variante'          => $varianteId,
                    'sku_vendido'          => $variante?->sku ?? $articulo?->codigo,
                    'descripcion_variante' => $variante?->descripcion_variante,
                    'cantidad'             => $esEntero ? (int) round($qty) : 0,
                    'cantidad_decimal'     => $esEntero ? null : $qty,
                    'precio_unitario'      => $item['price'],
                    'subtotal'             => $item['price'] * $qty,
                ]);
            }

            if ($senaMonto > 0) {
                Ingreso::create([
                    'idpersona'    => $clienteId,
                    'monto'        => $senaMonto,
                    'tipo_pago'    => $senaMetodo,
                    'tipo_ingreso' => 'sena_pedido',
                    'origen'       => 'reparto',
                    'descripcion'  => "Seña pedido #{$pedido->id} - {$pedido->nombre_cliente} (por {$empleado->nombre})",
                    'saldo'        => 0,
                    'estado'       => 'activo',
                    'id_local'     => $local->id,
                ]);
            }

            DB::commit();

            // Notificación Web Push al dueño del local
            try {
                $totalFmt = number_format((float) $pedido->total, 0, ',', '.');
                app(\App\Services\PushNotificationService::class)->sendToLocalOwner((int) $local->id, [
                    'title' => "Pedido cargado por {$empleado->nombre}",
                    'body'  => "{$pedido->nombre_cliente} · \${$totalFmt}",
                    'url'   => '/pedidos',
                    'tag'   => "qhatu-pedido-{$pedido->id}",
                ]);
            } catch (\Throwable $e) {}

            $pedido->load(['detalles.producto', 'detalles.variantesArticulos', 'cliente']);

            return response()->json([
                'message' => 'Pedido registrado exitosamente',
                'order'   => $this->formatPedido($pedido),
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Error al registrar pedido',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * PATCH /api/reparto/{token}/pedidos/{id}/entregar
     * Marca un pedido como entregado y registra el cobro (efectivo, transferencia, mixto o cuenta corriente).
     */
    public function entregarPedido(string $token, $id, Request $request)
    {
        [$empleado, $local] = $this->resolveContext($token);

        $pedido = Pedido::with(['detalles.producto', 'detalles.variantesArticulos', 'cliente'])
            ->where('id_local', $local->id)
            ->findOrFail($id);

        if ($pedido->estado === 'entregado') {
            return response()->json(['message' => 'Este pedido ya fue entregado'], 422);
        }

        $request->validate([
            'paymentMethod'      => 'required|in:efectivo,transferencia,mixto,otro,cuenta_corriente,cuenta',
            'montoRecibido'      => 'nullable|numeric|min:0',
            'montoEfectivo'      => 'nullable|numeric|min:0',
            'montoTransferencia' => 'nullable|numeric|min:0',
        ]);

        DB::beginTransaction();
        try {
            $total        = (float) $pedido->total;
            $sena         = Schema::hasColumn('pedidos', 'sena_monto') ? (float) ($pedido->sena_monto ?? 0) : 0.0;
            $saldoACobrar = max(0, round($total - $sena, 2));

            $rawMethod = $request->paymentMethod;
            $formaPago = $rawMethod === 'cuenta' ? 'cuenta_corriente' : $rawMethod;
            $esCuenta  = $formaPago === 'cuenta_corriente';
            $esMixto   = $formaPago === 'mixto';

            $clienteIdFinal = Schema::hasColumn('pedidos', 'idcliente') ? $pedido->idcliente : null;

            $montoEfectivo      = (float) ($request->montoEfectivo ?? 0);
            $montoTransferencia = (float) ($request->montoTransferencia ?? 0);

            if ($esMixto) {
                $totalCobrado = $montoEfectivo + $montoTransferencia;
                $pago         = min($totalCobrado, $saldoACobrar);
                $saldo        = max(0, round($saldoACobrar - $pago, 2));
            } elseif ($esCuenta) {
                $montoAhora = (float) ($request->montoRecibido ?? 0);
                $pago       = min($montoAhora, $saldoACobrar);
                $saldo      = max(0, round($saldoACobrar - $pago, 2));
                if ($montoEfectivo == 0 && $montoTransferencia == 0 && $pago > 0) {
                    $montoEfectivo = $pago;
                }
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

            $ventaData = [
                'idcliente'     => $clienteIdFinal,
                'tipo_venta'    => 'reparto',
                'total_venta'   => $total,
                'descuento'     => 0,
                'recargo'       => 0,
                'pago'          => $pago,
                'forma_de_pago' => $formaPago,
                'saldo'         => $saldo,
                'estado'        => 'Activo',
                'id_local'      => $local->id,
            ];
            if (Schema::hasColumn('ventas', 'monto_efectivo')) {
                $ventaData['monto_efectivo']      = $montoEfectivo;
                $ventaData['monto_transferencia'] = $montoTransferencia;
            }
            $venta = Venta::create($ventaData);

            foreach ($pedido->detalles as $detalle) {
                DetalleVenta::create([
                    'idventa'              => $venta->id,
                    'idarticulo'           => $detalle->idarticulo,
                    'id_variante'          => $detalle->id_variante,
                    'sku_vendido'          => $detalle->sku_vendido,
                    'descripcion_variante' => $detalle->descripcion_variante,
                    'cantidad'             => $detalle->cantidad,
                    'cantidad_decimal'     => $detalle->cantidad_decimal,
                    'precio_venta'         => $detalle->precio_unitario,
                    'estado'               => 'Activo',
                ]);

                $articulo = $detalle->producto;
                $controlaStock = $articulo ? ($articulo->controla_stock !== false) : true;
                if (!$controlaStock) {
                    continue;
                }

                $qty = (float) ($detalle->cantidad_decimal ?? $detalle->cantidad ?? 0);
                $esDecimal = $articulo && in_array($articulo->tipo_venta, ['peso', 'volumen'], true);

                if ($detalle->id_variante) {
                    $variante = ArticuloVariante::find($detalle->id_variante);
                    if ($variante) {
                        if ($esDecimal) {
                            $variante->stock_decimal = max(0, round((float) $variante->stock_decimal - $qty, 3));
                        } else {
                            $variante->stock = max(0, (int) $variante->stock - (int) round($qty));
                        }
                        $variante->save();
                    }
                } elseif ($articulo) {
                    if ($esDecimal) {
                        $articulo->stock_decimal = max(0, round((float) $articulo->stock_decimal - $qty, 3));
                    } else {
                        $articulo->stock = max(0, (int) $articulo->stock - (int) round($qty));
                    }
                    $articulo->save();
                }
            }

            $notaEntrega = trim((string) ($pedido->notas_entrega ?? ''));
            $tagEntrega = "[Entregado por {$empleado->nombre}]";
            if (strpos($notaEntrega, $tagEntrega) === false) {
                $pedido->notas_entrega = $notaEntrega ? "{$notaEntrega} · {$tagEntrega}" : $tagEntrega;
            }
            $pedido->estado = 'entregado';
            $pedido->save();

            DB::commit();

            return response()->json([
                'message' => 'Entrega y cobro registrados',
                'order'   => $this->formatPedido($pedido->refresh()),
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Error al registrar entrega',
                'error'   => $e->getMessage(),
            ], 500);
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
            'items'          => $p->detalles->map(function ($d) {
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
