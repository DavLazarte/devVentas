<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Articulo;
use App\Models\ArticuloVariante;
use App\Models\DetalleVenta;
use App\Models\Local;
use App\Models\Venta;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class VentaController extends Controller
{
    private function getLocal(): ?Local
    {
        $user = Auth::user();
        if (!$user) return null;
        return Local::where('id_user', $user->id)->first();
    }

    /**
     * GET /api/ventas
     * Lista ventas del local, filtradas por fecha (por defecto hoy)
     */
    public function index(Request $request)
    {
        $local = $this->getLocal();
        if (!$local) {
            return response()->json(['message' => 'No tenés un local asignado.'], 403);
        }

        $query = Venta::with(['detalles.producto'])
            ->where('id_local', $local->id);

        // ── Filtros de fecha ──────────────────────────────────
        if ($request->has('from') && $request->from) {
            $query->whereDate('created_at', '>=', $request->from);
        }
        if ($request->has('to') && $request->to) {
            $query->whereDate('created_at', '<=', $request->to);
        }
        // Retrocompatibilidad: ?date= (solo un día)
        if (!$request->has('from') && !$request->has('to')) {
            if ($request->has('date') && $request->date) {
                $query->whereDate('created_at', $request->date);
            } else {
                $query->whereDate('created_at', today());
            }
        }

        // ── Filtro forma de pago ──────────────────────────
        if ($request->has('forma_pago') && $request->forma_pago) {
            $query->where('forma_de_pago', $request->forma_pago);
        }

        $query->orderByDesc('created_at');

        // ── Paginación ──────────────────────────────────
        if ($request->has('page') || $request->has('per_page')) {
            $perPage = (int) $request->input('per_page', 20);
            $paginator = $query->paginate($perPage);
            $ventas = collect($paginator->items())->map(fn($v) => $this->formatVenta($v));
            return response()->json([
                'sales'      => $ventas,
                'pagination' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page'    => $paginator->lastPage(),
                    'total'        => $paginator->total(),
                ],
            ]);
        }

        $ventas = $query->get()->map(fn($v) => $this->formatVenta($v));
        return response()->json(['sales' => $ventas]);
    }

    /**
     * POST /api/ventas
     * Crea una venta con sus detalles y descuenta stock
     */
    public function store(Request $request)
    {
        $local = $this->getLocal();
        if (!$local) {
            return response()->json(['message' => 'No tenés un local asignado.'], 403);
        }

        $request->validate([
            'items'              => 'required|array|min:1',
            'items.*.productId'  => 'required',
            'items.*.quantity'   => 'required|numeric|min:0.001',
            'items.*.price'      => 'required|numeric|min:0',
            'paymentMethod'      => 'required|string',
            'total'              => 'required|numeric|min:0',
            'clienteId'          => 'nullable|exists:personas,idpersona',
            'montoRecibido'      => 'nullable|numeric|min:0',
            'montoEfectivo'      => 'nullable|numeric|min:0',
            'montoTransferencia' => 'nullable|numeric|min:0',
            'discount'           => 'nullable|numeric|min:0|max:100',
            'surcharge'          => 'nullable|numeric|min:0|max:100',
        ]);

        $esCuenta    = $request->paymentMethod === 'cuenta';
        $esMixto     = $request->paymentMethod === 'mixto';
        $clienteId   = $request->clienteId;

        $montoEfectivo      = (float) ($request->montoEfectivo ?? 0);
        $montoTransferencia = (float) ($request->montoTransferencia ?? 0);

        if ($esMixto) {
            $totalCobrado = $montoEfectivo + $montoTransferencia;
            $pago         = min($totalCobrado, $request->total);
            $saldo        = max(0, round($request->total - $pago, 2));
            $formaPago    = 'mixto';
        } elseif ($esCuenta) {
            $montoAhora = (float) ($request->montoRecibido ?? ($montoEfectivo + $montoTransferencia));
            $pago       = min($montoAhora, $request->total);
            $saldo      = max(0, round($request->total - $pago, 2));
            $formaPago  = 'cuenta_corriente';
            if ($montoTransferencia > 0 && $montoEfectivo <= 0) {
                $montoEfectivo      = 0;
                $montoTransferencia = $pago;
            } elseif ($montoEfectivo > 0 || $montoTransferencia > 0) {
                $sumaPartes         = $montoEfectivo + $montoTransferencia;
                $escala             = $sumaPartes > 0 ? ($pago / $sumaPartes) : 1;
                $montoEfectivo      = round($montoEfectivo * $escala, 2);
                $montoTransferencia = round(max(0, $pago - $montoEfectivo), 2);
            } else {
                $montoEfectivo      = $pago;
                $montoTransferencia = 0;
            }
        } else {
            $montoAhora   = (float) ($request->montoRecibido ?? $request->total);
            $pago         = min($montoAhora, $request->total);
            $saldo        = 0;
            $formaPago    = $request->paymentMethod;
            if ($formaPago === 'efectivo') {
                $montoEfectivo = $pago;
            } elseif ($formaPago === 'transferencia') {
                $montoTransferencia = $pago;
            }
        }

        // ── Pre-fetch artículos y variantes en bulk (evita N+1) ──────────
        $tieneVentaRapida = collect($request->items)->contains(function ($i) {
            return ($i['productId'] ?? null) === 'venta_rapida' || !empty($i['esVentaRapida']);
        });

        $productIds = collect($request->items)
            ->filter(fn($i) => ($i['productId'] ?? null) !== 'venta_rapida' && empty($i['esVentaRapida']))
            ->pluck('productId')
            ->unique()
            ->values();
        $varianteIds = collect($request->items)
            ->filter(fn($i) => !empty($i['varianteId']))
            ->pluck('varianteId')->unique()->values();

        $articulos = $productIds->isNotEmpty()
            ? Articulo::where('id_local', $local->id)
                ->whereIn('idarticulo', $productIds)
                ->get()
                ->keyBy('idarticulo')
            : collect();

        $variantes = $varianteIds->isNotEmpty()
            ? ArticuloVariante::whereIn('id_variante', $varianteIds)->get()->keyBy('id_variante')
            : collect();

        DB::beginTransaction();
        try {
            $articuloRapido = null;
            if ($tieneVentaRapida) {
                $codigoRapido = '__VENTA_RAPIDA_' . $local->id . '__';
                $articuloRapido = Articulo::where('id_local', $local->id)
                    ->where('codigo', $codigoRapido)
                    ->first();

                if (!$articuloRapido) {
                    $idCat = \App\Models\Categoria::where('id_local', $local->id)->value('id_categoria');
                    if (!$idCat) {
                        $catSistema = \App\Models\Categoria::firstOrCreate(
                            ['nombre' => 'General', 'id_local' => $local->id],
                            ['estado' => 'inactivo']
                        );
                        $idCat = $catSistema->id_categoria;
                    }

                    $rapidoData = [
                        'id_local'        => $local->id,
                        'codigo'          => $codigoRapido,
                        'nombre'          => 'Venta rápida',
                        'descripcion'     => 'Artículo interno para ventas de monto libre',
                        'idcategoria'     => $idCat,
                        'precio_unitario' => 0,
                        'stock'           => 0,
                        'estado'          => 'inactivo',
                        'mostrar_feed'    => false,
                        'destacado'       => false,
                        'tiene_variantes' => false,
                        'tipo_venta'      => 'unidad',
                        'unidad_medida'   => 'u',
                    ];
                    if (\Illuminate\Support\Facades\Schema::hasColumn('articulos', 'controla_stock')) {
                        $rapidoData['controla_stock'] = false;
                    }
                    $articuloRapido = Articulo::create($rapidoData);
                }
            }

            $ventaData = [
                'idcliente'     => $clienteId,
                'tipo_venta'    => 'mostrador',
                'total_venta'   => $request->total,
                'descuento'     => $request->discount ?? 0,
                'recargo'       => $request->surcharge ?? 0,
                'pago'          => $pago,
                'forma_de_pago' => $formaPago,
                'saldo'         => $saldo,
                'estado'        => 'Activo',
                'id_local'      => $local->id,
            ];

            if (\Illuminate\Support\Facades\Schema::hasColumn('ventas', 'monto_efectivo')) {
                $ventaData['monto_efectivo']      = $montoEfectivo;
                $ventaData['monto_transferencia'] = $montoTransferencia;
            }

            $venta = Venta::create($ventaData);

            foreach ($request->items as $item) {
                $esItemRapido = ($item['productId'] ?? null) === 'venta_rapida' || !empty($item['esVentaRapida']);
                $articuloId   = $esItemRapido ? $articuloRapido->idarticulo : $item['productId'];
                $cantidad     = $item['quantity'];
                $varianteId   = $esItemRapido ? null : ($item['varianteId'] ?? null);

                // Usar los objetos ya cargados en memoria, sin query extra
                $articulo = $esItemRapido ? $articuloRapido : $articulos->get($articuloId);
                $variante = $varianteId ? $variantes->get($varianteId) : null;
                $controlaStock = $esItemRapido ? false : ($articulo ? ($articulo->controla_stock !== false) : true);

                if ($controlaStock) {
                    if ($variante) {
                        if ($articulo && ($articulo->tipo_venta === 'peso' || $articulo->tipo_venta === 'volumen')) {
                            $variante->stock_decimal = max(0, (float)$variante->stock_decimal - (float)$cantidad);
                        } else {
                            $variante->stock = max(0, $variante->stock - (int)$cantidad);
                        }
                        $variante->save();
                    } elseif ($articulo) {
                        if ($articulo->tipo_venta === 'peso' || $articulo->tipo_venta === 'volumen') {
                            $articulo->stock_decimal = max(0, (float)$articulo->stock_decimal - (float)$cantidad);
                        } else {
                            $articulo->stock = max(0, $articulo->stock - (int)$cantidad);
                        }
                        $articulo->save();
                    }
                }

                $conceptoRapido = $esItemRapido ? trim((string) ($item['concepto'] ?? $request->input('concepto', ''))) : null;

                DetalleVenta::create([
                    'idventa'              => $venta->id,
                    'idarticulo'           => $articuloId,
                    'id_variante'          => $varianteId,
                    'sku_vendido'          => $esItemRapido ? null : ($variante?->sku ?? $articulo?->codigo),
                    'descripcion_variante' => $esItemRapido ? ($conceptoRapido !== '' ? $conceptoRapido : null) : $variante?->descripcion_variante,
                    'cantidad'             => is_int($cantidad) ? $cantidad : 0,
                    'cantidad_decimal'     => !is_int($cantidad) ? $cantidad : null,
                    'precio_venta'         => $item['price'],
                    'estado'               => 'activo',
                ]);
            }

            DB::commit();

            // Respuesta mínima: el frontend no necesita el objeto completo
            return response()->json([
                'message' => 'Venta registrada exitosamente',
                'sale'    => ['id' => (string) $venta->id, 'total' => (float) $venta->total_venta],
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Error al registrar la venta',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }


    /**
     * GET /api/ventas/dashboard
     * Resumen del día para el dashboard
     */
    public function dashboard()
    {
        $local = $this->getLocal();
        if (!$local) {
            return response()->json(['ventasHoy' => 0, 'stockBajo' => 0, 'pedidosPendientes' => 0]);
        }

        $ventasHoy = (float) Venta::where('id_local', $local->id)
            ->whereDate('created_at', today())
            ->sum('total_venta');

        if (in_array($local->tipo, ['mixto', 'servicio'])) {
            $serviciosHoy = (float) \App\Models\Ingreso::where('id_local', $local->id)
                ->whereDate('created_at', today())
                ->where('tipo_pago', '!=', 'cuenta_corriente')
                ->sum('monto');
            $ventasHoy += $serviciosHoy;
        }

        $stockBajoQuery = Articulo::where('id_local', $local->id)
            ->where('tiene_variantes', false)
            ->where('stock', '>', 0)
            ->where('stock', '<=', 5);
        if (\Illuminate\Support\Facades\Schema::hasColumn('articulos', 'controla_stock')) {
            $stockBajoQuery->where(function ($q) {
                $q->where('controla_stock', true)->orWhereNull('controla_stock');
            });
        }
        $stockBajo = $stockBajoQuery->count();

        $pedidosPendientes = \App\Models\Pedido::where('id_local', $local->id)
            ->where(function ($q) {
                $q->where('tipo_pedido', '!=', 'servicio')
                  ->orWhereNull('tipo_pedido');
            })
            ->whereDoesntHave('detalles', function ($qd) {
                $qd->whereNotNull('idservicio');
            })
            ->where('estado', 'pendiente')
            ->count();

        $turnosPendientes = \App\Models\Pedido::where('id_local', $local->id)
            ->where('tipo_pedido', 'servicio')
            ->whereIn('estado_atencion', ['en_espera', 'siendo_atendido'])
            ->where('fecha_servicio', '>=', \Carbon\Carbon::now('America/Argentina/Buenos_Aires')->toDateString())
            ->count();

        return response()->json([
            'ventasHoy'         => (float) $ventasHoy,
            'stockBajo'         => $stockBajo,
            'pedidosPendientes' => $pedidosPendientes,
            'turnosPendientes'  => $turnosPendientes,
        ]);
    }

    /**
     * GET /api/dashboard/resumen?rango=7d|30d
     * Datos dinámicos para Dashboard V2: serie temporal, comparativa, mix de cobros,
     * top productos y lista accionable centrada en Pedidos + alertas secundarias.
     */
    public function dashboardResumen(Request $request)
    {
        $local = $this->getLocal();
        if (!$local) {
            return response()->json([
                'rango'                => '7d',
                'ventasHoy'            => 0,
                'operacionesHoy'       => 0,
                'ventasAyer'           => 0,
                'totalPeriodo'         => 0,
                'totalPeriodoAnterior' => 0,
                'operacionesPeriodo'   => 0,
                'ventasPorDia'         => [],
                'mixPagos'             => ['efectivo' => 0, 'transferencia' => 0, 'cuenta' => 0, 'total' => 0],
                'mixPagosHoy'          => ['efectivo' => 0, 'transferencia' => 0, 'cuenta' => 0, 'total' => 0],
                'topProductos'         => [],
                'pedidos'              => [
                    'counts' => ['atrasados' => 0, 'hoy' => 0, 'manana' => 0, 'sinFecha' => 0, 'activosTotal' => 0],
                    'items'  => [],
                ],
                'stockBajo'            => ['total' => 0, 'items' => []],
                'turnos'               => ['pendientesHoy' => 0, 'proximos' => []],
            ]);
        }

        $tz    = 'America/Argentina/Buenos_Aires';
        $rango = $request->input('rango') === '30d' ? '30d' : '7d';
        $dias  = $rango === '30d' ? 30 : 7;

        $hoyCarbon   = \Carbon\Carbon::today($tz);
        $ayerCarbon  = $hoyCarbon->copy()->subDay();
        $hoyStr      = $hoyCarbon->toDateString();
        $ayerStr     = $ayerCarbon->toDateString();
        $mananaStr   = $hoyCarbon->copy()->addDay()->toDateString();
        $desdeCarbon = $hoyCarbon->copy()->subDays($dias - 1)->startOfDay();
        $prevDesde   = $desdeCarbon->copy()->subDays($dias)->startOfDay();
        $prevHasta   = $desdeCarbon->copy()->subSecond();

        $incluyeServicios = in_array($local->tipo, ['mixto', 'servicio']);
        $tieneMixtosCols  = \Illuminate\Support\Facades\Schema::hasColumn('ventas', 'monto_efectivo');

        // ── 1. Ventas por día en el período actual + período anterior ──────
        $ventasRows = Venta::where('id_local', $local->id)
            ->where('created_at', '>=', $desdeCarbon)
            ->selectRaw('DATE(created_at) as fecha, SUM(total_venta) as total, COUNT(*) as cantidad')
            ->groupByRaw('DATE(created_at)')
            ->get()
            ->keyBy('fecha');

        $totalPeriodoAnterior = (float) Venta::where('id_local', $local->id)
            ->whereBetween('created_at', [$prevDesde, $prevHasta])
            ->sum('total_venta');

        // Asegurar ventas de ayer incluso si el rango fuera menor
        $ventasAyer = (float) Venta::where('id_local', $local->id)
            ->whereDate('created_at', $ayerStr)
            ->sum('total_venta');

        $ingresosRows = collect();
        if ($incluyeServicios) {
            $ingresosRows = \App\Models\Ingreso::where('id_local', $local->id)
                ->where('created_at', '>=', $desdeCarbon)
                ->where('tipo_pago', '!=', 'cuenta_corriente')
                ->selectRaw('DATE(created_at) as fecha, SUM(monto) as total, COUNT(*) as cantidad')
                ->groupByRaw('DATE(created_at)')
                ->get()
                ->keyBy('fecha');

            $totalPeriodoAnterior += (float) \App\Models\Ingreso::where('id_local', $local->id)
                ->whereBetween('created_at', [$prevDesde, $prevHasta])
                ->where('tipo_pago', '!=', 'cuenta_corriente')
                ->sum('monto');

            $ventasAyer += (float) \App\Models\Ingreso::where('id_local', $local->id)
                ->whereDate('created_at', $ayerStr)
                ->where('tipo_pago', '!=', 'cuenta_corriente')
                ->sum('monto');
        }

        $diasNombres = ['Dom', 'Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb'];
        $ventasPorDia       = [];
        $totalPeriodo       = 0.0;
        $operacionesPeriodo = 0;
        $ventasHoy          = 0.0;
        $operacionesHoy     = 0;

        for ($i = 0; $i < $dias; $i++) {
            $cursor   = $desdeCarbon->copy()->addDays($i);
            $fechaKey = $cursor->toDateString();
            $vRow     = $ventasRows->get($fechaKey);
            $iRow     = $ingresosRows->get($fechaKey);

            $diaTotal = (float) ($vRow->total ?? 0) + (float) ($iRow->total ?? 0);
            $diaCant  = (int) ($vRow->cantidad ?? 0) + (int) ($iRow->cantidad ?? 0);

            $totalPeriodo       += $diaTotal;
            $operacionesPeriodo += $diaCant;

            if ($fechaKey === $hoyStr) {
                $ventasHoy      = $diaTotal;
                $operacionesHoy = $diaCant;
            }

            $diaCorto = $diasNombres[$cursor->dayOfWeek];
            $ventasPorDia[] = [
                'fecha'    => $fechaKey,
                'diaCorto' => $diaCorto,
                'etiqueta' => $dias <= 7 ? ($diaCorto . ' ' . $cursor->day) : $cursor->format('d/m'),
                'total'    => round($diaTotal, 2),
                'cantidad' => $diaCant,
                'esHoy'    => $fechaKey === $hoyStr,
            ];
        }

        // ── 2. Mix de cobros (período seleccionado + hoy) ─────────────────
        $calcularMix = function ($desdeFecha, $soloHoy = false) use ($local, $tieneMixtosCols, $incluyeServicios, $hoyStr) {
            $q = Venta::where('id_local', $local->id);
            if ($soloHoy) {
                $q->whereDate('created_at', $hoyStr);
            } else {
                $q->where('created_at', '>=', $desdeFecha);
            }

            $cols = ['total_venta', 'pago', 'saldo', 'forma_de_pago'];
            if ($tieneMixtosCols) {
                $cols[] = 'monto_efectivo';
                $cols[] = 'monto_transferencia';
            }
            $lista = $q->get($cols);

            $efectivo      = 0.0;
            $transferencia = 0.0;
            $cuenta        = 0.0;

            foreach ($lista as $v) {
                $fp = strtolower((string) $v->forma_de_pago);
                if ($fp === 'mixto' && $tieneMixtosCols) {
                    $efectivo      += (float) ($v->monto_efectivo ?? 0);
                    $transferencia += (float) ($v->monto_transferencia ?? 0);
                    $cuenta        += (float) ($v->saldo ?? 0);
                } elseif ($fp === 'cuenta_corriente' || $fp === 'cuenta') {
                    if ($tieneMixtosCols && (((float) ($v->monto_efectivo ?? 0)) > 0 || ((float) ($v->monto_transferencia ?? 0)) > 0)) {
                        $ef = (float) ($v->monto_efectivo ?? 0);
                        $tr = (float) ($v->monto_transferencia ?? 0);
                        $efectivo      += $ef;
                        $transferencia += $tr;
                        $cuenta        += max(0, (float) ($v->saldo ?? ((float) $v->total_venta - $ef - $tr)));
                    } else {
                        $pagado = (float) ($v->pago ?? 0);
                        $efectivo += $pagado;
                        $cuenta   += max(0, (float) ($v->saldo ?? ((float) $v->total_venta - $pagado)));
                    }
                } elseif ($fp === 'transferencia') {
                    $transferencia += (float) $v->total_venta;
                } else {
                    $efectivo += (float) $v->total_venta;
                }
            }

            if ($incluyeServicios) {
                $iq = \App\Models\Ingreso::where('id_local', $local->id);
                if ($soloHoy) {
                    $iq->whereDate('created_at', $hoyStr);
                } else {
                    $iq->where('created_at', '>=', $desdeFecha);
                }
                $ingresosMix = $iq->selectRaw('tipo_pago, SUM(monto) as total')
                    ->groupBy('tipo_pago')
                    ->pluck('total', 'tipo_pago');

                $efectivo      += (float) ($ingresosMix->get('efectivo') ?? 0);
                $transferencia += (float) ($ingresosMix->get('transferencia') ?? 0);
                $cuenta        += (float) ($ingresosMix->get('cuenta_corriente') ?? 0);
            }

            $tot = round($efectivo + $transferencia + $cuenta, 2);
            return [
                'efectivo'      => round($efectivo, 2),
                'transferencia' => round($transferencia, 2),
                'cuenta'        => round($cuenta, 2),
                'total'         => $tot,
            ];
        };

        $mixPagos    = $calcularMix($desdeCarbon, false);
        $mixPagosHoy = $calcularMix($hoyCarbon, true);

        // ── 3. Top 5 productos más vendidos en el período ─────────────────
        $topProductos = DB::table('detalle_ventas')
            ->join('ventas', 'detalle_ventas.idventa', '=', 'ventas.id')
            ->leftJoin('articulos', 'detalle_ventas.idarticulo', '=', 'articulos.idarticulo')
            ->where('ventas.id_local', $local->id)
            ->where('ventas.created_at', '>=', $desdeCarbon)
            ->selectRaw(
                'detalle_ventas.idarticulo as id, ' .
                'COALESCE(articulos.nombre, "Producto") as nombre, ' .
                'SUM(COALESCE(detalle_ventas.cantidad_decimal, detalle_ventas.cantidad, 0)) as unidades, ' .
                'SUM(COALESCE(detalle_ventas.cantidad_decimal, detalle_ventas.cantidad, 0) * detalle_ventas.precio_venta) as facturado'
            )
            ->groupBy('detalle_ventas.idarticulo', 'articulos.nombre')
            ->orderByDesc('facturado')
            ->limit(5)
            ->get()
            ->map(fn($row) => [
                'id'        => (string) $row->id,
                'nombre'    => $row->nombre,
                'unidades'  => round((float) $row->unidades, 2),
                'facturado' => round((float) $row->facturado, 2),
            ])
            ->values();

        // ── 4. Protagonista: Pedidos que requieren atención ───────────────
        $basePedidosScope = function ($q) {
            $q->where(function ($sub) {
                $sub->where('tipo_pedido', '!=', 'servicio')
                    ->orWhereNull('tipo_pedido');
            })->whereDoesntHave('detalles', function ($qd) {
                $qd->whereNotNull('idservicio');
            });
        };

        $pedidosResumenRow = \App\Models\Pedido::where('id_local', $local->id)
            ->tap($basePedidosScope)
            ->whereIn('estado', ['pendiente', 'en_proceso'])
            ->selectRaw(
                "COUNT(*) as activos_total, " .
                "SUM(CASE WHEN fecha_servicio IS NOT NULL AND DATE(fecha_servicio) < ? THEN 1 ELSE 0 END) as atrasados, " .
                "SUM(CASE WHEN fecha_servicio IS NOT NULL AND DATE(fecha_servicio) = ? THEN 1 ELSE 0 END) as hoy, " .
                "SUM(CASE WHEN fecha_servicio IS NOT NULL AND DATE(fecha_servicio) = ? THEN 1 ELSE 0 END) as manana, " .
                "SUM(CASE WHEN fecha_servicio IS NULL THEN 1 ELSE 0 END) as sin_fecha",
                [$hoyStr, $hoyStr, $mananaStr]
            )
            ->first();

        $pedidosUrgentes = \App\Models\Pedido::with(['detalles.producto'])
            ->where('id_local', $local->id)
            ->tap($basePedidosScope)
            ->whereIn('estado', ['pendiente', 'en_proceso'])
            ->orderByRaw(
                "CASE " .
                "WHEN fecha_servicio IS NOT NULL AND DATE(fecha_servicio) < ? THEN 0 " .
                "WHEN fecha_servicio IS NOT NULL AND DATE(fecha_servicio) = ? THEN 1 " .
                "WHEN fecha_servicio IS NOT NULL AND DATE(fecha_servicio) = ? THEN 2 " .
                "WHEN fecha_servicio IS NOT NULL THEN 3 " .
                "ELSE 4 END ASC",
                [$hoyStr, $hoyStr, $mananaStr]
            )
            ->orderByRaw('CASE WHEN hora_inicio IS NULL THEN 1 ELSE 0 END ASC')
            ->orderBy('fecha_servicio', 'asc')
            ->orderBy('hora_inicio', 'asc')
            ->orderByDesc('created_at')
            ->limit(6)
            ->get()
            ->map(function ($p) use ($hoyStr, $mananaStr) {
                $fechaStr = $p->fecha_servicio ? substr((string) $p->fecha_servicio, 0, 10) : null;
                $urgencia = 'pendiente';
                if ($fechaStr) {
                    if ($fechaStr < $hoyStr) {
                        $urgencia = 'atrasado';
                    } elseif ($fechaStr === $hoyStr) {
                        $urgencia = 'hoy';
                    } elseif ($fechaStr === $mananaStr) {
                        $urgencia = 'manana';
                    }
                }

                $total     = (float) ($p->total ?? 0);
                $senaMonto = (float) ($p->sena_monto ?? 0);
                $cantItems = $p->detalles->count();
                $primerProd = $p->detalles->first()?->producto?->nombre;
                $resumenItems = $primerProd
                    ? ($cantItems > 1 ? "{$primerProd} + " . ($cantItems - 1) . " más" : $primerProd)
                    : ($cantItems === 1 ? '1 ítem' : "{$cantItems} ítems");

                return [
                    'id'             => (string) $p->id,
                    'cliente'        => $p->nombre_cliente ?: 'Cliente',
                    'telefono'       => $p->telefono,
                    'direccion'      => $p->direccion,
                    'total'          => round($total, 2),
                    'senaMonto'      => round($senaMonto, 2),
                    'saldoPendiente' => round(max(0, $total - $senaMonto), 2),
                    'estado'         => $p->estado,
                    'fechaEntrega'   => $fechaStr,
                    'horaEntrega'    => $p->hora_inicio ? substr((string) $p->hora_inicio, 0, 5) : null,
                    'urgencia'       => $urgencia,
                    'resumenItems'   => $resumenItems,
                ];
            })
            ->values();

        // ── 5. Alertas secundarias: Stock bajo (con nombres) y Turnos ─────
        $stockBajoQuery = Articulo::where('id_local', $local->id)
            ->where('tiene_variantes', false)
            ->where('stock', '>=', 0)
            ->where('stock', '<=', 5);
        if (\Illuminate\Support\Facades\Schema::hasColumn('articulos', 'controla_stock')) {
            $stockBajoQuery->where(function ($q) {
                $q->where('controla_stock', true)->orWhereNull('controla_stock');
            });
        }
        $stockBajoTotal = (clone $stockBajoQuery)->count();
        $stockBajoItems = (clone $stockBajoQuery)
            ->orderBy('stock', 'asc')
            ->limit(4)
            ->get(['idarticulo', 'nombre', 'stock'])
            ->map(fn($a) => [
                'id'     => (string) $a->idarticulo,
                'nombre' => $a->nombre,
                'stock'  => (int) $a->stock,
            ])
            ->values();

        $turnosPendientesHoy = 0;
        $proximosTurnos      = [];
        if ($incluyeServicios) {
            $turnosQuery = \App\Models\Pedido::with(['detalles.servicio'])
                ->where('id_local', $local->id)
                ->where('tipo_pedido', 'servicio')
                ->whereIn('estado_atencion', ['en_espera', 'siendo_atendido'])
                ->whereDate('fecha_servicio', '>=', $hoyStr);

            $turnosPendientesHoy = (clone $turnosQuery)->count();
            $proximosTurnos = (clone $turnosQuery)
                ->orderBy('fecha_servicio', 'asc')
                ->orderByRaw('CASE WHEN hora_inicio IS NULL THEN 1 ELSE 0 END ASC')
                ->orderBy('hora_inicio', 'asc')
                ->orderBy('posicion_cola', 'asc')
                ->limit(3)
                ->get()
                ->map(fn($t) => [
                    'id'             => (string) $t->id,
                    'cliente'        => $t->nombre_cliente ?: 'Cliente',
                    'servicio'       => $t->detalles->first()?->servicio?->nombre ?? 'Turno',
                    'hora'           => $t->hora_inicio ? substr((string) $t->hora_inicio, 0, 5) : ($t->hora_estimada ? substr((string) $t->hora_estimada, 0, 5) : null),
                    'estadoAtencion' => $t->estado_atencion,
                ])
                ->values();
        }

        // Próximos controles / services de Fichas (próximos 7 días + vencidos últimos 3 días)
        $controlesProximos = [];
        if (\Illuminate\Support\Facades\Schema::hasTable('historial_registros')) {
            $hoyCtrl = \Carbon\Carbon::today('America/Argentina/Buenos_Aires');
            $desdeCtrl = $hoyCtrl->copy()->subDays(3)->toDateString();
            $hastaCtrl = $hoyCtrl->copy()->addDays(7)->toDateString();

            $controlesProximos = \App\Models\HistorialRegistro::with(['ficha.cliente'])
                ->where('id_local', $local->id)
                ->whereNotNull('proximo_control')
                ->whereBetween('proximo_control', [$desdeCtrl, $hastaCtrl])
                ->orderBy('proximo_control', 'asc')
                ->limit(5)
                ->get()
                ->map(function ($r) use ($hoyCtrl) {
                    $fechaCtrl = \Carbon\Carbon::parse($r->proximo_control)->startOfDay();
                    return [
                        'id'            => $r->id,
                        'ficha'         => $r->ficha?->titulo ?? 'Ficha',
                        'cliente'       => $r->ficha?->cliente?->nombre ?? 'Cliente',
                        'telefono'      => $r->ficha?->cliente?->telefono ?? '',
                        'titulo'        => $r->titulo,
                        'fecha'         => $fechaCtrl->toDateString(),
                        'diasRestantes' => (int) $hoyCtrl->diffInDays($fechaCtrl, false),
                    ];
                })
                ->values()
                ->toArray();
        }

        return response()->json([
            'rango'                => $rango,
            'ventasHoy'            => round($ventasHoy, 2),
            'operacionesHoy'       => $operacionesHoy,
            'ventasAyer'           => round($ventasAyer, 2),
            'totalPeriodo'         => round($totalPeriodo, 2),
            'totalPeriodoAnterior' => round($totalPeriodoAnterior, 2),
            'operacionesPeriodo'   => $operacionesPeriodo,
            'ventasPorDia'         => $ventasPorDia,
            'mixPagos'             => $mixPagos,
            'mixPagosHoy'          => $mixPagosHoy,
            'topProductos'         => $topProductos,
            'pedidos'              => [
                'counts' => [
                    'atrasados'    => (int) ($pedidosResumenRow->atrasados ?? 0),
                    'hoy'          => (int) ($pedidosResumenRow->hoy ?? 0),
                    'manana'       => (int) ($pedidosResumenRow->manana ?? 0),
                    'sinFecha'     => (int) ($pedidosResumenRow->sin_fecha ?? 0),
                    'activosTotal' => (int) ($pedidosResumenRow->activos_total ?? 0),
                ],
                'items' => $pedidosUrgentes,
            ],
            'stockBajo' => [
                'total' => $stockBajoTotal,
                'items' => $stockBajoItems,
            ],
            'turnos' => [
                'pendientesHoy' => $turnosPendientesHoy,
                'proximos'      => $proximosTurnos,
            ],
            'controlesProximos' => $controlesProximos,
        ]);
    }

    /**
     * DELETE /api/ventas/{id}
     * Elimina una venta y restituye el stock
     */
    public function destroy($id)
    {
        $local = $this->getLocal();
        if (!$local) {
            return response()->json(['message' => 'No tenés un local asignado.'], 403);
        }

        $venta = Venta::with('detalles')->where('id_local', $local->id)->findOrFail($id);

        DB::beginTransaction();
        try {
            foreach ($venta->detalles as $detalle) {
                $cantidad = (float) ($detalle->cantidad_decimal ?? $detalle->cantidad ?? 0);
                if ($cantidad <= 0) continue;

                if ($detalle->id_variante) {
                    $variante = \App\Models\ArticuloVariante::find($detalle->id_variante);
                    if ($variante) {
                        $articulo = \App\Models\Articulo::find($detalle->idarticulo);
                        if (!$articulo || $articulo->controla_stock !== false) {
                            if ($articulo && in_array($articulo->tipo_venta, ['peso', 'volumen'])) {
                                $variante->stock_decimal = round((float)$variante->stock_decimal + $cantidad, 3);
                            } else {
                                $variante->stock = (int)$variante->stock + (int)$cantidad;
                            }
                            $variante->save();
                        }
                    }
                } elseif ($detalle->idarticulo) {
                    $articulo = \App\Models\Articulo::find($detalle->idarticulo);
                    if ($articulo && $articulo->controla_stock !== false) {
                        if (in_array($articulo->tipo_venta, ['peso', 'volumen'])) {
                            $articulo->stock_decimal = round((float)$articulo->stock_decimal + $cantidad, 3);
                        } else {
                            $articulo->stock = (int)$articulo->stock + (int)$cantidad;
                        }
                        $articulo->save();
                    }
                }
            }

            $venta->detalles()->delete();
            $venta->delete();

            DB::commit();
            return response()->json(['success' => true, 'message' => 'Venta eliminada y stock restituido correctamente']);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Error al eliminar la venta: ' . $e->getMessage()], 500);
        }
    }

    private function formatVenta(Venta $v): array
    {
        // Cargamos relaciones faltantes de forma eficiente
        $v->loadMissing(['detalles.producto', 'detalles.variantesArticulos']);
        
        return [
            'id'            => (string) $v->id,
            'items'         => $v->detalles->map(function($d) {
                $variantName = $d->descripcion_variante ?? ($d->variantesArticulos?->descripcion_variante ?? '');
                return [
                    'productId'   => (string) $d->idarticulo,
                    'productName' => ($d->producto?->nombre ?? 'Producto eliminado') . ($variantName ? ' - ' . $variantName : ''),
                    'quantity'    => $d->cantidad_decimal ?? $d->cantidad,
                    'price'       => (float) $d->precio_venta,
                ];
            })->values()->toArray(),
            'total'         => (float) $v->total_venta,
            'paymentMethod' => $v->forma_de_pago,
            'descuento'     => (float) $v->descuento,
            'recargo'       => (float) $v->recargo,
            'pago'               => (float) $v->pago,
            'saldo'              => (float) $v->saldo,
            'montoEfectivo'      => (float) ($v->monto_efectivo ?? ($v->forma_de_pago === 'efectivo' ? $v->pago : 0)),
            'montoTransferencia' => (float) ($v->monto_transferencia ?? ($v->forma_de_pago === 'transferencia' ? $v->pago : 0)),
            'createdAt'          => $v->created_at->toISOString(),
        ];
    }
}
