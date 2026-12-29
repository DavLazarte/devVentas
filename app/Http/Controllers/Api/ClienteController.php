<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Ingreso;
use App\Models\Local;
use App\Models\Persona;
use App\Models\Venta;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ClienteController extends Controller
{
    private function getLocal(): ?Local
    {
        $user = Auth::user();
        if (!$user) return null;
        return Local::where('id_user', $user->id)->first();
    }

    /**
     * GET /api/clientes-pos
     * Lista clientes del local (tipo_persona = clientes)
     */
    public function index(Request $request)
    {
        $local = $this->getLocal();
        if (!$local) {
            return response()->json(['message' => 'No tenÃ©s un local asignado.'], 403);
        }

        // â”€â”€ Cuentas corrientes: clientes con deuda pendiente â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
        if ($request->boolean('with_debt')) {
            $deudores = Persona::where('id_local', $local->id)
                ->where('tipo_persona', 'cliente')
                ->when($request->search, fn($q) =>
                    $q->where(fn($q2) =>
                        $q2->where('nombre', 'like', "%{$request->search}%")
                           ->orWhere('telefono', 'like', "%{$request->search}%")
                    )
                )
                ->get()
                ->map(function ($c) {
                    $saldoVentas = (float) Venta::where('idcliente', $c->idpersona)
                        ->where('saldo', '>', 0)
                        ->sum('saldo');
                    $saldoServicios = (float) Ingreso::where('idpersona', $c->idpersona)
                        ->where('tipo_pago', 'cuenta_corriente')
                        ->where('saldo', '>', 0)
                        ->sum('saldo');
                    $c->_deuda_total = $saldoVentas + $saldoServicios;
                    return $c;
                })
                ->filter(fn($c) => $c->_deuda_total > 0)
                ->sortByDesc('_deuda_total')
                ->values();

            $clients = $deudores->map(fn($c) => $this->formatCliente($c));

            return response()->json([
                'clients'    => $clients,
                'pagination' => [
                    'current_page' => 1,
                    'last_page'    => 1,
                    'total'        => $clients->count(),
                ],
            ]);
        }

        $type = $request->input('type', 'cliente');
        $query = Persona::where('id_local', $local->id)
            ->where('tipo_persona', $type);

        if ($request->has('search') && $request->search) {
            $s = $request->search;
            $query->where(function ($q) use ($s) {
                $q->where('nombre', 'like', "%{$s}%")
                  ->orWhere('telefono', 'like', "%{$s}%")
                  ->orWhere('mail', 'like', "%{$s}%");
            });
        }

        $perPage = $request->input('per_page', 10);
        $paginator = $query->orderBy('nombre')->paginate($perPage);

        $clientes = collect($paginator->items())->map(fn($c) => $this->formatCliente($c));

        return response()->json([
            'clients' => $clientes,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
            ]
        ]);
    }

    /**
     * POST /api/clientes-pos
     */
    public function store(Request $request)
    {
        $local = $this->getLocal();
        if (!$local) {
            return response()->json(['message' => 'No tenés un local asignado.'], 403);
        }

        $request->validate([
            'name'                        => 'required|string|max:255',
            'phone'                       => 'nullable|string|max:50',
            'email'                       => 'nullable|email',
            'esquema_liquidacion'         => 'nullable|string|in:base_diaria,comision_pura,sueldo_fijo,manual',
            'base_fija_dia'               => 'nullable|numeric|min:0',
            'porcentaje_comision_default' => 'nullable|numeric|min:0|max:100',
        ]);

        $cliente = Persona::create([
            'tipo_persona'                => $request->type ?? 'cliente',
            'nombre'                      => $request->name,
            'telefono'                    => $request->phone,
            'mail'                        => $request->email ?? '',
            'estado'                      => 'Activo',
            'id_local'                    => $local->id,
            'esquema_liquidacion'         => $request->esquema_liquidacion ?? 'comision_pura',
            'base_fija_dia'               => $request->base_fija_dia ?? 0,
            'porcentaje_comision_default' => $request->porcentaje_comision_default ?? 0,
        ]);

        return response()->json([
            'message' => 'Cliente creado',
            'client'  => $this->formatCliente($cliente),
        ], 201);
    }

    /**
     * PUT /api/clientes-pos/{id}
     */
    public function update(Request $request, $id)
    {
        $local   = $this->getLocal();
        $cliente = Persona::where('id_local', $local?->id)->findOrFail($id);

        $request->validate([
            'name'                        => 'required|string|max:255',
            'phone'                       => 'required|string|max:50',
            'email'                       => 'nullable|email',
            'esquema_liquidacion'         => 'nullable|string|in:base_diaria,comision_pura,sueldo_fijo,manual',
            'base_fija_dia'               => 'nullable|numeric|min:0',
            'porcentaje_comision_default' => 'nullable|numeric|min:0|max:100',
        ]);

        $data = [
            'nombre'   => $request->name,
            'telefono' => $request->phone,
            'mail'     => $request->email,
        ];

        if ($request->has('esquema_liquidacion')) {
            $data['esquema_liquidacion'] = $request->esquema_liquidacion;
        }
        if ($request->has('base_fija_dia')) {
            $data['base_fija_dia'] = $request->base_fija_dia ?? 0;
        }
        if ($request->has('porcentaje_comision_default')) {
            $data['porcentaje_comision_default'] = $request->porcentaje_comision_default ?? 0;
        }

        $cliente->update($data);

        return response()->json([
            'message' => 'Cliente actualizado',
            'client'  => $this->formatCliente($cliente->refresh()),
        ]);
    }

    /**
     * DELETE /api/clientes-pos/{id}
     */
    public function destroy($id)
    {
        $local   = $this->getLocal();
        $cliente = Persona::where('id_local', $local?->id)->findOrFail($id);

        $tieneDeuda = Venta::where('idcliente', $cliente->idpersona)
            ->where('saldo', '>', 0)
            ->exists();

        if ($tieneDeuda) {
            return response()->json([
                'message' => 'No se puede eliminar porque tiene una deuda o saldo pendiente registrado.',
            ], 422);
        }

        $cliente->delete();

        return response()->json([
            'message' => 'Persona eliminada exitosamente',
        ]);
    }

    /**
     * POST /api/clientes-pos/{id}/pago
     * Registra un pago distribuido entre las ventas pendientes del cliente
     */
    public function registrarPago(Request $request, $id)
    {
        $local   = $this->getLocal();
        $cliente = Persona::where('id_local', $local?->id)->findOrFail($id);

        $request->validate([
            'monto'               => 'required|numeric|min:0.01',
            'descripcion'         => 'nullable|string|max:255',
            'paymentMethod'       => 'nullable|string|in:efectivo,transferencia,mixto',
            'tipo_pago'           => 'nullable|string|in:efectivo,transferencia,mixto',
            'monto_efectivo'      => 'nullable|numeric|min:0',
            'monto_transferencia' => 'nullable|numeric|min:0',
            'target_ids'          => 'nullable|array',
            'target_ids.*'        => 'string',
        ]);

        $tipoPago = $request->input('paymentMethod') ?? $request->input('tipo_pago') ?? 'efectivo';
        $esMixto  = $tipoPago === 'mixto';
        $montoEf  = $esMixto ? round((float) $request->input('monto_efectivo', 0), 2) : 0;
        $montoTr  = $esMixto ? round((float) $request->input('monto_transferencia', 0), 2) : 0;

        if ($esMixto && ($montoEf + $montoTr) <= 0) {
            return response()->json(['message' => 'Ingresá al menos un monto en efectivo o transferencia.'], 422);
        }

        $montoTotal = $esMixto ? round($montoEf + $montoTr, 2) : round((float) $request->monto, 2);

        $crearIngresosPago = function (string $tipoIngreso, string $descripcionBase) use ($esMixto, $montoEf, $montoTr, $montoTotal, $tipoPago, $cliente, $local) {
            if ($esMixto) {
                if ($montoEf > 0) {
                    Ingreso::create([
                        'idpersona'    => $cliente->idpersona,
                        'monto'        => $montoEf,
                        'tipo_pago'    => 'efectivo',
                        'tipo_ingreso' => $tipoIngreso,
                        'descripcion'  => $descripcionBase . ($montoTr > 0 ? ' (Efectivo)' : ''),
                        'saldo'        => 0,
                        'estado'       => 'activo',
                        'id_local'     => $local->id,
                    ]);
                }
                if ($montoTr > 0) {
                    Ingreso::create([
                        'idpersona'    => $cliente->idpersona,
                        'monto'        => $montoTr,
                        'tipo_pago'    => 'transferencia',
                        'tipo_ingreso' => $tipoIngreso,
                        'descripcion'  => $descripcionBase . ($montoEf > 0 ? ' (Transf.)' : ''),
                        'saldo'        => 0,
                        'estado'       => 'activo',
                        'id_local'     => $local->id,
                    ]);
                }
            } else {
                Ingreso::create([
                    'idpersona'    => $cliente->idpersona,
                    'monto'        => $montoTotal,
                    'tipo_pago'    => $tipoPago,
                    'tipo_ingreso' => $tipoIngreso,
                    'descripcion'  => $descripcionBase,
                    'saldo'        => 0,
                    'estado'       => 'activo',
                    'id_local'     => $local->id,
                ]);
            }
        };

        // Ventas y Servicios a cuenta con saldo pendiente
        $targetIds = collect($request->input('target_ids', []))
            ->map(fn($id) => (string) $id)
            ->filter()
            ->values();

        $ventasQuery = Venta::where('idcliente', $cliente->idpersona)
            ->where('saldo', '>', 0);

        $serviciosQuery = Ingreso::where('idpersona', $cliente->idpersona)
            ->where('tipo_pago', 'cuenta_corriente')
            ->where('saldo', '>', 0);

        if ($targetIds->isNotEmpty()) {
            $ventaTargetIds = $targetIds
                ->filter(fn($id) => !str_starts_with($id, 'SRV-'))
                ->map(fn($id) => (int) $id)
                ->filter(fn($id) => $id > 0)
                ->values();

            $servicioTargetIds = $targetIds
                ->filter(fn($id) => str_starts_with($id, 'SRV-'))
                ->map(fn($id) => (int) substr($id, 4))
                ->filter(fn($id) => $id > 0)
                ->values();

            $ventasPendientes = $ventaTargetIds->isNotEmpty()
                ? $ventasQuery->whereIn('id', $ventaTargetIds)->get()
                : collect();

            $serviciosPendientes = $servicioTargetIds->isNotEmpty()
                ? $serviciosQuery->whereIn('id_ingreso', $servicioTargetIds)->get()
                : collect();
        } else {
            $ventasPendientes = $ventasQuery->get();
            $serviciosPendientes = $serviciosQuery->get();
        }

        if ($ventasPendientes->isEmpty() && $serviciosPendientes->isEmpty()) {
            DB::beginTransaction();
            try {
                $cliente->saldo_favor = round(($cliente->saldo_favor ?? 0) + $montoTotal, 2);
                $cliente->save();

                $descSaldo = 'Carga de saldo a favor';
                if (!empty($request->descripcion)) {
                    $descSaldo .= ' - ' . $request->descripcion;
                }
                $descSaldo .= " ({$cliente->nombre})";

                $crearIngresosPago('saldo_favor', $descSaldo);

                DB::commit();

                return response()->json([
                    'message'         => 'Monto cargado como saldo a favor del cliente',
                    'client'          => $this->formatCliente($cliente->refresh()),
                    'ventasAfectadas' => [],
                ], 201);
            } catch (\Exception $e) {
                DB::rollBack();
                return response()->json(['message' => 'Error al registrar saldo a favor', 'error' => $e->getMessage()], 500);
            }
        }

        DB::beginTransaction();
        try {
            $montoRestante  = $montoTotal;
            $itemsAfectados = [];

            // Unir deudas ordenadas por fecha más antigua primero
            $deudas = collect();
            foreach ($ventasPendientes as $v) {
                $deudas->push((object)[
                    'tipo'       => 'venta',
                    'model'      => $v,
                    'created_at' => $v->created_at,
                    'saldo'      => (float) $v->saldo,
                ]);
            }
            foreach ($serviciosPendientes as $s) {
                $deudas->push((object)[
                    'tipo'       => 'servicio',
                    'model'      => $s,
                    'created_at' => $s->created_at,
                    'saldo'      => (float) $s->saldo,
                ]);
            }
            $deudas = $deudas->sortBy('created_at')->values();

            foreach ($deudas as $item) {
                if ($montoRestante <= 0) break;

                $aAplicar = min($montoRestante, $item->saldo);
                if ($item->tipo === 'venta') {
                    $venta = $item->model;
                    // Solo descontamos el saldo pendiente; NO sumamos a $venta->pago
                    // porque el cobro posterior ya entra como Ingreso (cobro_deuda) y evita duplicar en Caja.
                    $venta->saldo = round($venta->saldo - $aAplicar, 2);
                    $venta->save();
                    $itemsAfectados[] = [
                        'tipo'          => 'venta',
                        'id'            => $venta->id,
                        'aplicado'      => $aAplicar,
                        'saldoRestante' => $venta->saldo,
                    ];
                } else {
                    $servicio = $item->model;
                    $servicio->saldo = round($servicio->saldo - $aAplicar, 2);
                    $servicio->save();
                    $itemsAfectados[] = [
                        'tipo'          => 'servicio',
                        'id'            => $servicio->id_ingreso,
                        'aplicado'      => $aAplicar,
                        'saldoRestante' => $servicio->saldo,
                    ];
                }
                $montoRestante = round($montoRestante - $aAplicar, 2);
            }

            // Si sobró dinero del pago, se guarda automáticamente como saldo a favor del cliente
            if ($montoRestante > 0) {
                $cliente->saldo_favor = round(($cliente->saldo_favor ?? 0) + $montoRestante, 2);
                $cliente->save();
            }

            // Registrar el ingreso (pago recibido en efectivo/transferencia/mixto)
            $descCustom = trim($request->descripcion ?? '');
            $descPago = 'Pago de deuda';
            if (!empty($descCustom)) {
                $descLower = strtolower($descCustom);
                if (str_contains($descLower, 'pago') || str_contains($descLower, 'cobro') || str_contains($descLower, 'deuda')) {
                    $descPago = $descCustom;
                } else {
                    $descPago .= " ({$descCustom})";
                }
            }
            $descPago .= " - {$cliente->nombre}";
            if ($montoRestante > 0) {
                $descPago .= " (excedente de \${$montoRestante} como saldo a favor)";
            }

            $crearIngresosPago('cobro_deuda', $descPago);

            DB::commit();

            return response()->json([
                'message'         => 'Pago registrado exitosamente',
                'client'          => $this->formatCliente($cliente->refresh()),
                'ventasAfectadas' => $itemsAfectados,
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Error', 'error' => $e->getMessage()], 500);
        }
    }

    /**
     * POST /api/clientes-pos/{id}/saldo-favor
     * Carga saldo a favor directamente a la cuenta del cliente y registra el ingreso en caja
     */
    public function cargarSaldoFavor(Request $request, $id)
    {
        $local   = $this->getLocal();
        $cliente = Persona::where('id_local', $local?->id)->findOrFail($id);

        $request->validate([
            'amount'      => 'required|numeric|min:0.01',
            'tipo_pago'   => 'nullable|string|in:efectivo,transferencia,tarjeta,otro',
            'description' => 'nullable|string|max:255',
        ]);

        $monto    = (float) $request->amount;
        $tipoPago = $request->input('tipo_pago', 'efectivo');
        $notaDesc = $request->input('description');
        $desc     = $notaDesc ? "Carga de saldo a favor: {$notaDesc}" : "Carga de saldo a favor: {$cliente->nombre}";

        DB::beginTransaction();
        try {
            $cliente->saldo_favor = round(($cliente->saldo_favor ?? 0) + $monto, 2);
            $cliente->save();

            // Registrar ingreso en caja
            Ingreso::create([
                'idpersona'    => $cliente->idpersona,
                'monto'        => $monto,
                'tipo_pago'    => $tipoPago,
                'tipo_ingreso' => 'saldo_favor',
                'descripcion'  => $desc,
                'saldo'        => 0,
                'estado'       => 'activo',
                'id_local'     => $local->id,
            ]);

            DB::commit();

            return response()->json([
                'message' => 'Saldo a favor cargado exitosamente',
                'client'  => $this->formatCliente($cliente->refresh()),
            ], 200);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Error al cargar saldo a favor', 'error' => $e->getMessage()], 500);
        }
    }

    /**
     * POST /api/clientes-pos/{id}/consumir-saldo-favor
     * Descuenta saldo a favor del cliente
     */
    public function consumirSaldoFavor(Request $request, $id)
    {
        $local   = $this->getLocal();
        $cliente = Persona::where('id_local', $local?->id)->findOrFail($id);

        $request->validate([
            'amount'      => 'required|numeric|min:0.01',
            'description' => 'nullable|string|max:255',
        ]);

        $monto = (float) $request->amount;
        $saldoActual = (float) ($cliente->saldo_favor ?? 0);

        if ($saldoActual < $monto) {
            return response()->json(['message' => 'El cliente no posee suficiente saldo a favor'], 422);
        }

        DB::beginTransaction();
        try {
            $cliente->saldo_favor = round($saldoActual - $monto, 2);
            $cliente->save();

            DB::commit();

            return response()->json([
                'message' => 'Saldo a favor aplicado exitosamente',
                'client'  => $this->formatCliente($cliente->refresh()),
            ], 200);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Error al aplicar saldo a favor', 'error' => $e->getMessage()], 500);
        }
    }

    /**
     * POST /api/clientes-pos/{id}/transacciones
     * Registra una deuda manual en la cuenta corriente del cliente
     */
    public function createTransaction(Request $request, $id)
    {
        $local   = $this->getLocal();
        $cliente = Persona::where('id_local', $local?->id)->findOrFail($id);

        $request->validate([
            'amount'      => 'required|numeric|min:0.01',
            'description' => 'nullable|string',
        ]);

        DB::beginTransaction();
        try {
            // Creamos una Venta para representar esta deuda manual
            $venta = Venta::create([
                'idcliente'     => $cliente->idpersona,
                'tipo_venta'    => 'mostrador',
                'total_venta'   => $request->amount,
                'pago'          => 0,
                'saldo'         => $request->amount,
                'forma_de_pago' => 'cuenta_corriente',
                'estado'        => 'Activo',
                'id_local'      => $local->id,
            ]);

            // Creamos un detalle ficticio con el monto total para que se muestre en el historial
            try {
                $articuloId = \App\Models\Articulo::where('id_local', $local->id)->value('idarticulo');
                $detalleData = [
                    'idventa'              => $venta->id,
                    'cantidad'             => 1,
                    'precio_venta'         => $request->amount,
                    'estado'               => 'Activo',
                    'descripcion_variante' => $request->description ?? 'Servicio / Deuda a cuenta',
                ];
                if ($articuloId) {
                    $detalleData['idarticulo'] = $articuloId;
                }
                \App\Models\DetalleVenta::create($detalleData);
            } catch (\Exception $eDet) {
                \Illuminate\Support\Facades\Log::warning('DetalleVenta manual omitido: ' . $eDet->getMessage());
            }

            DB::commit();

            return response()->json([
                'message' => 'Deuda manual registrada',
                'client'  => $this->formatCliente($cliente->refresh()),
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Error', 'error' => $e->getMessage()], 500);
        }
    }

    /**
     * POST /api/clientes-pos/{id}/pagar-comision
     * Registra el pago de comisiÃ³n / liquidaciÃ³n a un empleado y crea la Salida en Caja
     */
    public function pagarComision(Request $request, $id)
    {
        $local = $this->getLocal();
        $empleado = Persona::where('id_local', $local?->id)
            ->where('tipo_persona', 'empleado')
            ->findOrFail($id);

        $request->validate([
            'monto'                => 'required|numeric|min:0.01',
            'tipo_pago'            => 'nullable|string',
            'descripcion'          => 'nullable|string|max:255',
            'esquema_liquidacion'  => 'nullable|string|in:base_diaria,comision_pura,sueldo_fijo,manual',
            'base_fija_dia'        => 'nullable|numeric|min:0',
            'porcentaje_comision'  => 'nullable|numeric|min:0|max:100',
            'guardar_como_default' => 'nullable|boolean',
        ]);

        $monto = (float) $request->monto;
        $descripcion = $request->descripcion ?: "Liquidación {$empleado->nombre}";

        if ($request->boolean('guardar_como_default')) {
            $empleado->update([
                'esquema_liquidacion' => $request->esquema_liquidacion ?? 'comision_pura',
                'base_fija_dia' => $request->base_fija_dia ?? 0,
                'porcentaje_comision_default' => $request->porcentaje_comision ?? 0,
            ]);
        }

        DB::beginTransaction();
        try {
            $salida = \App\Models\Salida::create([
                'idpersona'   => $empleado->idpersona,
                'tipo_salida' => 'comision',
                'monto'       => $monto,
                'tipo_pago'   => $request->tipo_pago ?? 'efectivo',
                'descripcion' => $descripcion,
                'saldo'       => 0,
                'estado'      => 'activo',
                'id_local'    => $local->id,
            ]);

            DB::commit();

            return response()->json([
                'message' => 'ComisiÃ³n liquidada y salida registrada en caja exitosamente',
                'client'  => $this->formatCliente($empleado->refresh()),
                'salida'  => $salida,
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Error al registrar salida', 'error' => $e->getMessage()], 500);
        }
    }

    private function formatCliente(Persona $c): array
    {
        $user = Auth::user();
        $isFinanciera = str_starts_with($user->role->name ?? '', 'financiera');

        // â”€â”€ Si es empleado/personal: mostrar actividad profesional, cortes y servicios â”€â”€
        if ($c->tipo_persona === 'empleado') {
            $serviciosAsignados = $c->servicios()
                ->get(['servicios.idservicio', 'servicios.nombre', 'servicios.precio', 'servicios.duracion']);
            $serviciosIds = $serviciosAsignados->pluck('idservicio')->toArray();

            $hoy = request('fecha') ?: \Carbon\Carbon::today('America/Argentina/Buenos_Aires')->toDateString();

            // Buscar todos los detalles de turnos de hoy que correspondan a este empleado
            $detallesHoy = \App\Models\DetallePedido::with(['pedido', 'servicio'])
                ->whereHas('pedido', function ($q) use ($hoy) {
                    $q->where(function ($sub) use ($hoy) {
                        $sub->whereDate('fecha_servicio', $hoy)
                            ->orWhere(function ($s) use ($hoy) {
                                $s->whereNull('fecha_servicio')->whereDate('created_at', $hoy);
                            });
                    })->whereIn('estado_atencion', ['completado']);
                })
                ->where(function ($q) use ($c, $serviciosIds) {
                    $q->where('id_empleado', $c->idpersona)
                      ->orWhere(function ($sub) use ($serviciosIds) {
                          $sub->whereNull('id_empleado')
                              ->whereIn('idservicio', $serviciosIds);
                      });
                })
                ->get();

            $cortesHoy = $detallesHoy->count();
            $recaudadoHoy = (float) $detallesHoy->sum(function ($d) {
                return (float) ($d->subtotal ?? $d->precio_unitario ?? $d->servicio?->precio ?? 0);
            });

            // Desglose de ingresos cobrados en caja para este empleado hoy
            $empCount = \App\Models\Persona::where('id_local', $c->id_local)
                ->whereIn('tipo_persona', ['empleado', 'instructor', 'staff'])
                ->count();

            $ingresosHoy = \App\Models\Ingreso::where('id_local', $c->id_local)
                ->whereDate('created_at', $hoy)
                ->where(function ($q) use ($c, $empCount) {
                    $q->where('descripcion', 'LIKE', '%(por ' . $c->nombre . ')%');
                    if ($empCount <= 1) {
                        $q->orWhere('descripcion', 'LIKE', 'Cobro de turno:%');
                    }
                })
                ->get();

            $efectivoHoy = (float) $ingresosHoy->whereIn('tipo_pago', ['efectivo', null])->sum('monto');
            $transferenciaHoy = (float) $ingresosHoy->where('tipo_pago', 'transferencia')->sum('monto');
            $totalIngresosStaff = $efectivoHoy + $transferenciaHoy;

            if ($totalIngresosStaff > 0) {
                $recaudadoHoy = $totalIngresosStaff;
            } elseif ($recaudadoHoy > 0 && $efectivoHoy == 0 && $transferenciaHoy == 0) {
                $efectivoHoy = $recaudadoHoy;
            }

            $historialServicios = \App\Models\DetallePedido::with(['pedido', 'servicio'])
                ->where(function ($q) use ($c, $serviciosIds) {
                    $q->where('id_empleado', $c->idpersona)
                      ->orWhere(function ($sub) use ($serviciosIds) {
                          $sub->whereNull('id_empleado')
                              ->whereIn('idservicio', $serviciosIds);
                      });
                })
                ->whereHas('pedido')
                ->orderByDesc('id')
                ->take(30)
                ->get()
                ->map(fn($d) => [
                    'id'             => (string) $d->id,
                    'servicioNombre' => $d->servicio?->nombre ?? 'Servicio',
                    'clienteNombre'  => $d->pedido?->nombre_cliente ?? 'Cliente mostrador',
                    'monto'          => (float) ($d->subtotal ?? $d->precio_unitario ?? $d->servicio?->precio ?? 0),
                    'estado'         => $d->pedido?->estado_atencion ?? $d->pedido?->estado ?? 'completado',
                    'createdAt'      => $d->pedido?->fecha_servicio ?? $d->created_at?->toISOString(),
                ]);

            $liquidaciones = \App\Models\Salida::where('idpersona', $c->idpersona)
                ->orderByDesc('created_at')
                ->take(30)
                ->get()
                ->map(fn($s) => [
                    'id'          => (string) $s->idsalida,
                    'monto'       => (float) $s->monto,
                    'descripcion' => $s->descripcion,
                    'createdAt'   => $s->created_at?->toISOString(),
                ]);

            if (empty($c->token_staff)) {
                $c->token_staff = Str::random(32);
                $c->save();
            }

            return [
                'id'                  => (string) $c->idpersona,
                'name'                => $c->nombre,
                'phone'               => $c->telefono ?? '',
                'type'                => 'empleado',
                'token_staff'         => $c->token_staff,
                'balance'             => 0,
                'cortes_hoy'          => $cortesHoy,
                'recaudado_hoy'       => $recaudadoHoy,
                'efectivo_hoy'        => $efectivoHoy,
                'transferencia_hoy'   => $transferenciaHoy,
                'esquema_liquidacion' => $c->esquema_liquidacion ?? 'comision_pura',
                'base_fija_dia'       => (float) ($c->base_fija_dia ?? 0),
                'porcentaje_comision_default' => (float) ($c->porcentaje_comision_default ?? 50),
                'servicios_asignados' => $serviciosAsignados,
                'historial_servicios' => $historialServicios,
                'ventas'              => [],
                'pagos'               => $liquidaciones,
                'transactions'        => [],
            ];
        }

        if ($isFinanciera) {
            $totalDeuda = \App\Models\Credito::where('idpersona', $c->idpersona)
                ->where('saldo_pendiente', '>', 0)
                ->sum('saldo_pendiente');

            $balance = -((float) $totalDeuda);

            $creditos = \App\Models\Credito::with(['plan'])
                ->where('idpersona', $c->idpersona)
                ->orderByDesc('created_at')
                ->get()
                ->map(fn($cr) => [
                    'id' => $cr->id,
                    'monto_aprobado' => (float) $cr->monto_aprobado,
                    'total_a_pagar' => (float) $cr->total_a_pagar,
                    'saldo_pendiente' => (float) $cr->saldo_pendiente,
                    'estado' => $cr->estado,
                    'fecha_otorgamiento' => $cr->fecha_otorgamiento?->toDateString(),
                    'plan_nombre' => $cr->plan ? $cr->plan->nombre : '',
                ]);

            $pagos = Ingreso::where('idpersona', $c->idpersona)
                ->orderByDesc('created_at')
                ->take(20)
                ->get()
                ->map(fn($i) => [
                    'id'          => (string) $i->id_ingreso,
                    'monto'       => (float) $i->monto,
                    'descripcion' => $i->descripcion,
                    'createdAt'   => $i->created_at?->toISOString(),
                ]);

            return [
                'id'           => (string) $c->idpersona,
                'name'         => $c->nombre,
                'phone'        => $c->telefono ?? '',
                'balance'      => (float) $balance,
                'ventas'       => [],
                'creditos'     => $creditos,
                'pagos'        => $pagos,
                'transactions' => [],
            ];
        }

        // Deuda total: suma de saldos pendientes en ventas a cuenta + servicios a cuenta
        $deudaVentas = (float) Venta::where('idcliente', $c->idpersona)
            ->where('saldo', '>', 0)
            ->sum('saldo');
        $deudaServicios = (float) Ingreso::where('idpersona', $c->idpersona)
            ->where('tipo_pago', 'cuenta_corriente')
            ->where('saldo', '>', 0)
            ->sum('saldo');
        $totalDeuda = $deudaVentas + $deudaServicios;

        $saldoFavor = (float) ($c->saldo_favor ?? 0);

        // Balance: si tiene deuda es negativo (-$totalDeuda), si no tiene deuda y tiene saldo a favor es positivo (+$saldoFavor)
        $balance = $totalDeuda > 0 ? -((float) $totalDeuda) : $saldoFavor;

        // Todas las ventas del cliente (historial de ventas de productos)
        $ventas = Venta::with(['detalles.producto', 'detalles.variantesArticulos'])
            ->where('idcliente', $c->idpersona)
            ->orderByDesc('created_at')
            ->take(30)
            ->get()
            ->map(fn($v) => [
                'id'          => (string) $v->id,
                'total'       => (float) $v->total_venta,
                'pago'        => (float) $v->pago,
                'saldo'       => (float) $v->saldo,
                'formaDePago' => $v->forma_de_pago,
                'createdAt'   => $v->created_at?->toISOString(),
                'items'       => $v->detalles->map(function($d) {
                    $variantName = $d->descripcion_variante ?? ($d->variantesArticulos?->descripcion_variante ?? '');
                    $nombre = $d->producto 
                        ? ($d->producto->nombre . ($variantName ? ' - ' . $variantName : '')) 
                        : ($variantName ?: 'Servicio / Venta');
                    return [
                        'productName' => $nombre,
                        'quantity'    => $d->cantidad_decimal ?? $d->cantidad ?? 1,
                        'price'       => (float) $d->precio_venta,
                    ];
                })->values()->toArray(),
            ]);

        // Servicios a cuenta (deudas de turnos/servicios)
        $serviciosCuenta = Ingreso::where('idpersona', $c->idpersona)
            ->where('tipo_pago', 'cuenta_corriente')
            ->orderByDesc('created_at')
            ->take(30)
            ->get()
            ->map(fn($ing) => [
                'id'          => 'SRV-' . $ing->id_ingreso,
                'total'       => (float) $ing->monto,
                'pago'        => (float) max(0, round($ing->monto - $ing->saldo, 2)),
                'saldo'       => (float) $ing->saldo,
                'formaDePago' => 'cuenta_corriente',
                'createdAt'   => $ing->created_at?->toISOString(),
                'items'       => [
                    [
                        'productName' => $ing->descripcion ?: 'Servicio a cuenta',
                        'quantity'    => 1,
                        'price'       => (float) $ing->monto,
                    ]
                ],
            ]);

        $todasLasVentas = $ventas->concat($serviciosCuenta)->sortByDesc('createdAt')->values();

        // Pagos recibidos registrados (ingresos cobrados, excluyendo deudas pendientes 'cuenta_corriente')
        $pagos = Ingreso::where('idpersona', $c->idpersona)
            ->where(function($q) {
                $q->where('tipo_pago', '!=', 'cuenta_corriente')
                  ->orWhereNull('tipo_pago');
            })
            ->orderByDesc('created_at')
            ->take(20)
            ->get()
            ->map(fn($i) => [
                'id'          => (string) $i->id_ingreso,
                'monto'       => (float) $i->monto,
                'descripcion' => $i->descripcion,
                'createdAt'   => $i->created_at?->toISOString(),
            ]);

        return [
            'id'           => (string) $c->idpersona,
            'name'         => $c->nombre,
            'phone'        => $c->telefono ?? '',
            'type'         => $c->tipo_persona ?? 'cliente',
            'balance'      => (float) $balance,
            'saldo_favor'  => (float) $saldoFavor,
            'ventas'       => $todasLasVentas,
            'pagos'        => $pagos,
            // legacy: transactions vacÃ­o para no romper nada
            'transactions' => [],
        ];
    }

    /**
     * GET /api/clientes-pos/{id}/cortes
     * Obtener listado de cortes/atenciones de un empleado con filtrado de fechas y paginaciÃ³n
     */
    public function getCortesEmpleado($id, Request $request)
    {
        $local = $this->getLocal();
        $empleado = Persona::findOrFail($id);
        $localId = $local?->id ?? $empleado->id_local;

        $serviciosIds = $empleado->servicios()->pluck('servicios.idservicio')->toArray();

        $rango = $request->query('rango', 'hoy'); // 'hoy', 'ayer', 'semana', 'mes', 'todos', 'custom'
        $fechaDesde = $request->query('fecha_desde');
        $fechaHasta = $request->query('fecha_hasta');
        $page = max(1, (int) $request->query('page', 1));
        $limit = max(1, min(100, (int) $request->query('limit', 15)));

        $query = \App\Models\DetallePedido::with(['pedido', 'servicio'])
            ->where(function ($q) use ($empleado, $serviciosIds) {
                $q->where('id_empleado', $empleado->idpersona)
                  ->orWhere(function ($sub) use ($serviciosIds) {
                      $sub->whereNull('id_empleado')
                          ->whereIn('idservicio', $serviciosIds);
                  });
            })
            ->whereHas('pedido', function ($q) use ($localId) {
                if ($localId) {
                    $q->where('id_local', $localId);
                }
                $q->whereIn('estado_atencion', ['completado']);
            });

        // Filtrado por fecha
        $tz = 'America/Argentina/Buenos_Aires';
        $ahora = \Carbon\Carbon::now($tz);

        if ($rango === 'hoy') {
            $hoy = $ahora->toDateString();
            $query->whereHas('pedido', fn($q) => $q->where(fn($sub) => 
                $sub->whereDate('fecha_servicio', $hoy)
                    ->orWhere(fn($s2) => $s2->whereNull('fecha_servicio')->whereDate('created_at', $hoy))
            ));
        } elseif ($rango === 'ayer') {
            $ayer = $ahora->copy()->subDay()->toDateString();
            $query->whereHas('pedido', fn($q) => $q->where(fn($sub) => 
                $sub->whereDate('fecha_servicio', $ayer)
                    ->orWhere(fn($s2) => $s2->whereNull('fecha_servicio')->whereDate('created_at', $ayer))
            ));
        } elseif ($rango === 'semana') {
            $inicioSemana = $ahora->copy()->startOfWeek()->toDateString();
            $finSemana = $ahora->copy()->endOfWeek()->toDateString();
            $query->whereHas('pedido', fn($q) => $q->where(fn($sub) => 
                $sub->whereBetween('fecha_servicio', [$inicioSemana, $finSemana])
                    ->orWhere(fn($s2) => $s2->whereNull('fecha_servicio')->whereBetween('created_at', [$inicioSemana . ' 00:00:00', $finSemana . ' 23:59:59']))
            ));
        } elseif ($rango === 'mes') {
            $inicioMes = $ahora->copy()->startOfMonth()->toDateString();
            $finMes = $ahora->copy()->endOfMonth()->toDateString();
            $query->whereHas('pedido', fn($q) => $q->where(fn($sub) => 
                $sub->whereBetween('fecha_servicio', [$inicioMes, $finMes])
                    ->orWhere(fn($s2) => $s2->whereNull('fecha_servicio')->whereBetween('created_at', [$inicioMes . ' 00:00:00', $finMes . ' 23:59:59']))
            ));
        } elseif ($rango === 'custom') {
            if ($fechaDesde) {
                $hasta = $fechaHasta ?: $fechaDesde;
                $query->whereHas('pedido', fn($q) => $q->where(fn($sub) => 
                    $sub->whereBetween('fecha_servicio', [$fechaDesde, $hasta])
                        ->orWhere(fn($s2) => $s2->whereNull('fecha_servicio')->whereBetween('created_at', [$fechaDesde . ' 00:00:00', $hasta . ' 23:59:59']))
                ));
            } else {
                $hoy = $ahora->toDateString();
                $query->whereHas('pedido', fn($q) => $q->where(fn($sub) => 
                    $sub->whereDate('fecha_servicio', $hoy)
                        ->orWhere(fn($s2) => $s2->whereNull('fecha_servicio')->whereDate('created_at', $hoy))
                ));
            }
        }

        // Totales del período seleccionado (sin paginar)
        $detallesTotal = (clone $query)->get();
        $totalCortes = $detallesTotal->count();
        $totalRecaudado = (float) $detallesTotal->sum(function ($d) {
            return (float) ($d->subtotal ?? $d->precio_unitario ?? $d->servicio?->precio ?? 0);
        });

        $diasTrabajados = $detallesTotal->map(function ($d) use ($tz) {
            $fecha = $d->pedido?->fecha_servicio;
            if (!$fecha && $d->pedido?->created_at) {
                $fecha = \Carbon\Carbon::parse($d->pedido->created_at)->setTimezone($tz)->toDateString();
            }
            if (!$fecha && $d->created_at) {
                $fecha = \Carbon\Carbon::parse($d->created_at)->setTimezone($tz)->toDateString();
            }
            return $fecha ? \Carbon\Carbon::parse($fecha)->toDateString() : null;
        })->filter()->filter(function ($date) use ($fechaDesde, $fechaHasta, $rango, $ahora) {
            if ($rango === 'custom' && $fechaDesde) {
                $hasta = $fechaHasta ?: $fechaDesde;
                return $date >= $fechaDesde && $date <= $hasta;
            }
            if ($rango === 'hoy') {
                return $date === $ahora->toDateString();
            }
            if ($rango === 'ayer') {
                return $date === $ahora->copy()->subDay()->toDateString();
            }
            return true;
        })->unique()->count();

        // Desglose por método de pago de caja (Efectivo y Transferencia)
        $empCount = Persona::where('id_local', $localId)
            ->whereIn('tipo_persona', ['empleado', 'instructor', 'staff'])
            ->count();

        $ingresosQuery = \App\Models\Ingreso::where('id_local', $localId)
            ->where(function ($q) use ($empleado, $empCount) {
                $q->where('descripcion', 'LIKE', '%(por ' . $empleado->nombre . ')%');
                if ($empCount <= 1) {
                    $q->orWhere('descripcion', 'LIKE', 'Cobro de turno:%');
                }
            });

        if ($rango === 'hoy') {
            $ingresosQuery->whereDate('created_at', $hoy);
        } elseif ($rango === 'ayer') {
            $ingresosQuery->whereDate('created_at', $ayer);
        } elseif ($rango === 'semana') {
            $ingresosQuery->whereBetween('created_at', [$inicioSemana . ' 00:00:00', $finSemana . ' 23:59:59']);
        } elseif ($rango === 'mes') {
            $ingresosQuery->whereBetween('created_at', [$inicioMes . ' 00:00:00', $finMes . ' 23:59:59']);
        } elseif ($rango === 'custom') {
            if ($fechaDesde) {
                $hasta = $fechaHasta ?: $fechaDesde;
                $ingresosQuery->whereBetween('created_at', [$fechaDesde . ' 00:00:00', $hasta . ' 23:59:59']);
            } else {
                $ingresosQuery->whereDate('created_at', $hoy);
            }
        }

        $ingresosEmpleado = $ingresosQuery->get();
        $totalEfectivo = (float) $ingresosEmpleado->whereIn('tipo_pago', ['efectivo', null])->sum('monto');
        $totalTransferencia = (float) $ingresosEmpleado->where('tipo_pago', 'transferencia')->sum('monto');
        $totalIngresosStaff = $totalEfectivo + $totalTransferencia;

        if ($totalIngresosStaff > 0) {
            $totalRecaudado = $totalIngresosStaff;
        } elseif ($totalRecaudado > 0 && $totalEfectivo == 0 && $totalTransferencia == 0) {
            $totalEfectivo = $totalRecaudado;
        }

        // Paginación
        $cortes = $query->orderByDesc('id')
            ->skip(($page - 1) * $limit)
            ->take($limit)
            ->get()
            ->map(fn($d) => [
                'id'             => (string) $d->id,
                'servicioNombre' => $d->servicio?->nombre ?? 'Servicio',
                'clienteNombre'  => $d->pedido?->nombre_cliente ?? 'Cliente mostrador',
                'monto'          => (float) ($d->subtotal ?? $d->precio_unitario ?? $d->servicio?->precio ?? 0),
                'estado'         => $d->pedido?->estado_atencion ?? $d->pedido?->estado ?? 'completado',
                'createdAt'      => $d->pedido?->fecha_servicio ?? $d->created_at?->toISOString(),
            ]);

        $hasMore = ($page * $limit) < $totalCortes;

        return response()->json([
            'cortes'              => $cortes,
            'total_cortes'        => $totalCortes,
            'total_recaudado'     => $totalRecaudado,
            'total_efectivo'      => $totalEfectivo,
            'total_transferencia' => $totalTransferencia,
            'dias_trabajados'     => $diasTrabajados,
            'page'                => $page,
            'limit'               => $limit,
            'has_more'            => $hasMore,
        ]);
    }

    /**
     * POST /api/clientes-pos/{id}/regenerar-token-staff
     * Genera un nuevo token_staff para revocar el link anterior de un empleado/repartidor.
     */
    public function regenerarTokenStaff($id)
    {
        $local = $this->getLocal();
        if (!$local) {
            return response()->json(['message' => 'No tenés un local asignado.'], 403);
        }

        $empleado = Persona::where('id_local', $local->id)
            ->whereIn('tipo_persona', ['empleado', 'instructor', 'staff'])
            ->findOrFail($id);

        $empleado->token_staff = Str::random(32);
        $empleado->save();

        return response()->json([
            'message'     => 'Link regenerado correctamente. El link anterior quedó invalidado.',
            'token_staff' => $empleado->token_staff,
        ]);
    }
}
