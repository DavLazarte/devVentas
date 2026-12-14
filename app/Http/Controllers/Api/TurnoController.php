<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Servicio;
use App\Models\Pedido;
use App\Models\DetallePedido;
use App\Models\HorarioDisponibilidad;
use Illuminate\Support\Str;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class TurnoController extends Controller
{
    /**
     * Resuelve los servicios relacionados y empleados que atienden el servicio dado,
     * para evitar solapamientos entre distintos servicios del mismo profesional.
     */
    private function resolverServiciosYEmpleadosRelacionados($servicio): array
    {
        $servicio->load('empleados');
        $empleadosIds = $servicio->empleados->pluck('idpersona')->filter()->values()->toArray();

        $empLocal = \App\Models\Persona::where('id_local', $servicio->id_local)
            ->whereIn('tipo_persona', ['empleado', 'instructor', 'staff'])
            ->pluck('idpersona')
            ->toArray();

        // Si el servicio no tiene empleados especÃ­ficos asignados en el pivot,
        // pero en el local hay un solo profesional/barbero, asumimos que Ã©l realiza todos los servicios
        if (empty($empleadosIds) && count($empLocal) === 1) {
            $empleadosIds = $empLocal;
        }

        $serviciosRelacionados = [$servicio->idservicio];
        if (!empty($empleadosIds)) {
            if (count($empLocal) <= 1) {
                // Todo el local lo maneja el mismo profesional: bloquea en todos los servicios del local
                $serviciosRelacionados = Servicio::where('id_local', $servicio->id_local)
                    ->pluck('idservicio')
                    ->toArray();
            } else {
                // Varios empleados: buscar todos los servicios que comparte alguno de sus empleados
                $sRel = Servicio::where('id_local', $servicio->id_local)
                    ->whereHas('empleados', function ($q) use ($empleadosIds) {
                        $q->whereIn('personas.idpersona', $empleadosIds);
                    })
                    ->pluck('idservicio')
                    ->toArray();
                $serviciosRelacionados = array_unique(array_merge($serviciosRelacionados, $sRel));
            }
        } else {
            // Sin empleados registrados: un solo prestador implÃ­cito (el dueÃ±o)
            $serviciosRelacionados = Servicio::where('id_local', $servicio->id_local)
                ->pluck('idservicio')
                ->toArray();
        }

        $capacidadSimultanea = max(1, count($empleadosIds));

        return [
            'empleados_ids'          => $empleadosIds,
            'servicios_relacionados' => array_values($serviciosRelacionados),
            'capacidad_simultanea'   => $capacidadSimultanea,
        ];
    }

    // 1. PÃºblica: Consultar cuÃ¡nta gente hay y hora estimada
    public function disponibilidad(Request $request, $servicioId)
    {
        $fecha = $request->query('fecha', date('Y-m-d'));
        $recursoId = $request->query('recurso_id');
        
        $servicio = Servicio::with('local')->findOrFail($servicioId);

        $cerrado = false;
        // Si de_turno existe en la base de datos y es estrictamente 0 o "0" (apagado)
        if (isset($servicio->local) && $servicio->local->de_turno !== null && (int)$servicio->local->de_turno === 0) {
            $cerrado = true;
        }

        if ($servicio->tipo_reserva === 'cola_virtual') {
            // Contar cuÃ¡ntos estÃ¡n esperando hoy
            $query = Pedido::where('tipo_pedido', 'servicio')
                ->whereDate('fecha_servicio', $fecha)
                ->whereIn('estado_atencion', ['en_espera', 'siendo_atendido'])
                ->whereHas('detalles', function ($q) use ($servicioId, $recursoId) {
                    $q->where('idservicio', $servicioId);
                    if ($recursoId) {
                        $q->where(function ($subQ) use ($recursoId) {
                            $subQ->where('recurso_id', $recursoId)
                                 ->orWhere('id_empleado', $recursoId);
                        });
                    }
                });

            $personasEnCola = $query->count();
            
            // LÃ³gica simple de estimaciÃ³n (DuraciÃ³n servicio + buffer)
            $minutosPorTurno = ($servicio->duracion ?? 30) + ($servicio->buffer_tiempo ?? 0);
            $minutosTotalesEspera = $personasEnCola * $minutosPorTurno;
            
            $horaEstimada = Carbon::now()->addMinutes($minutosTotalesEspera)->format('H:i');

            return response()->json([
                'tipo' => 'cola_virtual',
                'personas_en_cola' => $personasEnCola,
                'hora_estimada_proxima' => $horaEstimada,
                'minutos_espera' => $minutosTotalesEspera,
                'cerrado' => $cerrado
            ]);
        }

        // Si es turno fijo tradicional, devolver array de slots libres
        $slots = [];
        $duracionServicio = (int) ($servicio->duracion ?? 30);
        if ($duracionServicio <= 0) $duracionServicio = 30;
        $duracion = $duracionServicio + (int) ($servicio->buffer_tiempo ?? 0);
        if ($duracion <= 0) $duracion = 30; // Fallback mínimo
        $toleranciaCierreMin = 15; // Permite último turno antes del cierre aunque se extienda hasta +15 min sin exigir buffer final

        if ($servicio->local && !$cerrado) {
            $diaSemanaIngles = Carbon::parse($fecha, 'America/Argentina/Buenos_Aires')->englishDayOfWeek; // Ej: Monday
            $mapaDias = [
                'Monday' => 'lunes', 'Tuesday' => 'martes', 'Wednesday' => 'miercoles',
                'Thursday' => 'jueves', 'Friday' => 'viernes', 'Saturday' => 'sabado', 'Sunday' => 'domingo'
            ];
            $diaClave = $mapaDias[$diaSemanaIngles] ?? 'lunes';

            $horariosLocal = json_decode($servicio->local->horario, true);
            $siempreAbierto = $servicio->local->siempre_abierto ?? false;

            $turnosDelDia = [];
            $configDia = null;
            if ($siempreAbierto) {
                $turnosDelDia = [['apertura' => '00:00', 'cierre' => '23:59']];
            } elseif (
                is_array($horariosLocal) &&
                isset($horariosLocal['excepciones']) &&
                is_array($horariosLocal['excepciones']) &&
                array_key_exists($fecha, $horariosLocal['excepciones'])
            ) {
                // Prioridad: horario especial configurado para esta fecha puntual (ej. 24/12 horario corrido o feriado cerrado)
                $configDia = $horariosLocal['excepciones'][$fecha];
            } elseif (is_array($horariosLocal) && isset($horariosLocal[$diaClave])) {
                $configDia = $horariosLocal[$diaClave];
            }

            if (!$siempreAbierto && $configDia !== null) {
                // Formato Nuevo: { abierto: true, turnos: [{apertura: '09:00', cierre: '18:00'}] o ["09:00-18:00"] }
                if (is_array($configDia) && isset($configDia['abierto'])) {
                    if ($configDia['abierto'] && isset($configDia['turnos']) && is_array($configDia['turnos'])) {
                        foreach ($configDia['turnos'] as $t) {
                            if (is_array($t) && !empty($t['apertura']) && !empty($t['cierre'])) {
                                $turnosDelDia[] = ['apertura' => trim($t['apertura']), 'cierre' => trim($t['cierre'])];
                            } elseif (is_string($t)) {
                                $partes = explode('-', $t);
                                if (count($partes) === 2) {
                                    $turnosDelDia[] = ['apertura' => trim($partes[0]), 'cierre' => trim($partes[1])];
                                }
                            }
                        }
                    }
                }
                // Formato Viejo: ["09:00-13:00", "17:00-21:00"]
                elseif (is_array($configDia)) {
                    foreach ($configDia as $rango) {
                        if (is_string($rango)) {
                            $partes = explode('-', $rango);
                            if (count($partes) === 2) {
                                $turnosDelDia[] = ['apertura' => trim($partes[0]), 'cierre' => trim($partes[1])];
                            }
                        }
                    }
                }
                // Formato String unico: "09:00-18:00"
                elseif (is_string($configDia) && strtolower(trim($configDia)) !== 'cerrado') {
                    $partes = explode('-', $configDia);
                    if (count($partes) === 2) {
                        $turnosDelDia[] = ['apertura' => trim($partes[0]), 'cierre' => trim($partes[1])];
                    }
                }
            }

            // Resolver servicios y empleados relacionados para evitar solapamientos entre servicios del mismo profesional
            $infoRel = $this->resolverServiciosYEmpleadosRelacionados($servicio);
            $serviciosRelacionados = $infoRel['servicios_relacionados'];
            $empleadosIds = $infoRel['empleados_ids'];
            $capacidadSimultanea = $infoRel['capacidad_simultanea'];

            // Reservas existentes con su rango de duraciÃ³n
            $reservas = Pedido::with('detalles.servicio')
                ->where('tipo_pedido', 'servicio')
                ->whereDate('fecha_servicio', $fecha)
                ->whereIn('estado_atencion', ['en_espera', 'siendo_atendido', 'atendido'])
                ->whereHas('detalles', function ($q) use ($serviciosRelacionados, $empleadosIds, $recursoId) {
                    $q->where(function ($sub) use ($serviciosRelacionados, $empleadosIds) {
                        $sub->whereIn('idservicio', $serviciosRelacionados);
                        if (!empty($empleadosIds)) {
                            $sub->orWhereIn('id_empleado', $empleadosIds);
                        }
                    });
                    if ($recursoId) {
                        $q->where(function ($subQ) use ($recursoId) {
                            $subQ->where('recurso_id', $recursoId)
                                 ->orWhere('id_empleado', $recursoId);
                        });
                    }
                })
                ->whereNotNull('hora_inicio')
                ->get();

            $rangosOcupados = [];
            foreach ($reservas as $reserva) {
                if (!$reserva->hora_inicio) continue;
                $ini = Carbon::parse($fecha . ' ' . $reserva->hora_inicio, 'America/Argentina/Buenos_Aires');
                $det = $reserva->detalles->first();
                $durReserva = $duracion;
                if ($det && $det->servicio) {
                    $durReserva = ($det->servicio->duracion ?? 30) + ($det->servicio->buffer_tiempo ?? 0);
                    if ($durReserva <= 0) $durReserva = 30;
                }
                $fin = $ini->copy()->addMinutes($durReserva);
                $rangosOcupados[] = [
                    'inicio'     => $ini,
                    'fin'        => $fin,
                    'idservicio' => $det ? (int) $det->idservicio : null,
                ];
            }

            // Bloqueos de horarios inhabilitados por el administrador
            $bloqueos = \App\Models\BloqueoHorario::where('id_local', $servicio->id_local)
                ->whereDate('fecha', $fecha)
                ->where(function ($q) use ($servicioId) {
                    $q->whereNull('idservicio')->orWhere('idservicio', $servicioId);
                })
                ->get();

            $rangosBloqueados = [];
            foreach ($bloqueos as $b) {
                $bIni = Carbon::parse($fecha . ' ' . $b->hora_inicio, 'America/Argentina/Buenos_Aires');
                $bFin = Carbon::parse($fecha . ' ' . $b->hora_fin, 'America/Argentina/Buenos_Aires');
                $rangosBloqueados[] = [
                    'id'     => $b->id,
                    'inicio' => $bIni,
                    'fin'    => $bFin,
                    'motivo' => $b->motivo ?? 'Inhabilitado',
                ];
            }

            $ahora = Carbon::now('America/Argentina/Buenos_Aires');
            $esHoy = Carbon::parse($fecha, 'America/Argentina/Buenos_Aires')->isToday();

            foreach ($turnosDelDia as $turno) {
                if (empty($turno['apertura']) || empty($turno['cierre'])) continue;

                $inicioTurno = Carbon::parse($fecha . ' ' . $turno['apertura'], 'America/Argentina/Buenos_Aires');
                $finTurno = Carbon::parse($fecha . ' ' . $turno['cierre'], 'America/Argentina/Buenos_Aires');
                if ($finTurno->lte($inicioTurno)) {
                    $finTurno->addDay();
                }
                $finConTolerancia = $finTurno->copy()->addMinutes($toleranciaCierreMin);
                $currentSlot = clone $inicioTurno;

                while (
                    $currentSlot->lt($finTurno) &&
                    $currentSlot->copy()->addMinutes($duracionServicio)->lte($finConTolerancia)
                ) {
                    $slotInicio = $currentSlot->copy();
                    $slotFin = $currentSlot->copy()->addMinutes($duracion);
                    $horaStr = $slotInicio->format('H:i');
                    $esFuturo = !$esHoy || $slotInicio->gt($ahora);
                    
                    // Comprobar si solapa con turnos tomados respetando la capacidad del personal
                    // y tolerando hasta 15 min de cruce de borde cuando son servicios distintos
                    $solapadosCount = 0;
                    foreach ($rangosOcupados as $ocupado) {
                        if ($this->hayConflictoHorario(
                            $slotInicio,
                            $slotFin,
                            $ocupado['inicio'],
                            $ocupado['fin'],
                            (int) $servicio->idservicio,
                            $ocupado['idservicio'] ?? null,
                            $duracion
                        )) {
                            $solapadosCount++;
                        }
                    }
                    $solapado = $solapadosCount >= $capacidadSimultanea;

                    // Comprobar si solapa con algún horario inhabilitado/bloqueado
                    $bloqueoEncontrado = null;
                    foreach ($rangosBloqueados as $bloq) {
                        if ($slotInicio->lt($bloq['fin']) && $slotFin->gt($bloq['inicio'])) {
                            $bloqueoEncontrado = $bloq;
                            break;
                        }
                    }

                    if ($esFuturo) {
                        $slots[] = [
                            'hora'       => $horaStr,
                            'disponible' => !$solapado && is_null($bloqueoEncontrado),
                            'bloqueado'  => !is_null($bloqueoEncontrado),
                            'motivo'     => $bloqueoEncontrado ? $bloqueoEncontrado['motivo'] : null,
                            'bloqueo_id' => $bloqueoEncontrado ? $bloqueoEncontrado['id'] : null,
                        ];
                    }
                    $currentSlot->addMinutes($duracion);
                }
            }
        }

        $debug = [
            'fecha' => $fecha,
            'diaClave' => $diaClave ?? null,
            'horario_raw' => $servicio->local->horario ?? null,
            'turnosDelDia' => $turnosDelDia ?? [],
            'esHoy' => $esHoy ?? false,
            'ahora' => isset($ahora) ? $ahora->format('H:i') : null,
            'duracion' => $duracion ?? null,
            'rangosOcupados' => array_map(function($r) {
                return $r['inicio']->format('H:i') . ' - ' . $r['fin']->format('H:i');
            }, $rangosOcupados),
        ];

        \Illuminate\Support\Facades\Log::info('Turno fijo debug:', $debug);

        return response()->json([
            'tipo'     => 'turno_fijo',
            'slots'    => $slots,
            'bloqueos' => $bloqueos ?? [],
            'cerrado'  => $cerrado,
            'debug'    => $debug
        ]);
    }

    // 2. PÃºblica: Cliente reserva turno
    public function store(Request $request)
    {
        $request->validate([
            'id_local' => 'required|integer',
            'idservicio' => 'required|integer',
            'nombre_cliente' => 'required|string',
            'telefono' => 'required|string',
            'fecha_servicio' => 'required|date',
            'slot_hora' => 'nullable|string', // Cambiado a slot_hora para que coincida con el frontend
        ]);

        $servicio = Servicio::with('local')->findOrFail($request->idservicio);

        // Verificar que el local estÃ© aceptando turnos
        if (isset($servicio->local) && $servicio->local->de_turno !== null && (int)$servicio->local->de_turno === 0) {
            return response()->json([
                'success' => false,
                'error'   => 'El local no estÃ¡ aceptando turnos en este momento.'
            ], 422);
        }

        DB::beginTransaction();
        try {
            $esFijo = $servicio->tipo_reserva === 'turno_fijo';
            $miPosicion = 0;

            // Manejar si el recurso_id enviado es en realidad un empleado
            $recursoIdEnviado = $request->recurso_id;
            $empleadoFinal = null;
            $recursoFinal = null;

            if ($recursoIdEnviado) {
                $esEmpleado = \App\Models\Persona::where('id_local', $request->id_local)
                    ->whereIn('tipo_persona', ['empleado', 'instructor', 'staff'])
                    ->where('idpersona', $recursoIdEnviado)
                    ->exists();

                if ($esEmpleado) {
                    $empleadoFinal = $recursoIdEnviado;
                } else {
                    $recursoFinal = $recursoIdEnviado;
                }
            }
            $horaEstimada = null;
            $minutosPorTurno = ($servicio->duracion ?? 30) + ($servicio->buffer_tiempo ?? 0);
            if ($minutosPorTurno <= 0) $minutosPorTurno = 30;

            if ($esFijo && $request->slot_hora) {
                $nuevoInicio = Carbon::parse($request->fecha_servicio . ' ' . $request->slot_hora, 'America/Argentina/Buenos_Aires');
                $nuevoFin = $nuevoInicio->copy()->addMinutes($minutosPorTurno);

                $infoRel = $this->resolverServiciosYEmpleadosRelacionados($servicio);
                $serviciosRelacionados = $infoRel['servicios_relacionados'];
                $empleadosIds = $infoRel['empleados_ids'];
                $capacidadSimultanea = $infoRel['capacidad_simultanea'];

                $reservasExistentes = Pedido::with('detalles.servicio')
                    ->where('tipo_pedido', 'servicio')
                    ->whereDate('fecha_servicio', $request->fecha_servicio)
                    ->whereIn('estado_atencion', ['en_espera', 'siendo_atendido', 'atendido'])
                    ->whereHas('detalles', function ($q) use ($serviciosRelacionados, $empleadosIds, $recursoFinal, $empleadoFinal) {
                        $q->where(function ($sub) use ($serviciosRelacionados, $empleadosIds) {
                            $sub->whereIn('idservicio', $serviciosRelacionados);
                            if (!empty($empleadosIds)) {
                                $sub->orWhereIn('id_empleado', $empleadosIds);
                            }
                        });
                        if ($recursoFinal) {
                            $q->where('recurso_id', $recursoFinal);
                        }
                        if ($empleadoFinal) {
                            $q->where('id_empleado', $empleadoFinal);
                        }
                    })
                    ->whereNotNull('hora_inicio')
                    ->get();

                $solapadosCount = 0;
                foreach ($reservasExistentes as $p) {
                    $ini = Carbon::parse($p->fecha_servicio . ' ' . $p->hora_inicio, 'America/Argentina/Buenos_Aires');
                    $det = $p->detalles->first();
                    $durReserva = $minutosPorTurno;
                    if ($det && $det->servicio) {
                        $durReserva = ($det->servicio->duracion ?? 30) + ($det->servicio->buffer_tiempo ?? 0);
                        if ($durReserva <= 0) $durReserva = 30;
                    }
                    $fin = $ini->copy()->addMinutes($durReserva);

                    if ($this->hayConflictoHorario(
                        $nuevoInicio,
                        $nuevoFin,
                        $ini,
                        $fin,
                        (int) $servicio->idservicio,
                        $det ? (int) $det->idservicio : null,
                        $minutosPorTurno
                    )) {
                        $solapadosCount++;
                    }
                }

                if ($solapadosCount >= $capacidadSimultanea) {
                    DB::rollBack();
                    return response()->json([
                        'success' => false,
                        'error'   => 'El horario seleccionado ya no estÃ¡ disponible (el profesional se encuentra ocupado con otro turno).'
                    ], 422);
                }

                $hayBloqueo = \App\Models\BloqueoHorario::where('id_local', $request->id_local)
                    ->whereDate('fecha', $request->fecha_servicio)
                    ->where(function ($q) use ($servicio) {
                        $q->whereNull('idservicio')->orWhere('idservicio', $servicio->idservicio);
                    })
                    ->get()
                    ->some(function ($b) use ($nuevoInicio, $nuevoFin) {
                        $bIni = Carbon::parse($b->fecha . ' ' . $b->hora_inicio, 'America/Argentina/Buenos_Aires');
                        $bFin = Carbon::parse($b->fecha . ' ' . $b->hora_fin, 'America/Argentina/Buenos_Aires');
                        return $nuevoInicio->lt($bFin) && $nuevoFin->gt($bIni);
                    });

                if ($hayBloqueo) {
                    DB::rollBack();
                    return response()->json([
                        'success' => false,
                        'error'   => 'El horario seleccionado estÃ¡ inhabilitado por el administrador.'
                    ], 422);
                }
            }

            if (!$esFijo) {
                // 1. Calcular posiciÃ³n en cola (MAX + 1)
                $ultimaPosicion = Pedido::where('tipo_pedido', 'servicio')
                    ->whereDate('fecha_servicio', $request->fecha_servicio)
                    ->where('id_local', $request->id_local)
                    ->whereHas('detalles', function($q) use ($request, $recursoFinal, $empleadoFinal) {
                        $q->where('idservicio', $request->idservicio);
                        if ($recursoFinal) {
                            $q->where('recurso_id', $recursoFinal);
                        }
                        if ($empleadoFinal) {
                            $q->where('id_empleado', $empleadoFinal);
                        }
                    })
                    ->max('posicion_cola') ?? 0;
                
                $miPosicion = $ultimaPosicion + 1;

                // 2. Calcular hora estimada estÃ¡tica inicial
                $minutosPorTurno = ($servicio->duracion ?? 30) + ($servicio->buffer_tiempo ?? 0);
                $horaEstimada = Carbon::now()->addMinutes(($miPosicion - 1) * $minutosPorTurno)->format('H:i:s');
            }

            // Si el turno fijo se extiende hasta +15 min después del cierre, queda pendiente de confirmación manual
            $estadoReserva = 'confirmada';
            if ($esFijo && !empty($request->slot_hora) && !empty($request->fecha_servicio)) {
                $localObj = \App\Models\Local::find($request->id_local);
                if ($localObj && $this->turnoExcedeCierreNormal($localObj, $request->fecha_servicio, $request->slot_hora, (int) ($servicio->duracion_minutos ?? 30))) {
                    $estadoReserva = 'pendiente';
                }
            }

            // 3. Crear el Pedido (Turno)
            $pedidoAttrs = [
                'id_local' => $request->id_local,
                'nombre_cliente' => $request->nombre_cliente,
                'telefono' => $request->telefono,
                'notas_entrega' => $request->notas_entrega,
                'tipo_pedido' => 'servicio',
                'estado' => 'pendiente',
                'estado_reserva' => $estadoReserva,
                'fecha_servicio' => $request->fecha_servicio,
                'hora_inicio' => $request->slot_hora, // Usamos slot_hora
                'posicion_cola' => $miPosicion,
                'hora_estimada' => $esFijo && $request->slot_hora ? $request->slot_hora . ':00' : $horaEstimada,
                'estado_atencion' => 'en_espera',
                'token_publico' => Str::random(32),
                'subtotal' => $servicio->precio,
                'total' => $servicio->precio,
            ];
            if ($request->filled('push_endpoint') && \Illuminate\Support\Facades\Schema::hasColumn('pedidos', 'push_endpoint_hash')) {
                $pedidoAttrs['push_endpoint_hash'] = hash('sha256', (string) $request->input('push_endpoint'));
            }
            $pedido = Pedido::create($pedidoAttrs);

            // Asignar id_empleado si existe (o el forzado por frontend)
            $infoRelStore = $this->resolverServiciosYEmpleadosRelacionados($servicio);
            $empleadoIdAuto = !empty($infoRelStore['empleados_ids']) ? $infoRelStore['empleados_ids'][0] : null;

            // 4. Crear detalle
            DetallePedido::create([
                'pedido_id' => $pedido->id,
                'idservicio' => $servicio->idservicio,
                'id_empleado' => $empleadoFinal ?? $empleadoIdAuto,
                'recurso_id' => $recursoFinal,
                'cantidad' => 1,
                'precio_unitario' => $servicio->precio,
                'subtotal' => $servicio->precio,
            ]);

            // Registrar automÃ¡ticamente el cliente en "Mis Clientes" si no existe
            $nombreCliente = trim($request->nombre_cliente ?? '');
            $telefonoCliente = trim($request->telefono ?? '');

            if (!empty($nombreCliente)) {
                $clienteExistente = null;
                if (!empty($telefonoCliente) && $telefonoCliente !== '0') {
                    $clienteExistente = \App\Models\Persona::where('id_local', $request->id_local)
                        ->where('tipo_persona', 'cliente')
                        ->where('telefono', $telefonoCliente)
                        ->first();
                }
                if (!$clienteExistente) {
                    $clienteExistente = \App\Models\Persona::where('id_local', $request->id_local)
                        ->where('tipo_persona', 'cliente')
                        ->where('nombre', $nombreCliente)
                        ->first();
                }

                if (!$clienteExistente) {
                    \App\Models\Persona::create([
                        'tipo_persona' => 'cliente',
                        'nombre'       => $nombreCliente,
                        'telefono'     => !empty($telefonoCliente) && $telefonoCliente !== '0' ? $telefonoCliente : '',
                        'mail'         => '',
                        'estado'       => 'Activo',
                        'id_local'     => $request->id_local,
                    ]);
                }
            }

            DB::commit();

            // Notificación Web Push al dueño del local (no bloquea el flujo si falla)
            try {
                $servicioNombre = $servicio?->nombre ?? 'un servicio';
                $clienteNombre = $pedido->nombre_cliente ?: 'Un cliente';
                $horaTxt = $horaEstimada ? " · {$horaEstimada}" : '';
                app(\App\Services\PushNotificationService::class)->sendToLocalOwner((int) $request->id_local, [
                    'title' => $estadoReserva === 'pendiente' ? 'Último turno por confirmar' : 'Nuevo turno agendado',
                    'body'  => $estadoReserva === 'pendiente'
                        ? "{$clienteNombre} pidió turno cerca del cierre ({$servicioNombre}{$horaTxt}). Tocá para confirmar."
                        : "{$clienteNombre} sacó turno para {$servicioNombre}{$horaTxt}",
                    'url'   => '/turnos',
                    'tag'   => "qhatu-turno-{$pedido->id}",
                ]);
            } catch (\Throwable $e) {}

            return response()->json([
                'success' => true,
                'mensaje' => 'Turno confirmado',
                'pedido_id' => $pedido->id,
                'token_publico' => $pedido->token_publico,
                'posicion_cola' => $miPosicion,
                'hora_estimada' => $horaEstimada
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'error' => $e->getMessage()], 500);
        }
    }

    // 2b. Admin: Crear turno manual sin validar de_turno
    public function storeAdmin(Request $request)
    {
        $request->validate([
            'idservicio'     => 'required|integer',
            'nombre_cliente' => 'required|string',
            'telefono'       => 'nullable|string',
            'fecha_servicio' => 'required|date',
            'slot_hora'      => 'nullable|string',
        ]);

        $user    = $request->user();
        $local   = \App\Models\Local::where('id_user', $user->id)->firstOrFail();
        $servicio = Servicio::findOrFail($request->idservicio);

        DB::beginTransaction();
        try {
            $esFijo      = $servicio->tipo_reserva === 'turno_fijo';
            $miPosicion  = 0;
            $horaEstimada = null;

            if ($request->slot_hora) {
                $hSlot = $request->slot_hora;
                $slotCheck = Carbon::parse($request->fecha_servicio . ' ' . $hSlot, 'America/Argentina/Buenos_Aires');

                $duracionAdmin = ($servicio->duracion ?? 30) + ($servicio->buffer_tiempo ?? 0);
                if ($duracionAdmin <= 0) $duracionAdmin = 30;
                $slotFinAdmin = $slotCheck->copy()->addMinutes($duracionAdmin);

                $infoRelAdmin = $this->resolverServiciosYEmpleadosRelacionados($servicio);
                $serviciosRelAdmin = $infoRelAdmin['servicios_relacionados'];
                $empIdsAdmin = $infoRelAdmin['empleados_ids'];
                $capSimultaneaAdmin = $infoRelAdmin['capacidad_simultanea'];

                $reservasExistentes = Pedido::with('detalles.servicio')
                    ->where('tipo_pedido', 'servicio')
                    ->whereDate('fecha_servicio', $request->fecha_servicio)
                    ->whereIn('estado_atencion', ['en_espera', 'siendo_atendido', 'atendido'])
                    ->whereHas('detalles', function ($q) use ($serviciosRelAdmin, $empIdsAdmin) {
                        $q->where(function ($sub) use ($serviciosRelAdmin, $empIdsAdmin) {
                            $sub->whereIn('idservicio', $serviciosRelAdmin);
                            if (!empty($empIdsAdmin)) {
                                $sub->orWhereIn('id_empleado', $empIdsAdmin);
                            }
                        });
                    })
                    ->whereNotNull('hora_inicio')
                    ->get();

                $solapadosCount = 0;
                foreach ($reservasExistentes as $p) {
                    $ini = Carbon::parse($p->fecha_servicio . ' ' . $p->hora_inicio, 'America/Argentina/Buenos_Aires');
                    $det = $p->detalles->first();
                    $durReserva = $duracionAdmin;
                    if ($det && $det->servicio) {
                        $durReserva = ($det->servicio->duracion ?? 30) + ($det->servicio->buffer_tiempo ?? 0);
                        if ($durReserva <= 0) $durReserva = 30;
                    }
                    $fin = $ini->copy()->addMinutes($durReserva);

                    if ($this->hayConflictoHorario(
                        $slotCheck,
                        $slotFinAdmin,
                        $ini,
                        $fin,
                        (int) $servicio->idservicio,
                        $det ? (int) $det->idservicio : null,
                        $duracionAdmin
                    )) {
                        $solapadosCount++;
                    }
                }

                if ($solapadosCount >= $capSimultaneaAdmin) {
                    DB::rollBack();
                    return response()->json([
                        'success' => false,
                        'error'   => 'El horario seleccionado ya no estÃ¡ disponible (el profesional ya tiene otro turno asignado en ese horario).'
                    ], 422);
                }

                $hayBloqueoAdmin = \App\Models\BloqueoHorario::where('id_local', $local->id)
                    ->whereDate('fecha', $request->fecha_servicio)
                    ->where(function ($q) use ($servicio) {
                        $q->whereNull('idservicio')->orWhere('idservicio', $servicio->idservicio);
                    })
                    ->get()
                    ->some(function ($b) use ($slotCheck) {
                        $bIni = Carbon::parse($b->fecha . ' ' . $b->hora_inicio, 'America/Argentina/Buenos_Aires');
                        $bFin = Carbon::parse($b->fecha . ' ' . $b->hora_fin, 'America/Argentina/Buenos_Aires');
                        return $slotCheck->gte($bIni) && $slotCheck->lt($bFin);
                    });

                if ($hayBloqueoAdmin) {
                    DB::rollBack();
                    return response()->json([
                        'success' => false,
                        'error'   => 'El horario seleccionado estÃ¡ inhabilitado por un bloqueo de agenda.'
                    ], 422);
                }
            }

            if (!$esFijo) {
                $ultimaPosicion = Pedido::where('tipo_pedido', 'servicio')
                    ->whereDate('fecha_servicio', $request->fecha_servicio)
                    ->where('id_local', $local->id)
                    ->whereHas('detalles', fn($q) => $q->where('idservicio', $request->idservicio))
                    ->max('posicion_cola') ?? 0;

                $miPosicion = $ultimaPosicion + 1;
                $minutosPorTurno = ($servicio->duracion ?? 30) + ($servicio->buffer_tiempo ?? 0);
                $horaEstimada = Carbon::now()->addMinutes(($miPosicion - 1) * $minutosPorTurno)->format('H:i:s');
            }

            $pedido = Pedido::create([
                'id_local'       => $local->id,
                'nombre_cliente' => $request->nombre_cliente,
                'telefono'       => $request->telefono ?? '0',
                'tipo_pedido'    => 'servicio',
                'estado'         => 'pendiente',
                'estado_reserva' => 'confirmada',
                'fecha_servicio' => $request->fecha_servicio,
                'hora_inicio'    => $request->slot_hora,
                'posicion_cola'  => $miPosicion,
                'hora_estimada'  => $esFijo && $request->slot_hora ? $request->slot_hora . ':00' : $horaEstimada,
                'estado_atencion'=> 'en_espera',
                'token_publico'  => Str::random(32),
                'subtotal'       => $servicio->precio,
                'total'          => $servicio->precio,
            ]);

            // Obtener empleado asignado al servicio si existe
            $infoRelAdminDetalle = $this->resolverServiciosYEmpleadosRelacionados($servicio);
            $empleadoId = ($request->input('empleado_id') ?? $request->input('recurso_id')) ?: (!empty($infoRelAdminDetalle['empleados_ids']) ? $infoRelAdminDetalle['empleados_ids'][0] : null);

            DetallePedido::create([
                'pedido_id'       => $pedido->id,
                'idservicio'      => $servicio->idservicio,
                'id_empleado'     => $empleadoId,
                'cantidad'        => 1,
                'precio_unitario' => $servicio->precio,
                'subtotal'        => $servicio->precio,
            ]);

            // Registrar automÃ¡ticamente el cliente en "Mis Clientes" si no existe
            $nombreCliente = trim($request->nombre_cliente ?? '');
            $telefonoCliente = trim($request->telefono ?? '');

            if (!empty($nombreCliente)) {
                $clienteExistente = null;
                if (!empty($telefonoCliente) && $telefonoCliente !== '0') {
                    $clienteExistente = \App\Models\Persona::where('id_local', $local->id)
                        ->where('tipo_persona', 'cliente')
                        ->where('telefono', $telefonoCliente)
                        ->first();
                }
                if (!$clienteExistente) {
                    $clienteExistente = \App\Models\Persona::where('id_local', $local->id)
                        ->where('tipo_persona', 'cliente')
                        ->where('nombre', $nombreCliente)
                        ->first();
                }

                if (!$clienteExistente) {
                    \App\Models\Persona::create([
                        'tipo_persona' => 'cliente',
                        'nombre'       => $nombreCliente,
                        'telefono'     => !empty($telefonoCliente) && $telefonoCliente !== '0' ? $telefonoCliente : '',
                        'mail'         => '',
                        'estado'       => 'Activo',
                        'id_local'     => $local->id,
                    ]);
                }
            }

            DB::commit();

            return response()->json([
                'success'   => true,
                'mensaje'   => 'Turno creado por admin',
                'pedido_id' => $pedido->id,
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            \Illuminate\Support\Facades\Log::error("Error en storeAdmin: " . $e->getMessage() . " - Line: " . $e->getLine());
            return response()->json(['success' => false, 'error' => $e->getMessage()], 500);
        }
    }

    // 3. PÃºblica: Trackear estado por token
    public function status($token)
    {
        $pedido = Pedido::with('detalles.servicio', 'detalles.recurso', 'local')
            ->where('token_publico', $token)
            ->firstOrFail();

        // Contar cuÃ¡ntos turnos "en_espera" o "siendo_atendidos" hay con posiciÃ³n MENOR a la mÃ­a
        // FILTRADO POR SERVICIO: cada cola virtual es independiente por servicio
        $personasAdelante = 0;
        if ($pedido->posicion_cola !== null) {
            $servicioId = $pedido->detalles->first()?->idservicio;
            $personasAdelante = Pedido::where('tipo_pedido', 'servicio')
                ->where('id_local', $pedido->id_local)
                ->whereDate('fecha_servicio', $pedido->fecha_servicio)
                ->whereIn('estado_atencion', ['en_espera', 'siendo_atendido'])
                ->where('posicion_cola', '<', $pedido->posicion_cola)
                ->whereHas('detalles', fn($q) => $q->where('idservicio', $servicioId))
                ->count();
        }

        return response()->json([
            'turno' => $pedido,
            'personas_adelante' => $personasAdelante,
            'servicio' => $pedido->detalles->first()->servicio->nombre ?? 'Servicio',
            'recurso' => $pedido->detalles->first()->recurso->nombre ?? null,
        ]);
    }

    // 4. Admin: Llama a un turno especÃ­fico (pasa al sillÃ³n)
    public function llamar($id)
    {
        $turnoActual = Pedido::findOrFail($id);
        
        DB::beginTransaction();
        try {
            $turnoActual->update(['estado_atencion' => 'siendo_atendido']);
            
            // Recalcular horas estimadas de los demÃ¡s basÃ¡ndose en la hora REAL de ahora
            // FILTRADO POR SERVICIO: solo afecta turnos del mismo servicio
            $detalle = $turnoActual->detalles->first();
            $minutosPorTurno = ($detalle->servicio->duracion ?? 30) + ($detalle->servicio->buffer_tiempo ?? 0);
            $servicioId = $detalle->idservicio;
            
            $losDemas = Pedido::where('tipo_pedido', 'servicio')
                ->where('id_local', $turnoActual->id_local)
                ->whereDate('fecha_servicio', $turnoActual->fecha_servicio)
                ->where('estado_atencion', 'en_espera')
                ->where('posicion_cola', '>', $turnoActual->posicion_cola)
                ->whereHas('detalles', fn($q) => $q->where('idservicio', $servicioId))
                ->orderBy('posicion_cola', 'asc')
                ->get();
            
            $horaBase = Carbon::now();
            foreach ($losDemas as $index => $esperando) {
                $nuevaHora = $horaBase->copy()->addMinutes($minutosPorTurno * ($index + 1));
                $esperando->update(['hora_estimada' => $nuevaHora->format('H:i:s')]);
            }

            DB::commit();
            return response()->json(['success' => true, 'mensaje' => 'Turno llamado exitosamente']);
            
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'error' => $e->getMessage()], 500);
        }
    }

    // 4b. Admin: Marca un turno como completado y procesa el cobro (Caja o Cuenta Corriente)
    public function completar(Request $request, $id)
    {
        $turnoActual = Pedido::with('detalles.servicio')->findOrFail($id);

        // Blindaje contra doble cobro / doble descuento de stock
        if ($turnoActual->estado_atencion === 'completado') {
            return response()->json([
                'success' => false,
                'error'   => 'Este turno ya fue completado y cobrado anteriormente.',
            ], 422);
        }

        $turnoActual->update(['estado_atencion' => 'completado', 'estado' => 'entregado']);

        // Auto-asignar o manual id_empleado en DetallePedido
        $detalle = $turnoActual->detalles->first();
        $empleadoIdManual = $request->input('empleado_id');
        if ($empleadoIdManual) {
            $turnoActual->detalles()->update(['id_empleado' => $empleadoIdManual]);
            $turnoActual->load('detalles.servicio');
        } elseif ($detalle && !$detalle->id_empleado) {
            $empleadoAuto = $detalle->servicio?->empleados()->first();
            if (!$empleadoAuto) {
                $empleadoAuto = \App\Models\Persona::where('id_local', $turnoActual->id_local)
                    ->whereIn('tipo_persona', ['empleado', 'instructor', 'staff'])
                    ->whereHas('servicios', fn($q) => $q->where('servicios.idservicio', $detalle->idservicio))
                    ->first();
            }
            if ($empleadoAuto) {
                $turnoActual->detalles()->update(['id_empleado' => $empleadoAuto->idpersona]);
                $turnoActual->load('detalles.servicio');
            }
        }

        $monto           = (float) ($request->input('monto') ?? $turnoActual->total ?? 0);
        $metodoPago      = $request->input('metodo_pago'); // 'efectivo', 'transferencia', 'cuenta_corriente'
        $nombreCliente   = trim($turnoActual->nombre_cliente ?? 'Cliente');
        $telefonoCliente = trim($turnoActual->telefono ?? '');
        $servicioNombre  = $turnoActual->detalles->first()?->servicio?->nombre ?? 'Servicio';
        $localId         = $turnoActual->id_local;

        // 1. Buscar o registrar la Persona cliente en el local
        $persona = null;
        if (!empty($telefonoCliente) && $telefonoCliente !== '0') {
            $persona = \App\Models\Persona::where('id_local', $localId)
                ->where('tipo_persona', 'cliente')
                ->where('telefono', $telefonoCliente)
                ->first();
        }
        if (!$persona && !empty($nombreCliente)) {
            $persona = \App\Models\Persona::where('id_local', $localId)
                ->where('tipo_persona', 'cliente')
                ->where('nombre', $nombreCliente)
                ->first();
        }
        if (!$persona && !empty($nombreCliente)) {
            $persona = \App\Models\Persona::create([
                'tipo_persona' => 'cliente',
                'nombre'       => $nombreCliente,
                'telefono'     => !empty($telefonoCliente) && $telefonoCliente !== '0' ? $telefonoCliente : '',
                'mail'         => $request->input('email', ''),
                'estado'       => 'Activo',
                'id_local'     => $localId,
            ]);
        }

        // Obtener el nombre del empleado para la descripciÃ³n en caja
        $empleadoNombre = "";
        $detalleP = $turnoActual->detalles->first();
        if ($detalleP && $detalleP->id_empleado) {
            $emp = \App\Models\Persona::find($detalleP->id_empleado);
            if ($emp) {
                $empleadoNombre = " (por {$emp->nombre})";
            }
        }

        // â”€â”€ Pago mixto: soporta efectivo + transferencia + cuenta corriente simultÃ¡neos
        $montoEfectivo      = (float) $request->input('monto_efectivo', 0);
        $montoTransferencia = (float) $request->input('monto_transferencia', 0);
        $montoCuentaCte     = (float) $request->input('monto_cuenta_corriente', 0);

        // Compatibilidad legacy (monto + metodo_pago)
        if ($montoEfectivo === 0.0 && $montoTransferencia === 0.0 && $montoCuentaCte === 0.0 && $monto > 0 && !empty($metodoPago)) {
            if ($metodoPago === 'cuenta_corriente')  $montoCuentaCte     = $monto;
            elseif ($metodoPago === 'transferencia') $montoTransferencia = $monto;
            else                                     $montoEfectivo      = $monto;
        }

        // â”€â”€ Saldo a favor: montos
        $montoSaldoFavor = (float) $request->input('monto_saldo_favor', 0);
        $montoUsarSaldo  = (float) $request->input('monto_usar_saldo_favor', 0);

        $notaSaldo = '';
        if ($montoSaldoFavor > 0) {
            $notaSaldo = ' (+$' . number_format($montoSaldoFavor, 0, ',', '.') . ' a favor)';
        } elseif ($montoUsarSaldo > 0) {
            $notaSaldo = ' (usÃ³ $' . number_format($montoUsarSaldo, 0, ',', '.') . ' saldo a favor)';
        }

        $prefijo = "Cobro de turno: {$servicioNombre}" . ($persona ? " - {$persona->nombre}" : '') . $empleadoNombre . $notaSaldo;

        // Fecha de imputación: si el turno es de otra fecha (ej: ayer), imputar el cobro a esa fecha
        $fechaImputacion = now();
        if (!empty($turnoActual->fecha_servicio) && $turnoActual->fecha_servicio !== today()->toDateString()) {
            $horaActual = now()->toTimeString();
            $fechaImputacion = \Carbon\Carbon::parse($turnoActual->fecha_servicio . ' ' . $horaActual);
        }

        if ($montoEfectivo > 0) {
            \App\Models\Ingreso::create([
                'idpersona'    => $persona?->idpersona,
                'monto'        => $montoEfectivo,
                'tipo_pago'    => 'efectivo',
                'tipo_ingreso' => 'servicio',
                'descripcion'  => $prefijo,
                'created_at'   => $fechaImputacion,
                'updated_at'   => $fechaImputacion,
                'saldo'        => 0,
                'estado'       => 'activo',
                'id_local'     => $localId,
            ]);
        }
        if ($montoTransferencia > 0) {
            \App\Models\Ingreso::create([
                'idpersona'    => $persona?->idpersona,
                'monto'        => $montoTransferencia,
                'tipo_pago'    => 'transferencia',
                'tipo_ingreso' => 'servicio',
                'descripcion'  => $prefijo,
                'created_at'   => $fechaImputacion,
                'updated_at'   => $fechaImputacion,
                'saldo'        => 0,
                'estado'       => 'activo',
                'id_local'     => $localId,
            ]);
        }
        if ($montoCuentaCte > 0) {
            \App\Models\Ingreso::create([
                'idpersona'    => $persona?->idpersona,
                'monto'        => $montoCuentaCte,
                'tipo_pago'    => 'cuenta_corriente',
                'tipo_ingreso' => 'servicio',
                'descripcion'  => "Servicio a cuenta: {$servicioNombre}" . ($persona ? " - {$persona->nombre}" : '') . $empleadoNombre,
                'created_at'   => $fechaImputacion,
                'updated_at'   => $fechaImputacion,
                'saldo'        => $montoCuentaCte,
                'estado'       => 'activo',
                'id_local'     => $localId,
            ]);
        }

        // â”€â”€ Saldo a favor: guardar vuelto o excedente
        if ($montoSaldoFavor > 0 && $persona) {
            $persona->saldo_favor = round(($persona->saldo_favor ?? 0) + $montoSaldoFavor, 2);
            $persona->save();
        }

        // â”€â”€ Saldo a favor: descontar si el cliente pagÃ³ usando saldo a favor
        if ($montoUsarSaldo > 0 && $persona && ($persona->saldo_favor ?? 0) >= $montoUsarSaldo) {
            $persona->saldo_favor = round(max(0, ($persona->saldo_favor ?? 0) - $montoUsarSaldo), 2);
            $persona->save();
        }

        // 4. Â¿El peluquero eligiÃ³ crear cuenta de usuario para el cliente?
        if ($request->input('crear_cuenta') && $request->input('email')) {
            $email = strtolower(trim($request->input('email')));
            $telefono = preg_replace('/[^\d]/', '', $turnoActual->telefono ?? '12345678');
            
            $user = \App\Models\User::where('email', $email)->first();
            
            if (!$user) {
                $user = \App\Models\User::create([
                    'name'     => $turnoActual->nombre_cliente ?? 'Cliente',
                    'email'    => $email,
                    'password' => \Illuminate\Support\Facades\Hash::make($telefono),
                    'role_id'  => 2,
                ]);
            }
            
            if ($persona) {
                $persona->update(['user_id' => $user->id, 'mail' => $email]);
            }
        }

        // 5. Consumo de producto fijo incluido en el servicio (ej: bebida VIP)
        $stockWarnings = [];
        $descontarIncluido = $request->has('descontar_producto_incluido')
            ? $request->boolean('descontar_producto_incluido')
            : true;

        if (
            $descontarIncluido &&
            \Illuminate\Support\Facades\Schema::hasTable('servicio_articulos') &&
            \Illuminate\Support\Facades\Schema::hasTable('consumos_servicio')
        ) {
            $servicioDelTurno = $turnoActual->detalles->first()?->servicio;
            if ($servicioDelTurno) {
                $incluidos = \App\Models\ServicioArticulo::with('articulo')
                    ->where('idservicio', $servicioDelTurno->idservicio)
                    ->get();

                foreach ($incluidos as $inc) {
                    $art = $inc->articulo;
                    if (!$art) continue;

                    $qty = (float) $inc->cantidad;
                    $controlaStock = $art->controla_stock !== false;

                    if ($controlaStock) {
                        $esDecimal = in_array($art->tipo_venta, ['peso', 'volumen'], true);
                        $disponible = $esDecimal ? (float) $art->stock_decimal : (float) $art->stock;
                        if ($disponible < $qty) {
                            $stockWarnings[] = "{$art->nombre} sin stock suficiente (había {$disponible})";
                        }
                        if ($esDecimal) {
                            $art->stock_decimal = max(0, round((float) $art->stock_decimal - $qty, 3));
                        } else {
                            $art->stock = max(0, (int) $art->stock - (int) round($qty));
                        }
                        $art->save();
                    }

                    \App\Models\ConsumoServicio::create([
                        'id_local'       => $localId,
                        'pedido_id'      => $turnoActual->id,
                        'idservicio'     => $servicioDelTurno->idservicio,
                        'idarticulo'     => $art->idarticulo,
                        'cantidad'       => $qty,
                        'costo_unitario' => $art->precio_costo,
                    ]);
                }
            }
        }

        return response()->json([
            'success'       => true,
            'mensaje'       => 'Turno completado exitosamente',
            'stockWarnings' => $stockWarnings,
        ]);
    }

    public function confirmar($id)
    {
        $user = auth('sanctum')->user();
        $local = \App\Models\Local::where('id_user', $user->id)->first();
        $turno = Pedido::where('id_local', $local?->id)->findOrFail($id);
        $turno->update([
            'estado_reserva' => 'confirmada',
            'fecha_confirmacion' => Carbon::now('America/Argentina/Buenos_Aires'),
        ]);

        // Si el cliente tenía push activo, avisarle que su turno quedó confirmado
        if (!empty($turno->push_endpoint_hash)) {
            try {
                $localNombre = $local?->nombre ?? 'el local';
                $horaTxt = $turno->hora_inicio ? ' a las ' . substr((string) $turno->hora_inicio, 0, 5) . ' hs' : '';
                app(\App\Services\PushNotificationService::class)->sendToEndpointHash($turno->push_endpoint_hash, [
                    'title' => '¡Turno confirmado!',
                    'body'  => "{$localNombre} confirmó tu turno{$horaTxt}. ¡Te esperamos!",
                    'url'   => $turno->token_publico ? "/tienda/turno/{$turno->token_publico}" : '/tienda',
                    'tag'   => "qhatu-turno-ok-{$turno->id}",
                ]);
            } catch (\Throwable $e) {}
        }

        return response()->json(['success' => true, 'estado_reserva' => 'confirmada']);
    }

    public function cancelar($id)
    {
        $turno = Pedido::findOrFail($id);
        $turno->update([
            'estado_atencion' => 'ausente',
            'estado_reserva' => 'cancelada',
            'estado' => 'cancelado'
        ]);

        // Avisar por Push al cliente si tenía alertas activas
        if (!empty($turno->push_endpoint_hash)) {
            try {
                $local = \App\Models\Local::find($turno->id_local);
                $localNombre = $local?->nombre ?? 'el local';
                $horaTxt = $turno->hora_inicio ? ' de las ' . substr((string) $turno->hora_inicio, 0, 5) . ' hs' : '';
                app(\App\Services\PushNotificationService::class)->sendToEndpointHash($turno->push_endpoint_hash, [
                    'title' => 'Turno cancelado',
                    'body'  => "{$localNombre} canceló tu turno{$horaTxt}.",
                    'url'   => $turno->token_publico ? "/tienda/turno/{$turno->token_publico}" : '/tienda',
                    'tag'   => "qhatu-turno-canc-{$turno->id}",
                ]);
            } catch (\Throwable $e) {}
        }

        return response()->json(['success' => true]);
    }

    public function cancelarPublico($token)
    {
        $turno = Pedido::with('detalles.servicio')->where('token_publico', $token)->firstOrFail();
        $turno->update([
            'estado_atencion' => 'ausente',
            'estado_reserva' => 'cancelada',
            'estado' => 'cancelado'
        ]);

        // Avisar por Push al dueño del local que el cliente canceló su turno
        try {
            $clienteNombre = $turno->nombre_cliente ?: 'Un cliente';
            $servicioNombre = $turno->detalles->first()?->servicio?->nombre ?? 'su turno';
            $horaTxt = $turno->hora_inicio ? ' (' . substr((string) $turno->hora_inicio, 0, 5) . ' hs)' : '';
            $fechaTxt = $turno->fecha_servicio ? ' del ' . Carbon::parse($turno->fecha_servicio)->format('d/m') : '';
            app(\App\Services\PushNotificationService::class)->sendToLocalOwner((int) $turno->id_local, [
                'title' => 'Turno cancelado por cliente',
                'body'  => "{$clienteNombre} canceló {$servicioNombre}{$fechaTxt}{$horaTxt}.",
                'url'   => '/turnos',
                'tag'   => "qhatu-turno-canc-cli-{$turno->id}",
            ]);
        } catch (\Throwable $e) {}

        return response()->json(['success' => true]);
    }

    // 5. Admin: Ver la cola de hoy
    public function adminQueue(Request $request)
    {
        $user = auth('sanctum')->user();
        $local = \App\Models\Local::where('id_user', $user->id)->first();
        $localId = $local ? $local->id : $request->query('local_id');

        // SoluciÃ³n al bug de medianoche UTC: usar la fecha local correcta
        $fechaHoy = $request->query('fecha', \Carbon\Carbon::now('America/Argentina/Buenos_Aires')->toDateString());

        $withQueue = ['detalles.servicio', 'detalles.recurso'];
        $hasServicioArticulos = \Illuminate\Support\Facades\Schema::hasTable('servicio_articulos');
        if ($hasServicioArticulos) {
            $withQueue[] = 'detalles.servicio.articulosIncluidos.articulo:idarticulo,nombre,stock,stock_decimal,tipo_venta,controla_stock';
        }

        $pedidos = Pedido::with($withQueue)
            ->where('tipo_pedido', 'servicio')
            ->where('id_local', $localId)
            ->where('fecha_servicio', '>=', \Carbon\Carbon::now('America/Argentina/Buenos_Aires')->subDays(30)->toDateString())
            ->orderBy('fecha_servicio', 'desc')
            ->orderByRaw('-posicion_cola DESC') // Pone los nulls al final
            ->orderBy('hora_inicio', 'asc')
            ->orderBy('hora_estimada', 'asc')
            ->get();
            
        $result = $pedidos->map(function ($p) use ($hasServicioArticulos) {
            $detalle = $p->detalles->first();
            $artInc = ($hasServicioArticulos && $detalle && $detalle->servicio)
                ? $detalle->servicio->articulosIncluidos->first()
                : null;
            $productoIncluido = null;
            if ($artInc && $artInc->articulo) {
                $art = $artInc->articulo;
                $esDec = in_array($art->tipo_venta, ['peso', 'volumen'], true);
                $productoIncluido = [
                    'idarticulo'     => $art->idarticulo,
                    'nombre'         => $art->nombre,
                    'cantidad'       => (float) $artInc->cantidad,
                    'stock'          => (float) ($esDec ? $art->stock_decimal : $art->stock),
                    'controla_stock' => $art->controla_stock !== false,
                ];
            }

            return [
                'id' => $p->id,
                'nombre_cliente' => $p->nombre_cliente,
                'telefono' => $p->telefono,
                'posicion_cola' => $p->posicion_cola,
                'slot_hora' => $p->hora_inicio, 
                'hora_estimada' => $p->hora_estimada,
                'estado_atencion' => $p->estado_atencion,
                'estado_reserva' => $p->estado_reserva,
                'fecha_servicio' => $p->fecha_servicio,
                'servicio' => $detalle ? ($detalle->servicio->nombre ?? 'Servicio') : 'Servicio',
                'precio' => $detalle && $detalle->servicio ? $detalle->servicio->precio : 0,
                'recurso' => $detalle ? ($detalle->recurso->nombre ?? null) : null,
                'tipo_reserva' => $detalle && $detalle->servicio ? $detalle->servicio->tipo_reserva : 'cola_virtual',
                'producto_incluido' => $productoIncluido,
            ];
        });

        return response()->json($result);
    }

    // 6. Admin: Obtener el estado actual del local (si estÃ¡ aceptando turnos)
    public function getEstadoLocal()
    {
        $user = auth('sanctum')->user();
        $local = \App\Models\Local::where('id_user', $user->id)->first();
        if (!$local) return response()->json(['disponible' => false]);
        
        // Usamos el campo de_turno como interruptor maestro de turnos para locales de servicio
        // Por defecto asumimos 1 si es null
        $disponible = isset($local->de_turno) ? (bool)$local->de_turno : true;
        return response()->json(['disponible' => $disponible]);
    }

    // 7. Admin: Alternar el switch de disponibilidad
    public function toggleEstadoLocal()
    {
        $user = auth('sanctum')->user();
        $local = \App\Models\Local::where('id_user', $user->id)->first();
        if (!$local) return response()->json(['success' => false], 404);
        
        $estadoActual = isset($local->de_turno) ? (bool)$local->de_turno : true;
        $local->de_turno = !$estadoActual;
        $local->save();

        return response()->json(['success' => true, 'disponible' => $local->de_turno]);
    }

    // 8. Admin: Listar bloqueos de horarios de una fecha
    public function getBloqueos(Request $request)
    {
        $user = auth('sanctum')->user();
        $local = \App\Models\Local::where('id_user', $user->id)->firstOrFail();
        $fecha = $request->query('fecha', Carbon::now('America/Argentina/Buenos_Aires')->toDateString());

        $bloqueos = \App\Models\BloqueoHorario::with('servicio')
            ->where('id_local', $local->id)
            ->whereDate('fecha', $fecha)
            ->orderBy('hora_inicio', 'asc')
            ->get();

        return response()->json(['bloqueos' => $bloqueos]);
    }

    // 9. Admin: Crear un bloqueo de horario para inhabilitar un slot o rango
    public function crearBloqueo(Request $request)
    {
        $request->validate([
            'fecha'       => 'required|date',
            'hora_inicio' => 'required|string',
            'hora_fin'    => 'nullable|string',
            'duracion'    => 'nullable|integer',
            'idservicio'  => 'nullable|integer',
            'motivo'      => 'nullable|string|max:255',
        ]);

        $user  = auth('sanctum')->user();
        $local = \App\Models\Local::where('id_user', $user->id)->firstOrFail();

        $horaInicio = trim($request->hora_inicio);
        $horaFin    = trim($request->hora_fin ?? '');

        if (empty($horaFin)) {
            $dur = (int) ($request->input('duracion') ?: 30);
            $horaFin = Carbon::parse($request->fecha . ' ' . $horaInicio, 'America/Argentina/Buenos_Aires')
                ->addMinutes($dur)
                ->format('H:i');
        }

        $bloqueo = \App\Models\BloqueoHorario::create([
            'id_local'    => $local->id,
            'idservicio'  => $request->idservicio ?: null,
            'fecha'       => $request->fecha,
            'hora_inicio' => strlen($horaInicio) === 5 ? $horaInicio . ':00' : $horaInicio,
            'hora_fin'    => strlen($horaFin) === 5 ? $horaFin . ':00' : $horaFin,
            'motivo'      => $request->motivo ?: 'Inhabilitado por administrador',
        ]);

        return response()->json([
            'success' => true,
            'mensaje' => 'Horario inhabilitado correctamente',
            'bloqueo' => $bloqueo->load('servicio')
        ], 201);
    }

    // 10. Admin: Eliminar / Habilitar un horario previamente bloqueado
    public function eliminarBloqueo(Request $request, $id)
    {
        $user  = auth('sanctum')->user();
        $local = \App\Models\Local::where('id_user', $user->id)->firstOrFail();

        $bloqueo = \App\Models\BloqueoHorario::where('id_local', $local->id)->findOrFail($id);
        $bloqueo->delete();

        return response()->json([
            'success' => true,
            'mensaje' => 'Horario habilitado nuevamente con Ã©xito'
        ]);
    }

    /**
     * Determina si un turno fijo inicia dentro del horario normal pero termina
     * después del cierre (usando la tolerancia de +15 min).
     */
    private function turnoExcedeCierreNormal($local, string $fecha, string $slotHora, int $duracionMin): bool
    {
        try {
            if ($local->siempre_abierto) return false;
            $horarioData = is_string($local->horario) ? json_decode($local->horario, true) : $local->horario;
            if (!is_array($horarioData)) return false;

            $carbonFecha = Carbon::parse($fecha, 'America/Argentina/Buenos_Aires');
            $diasMap = [1 => 'lunes', 2 => 'martes', 3 => 'miercoles', 4 => 'jueves', 5 => 'viernes', 6 => 'sabado', 0 => 'domingo'];
            $diaNombre = $diasMap[$carbonFecha->dayOfWeek] ?? 'lunes';

            $turnosDelDia = [];
            if (isset($horarioData['excepciones'][$fecha]) && is_array($horarioData['excepciones'][$fecha])) {
                $exc = $horarioData['excepciones'][$fecha];
                if (!empty($exc['turnos']) && is_array($exc['turnos'])) {
                    $turnosDelDia = $exc['turnos'];
                }
            } elseif (isset($horarioData[$diaNombre]) && is_array($horarioData[$diaNombre])) {
                $infoDia = $horarioData[$diaNombre];
                if (!empty($infoDia['turnos']) && is_array($infoDia['turnos'])) {
                    $turnosDelDia = $infoDia['turnos'];
                }
            }

            if (empty($turnosDelDia)) return false;

            $inicio = Carbon::parse($fecha . ' ' . $slotHora, 'America/Argentina/Buenos_Aires');
            $fin = $inicio->copy()->addMinutes(max(1, $duracionMin));

            foreach ($turnosDelDia as $t) {
                if (is_array($t) && !empty($t['apertura']) && !empty($t['cierre'])) {
                    $ap = Carbon::parse($fecha . ' ' . trim($t['apertura']), 'America/Argentina/Buenos_Aires');
                    $ci = Carbon::parse($fecha . ' ' . trim($t['cierre']), 'America/Argentina/Buenos_Aires');
                    if ($inicio->gte($ap) && $inicio->lt($ci)) {
                        return $fin->gt($ci);
                    }
                }
            }
        } catch (\Throwable $e) {
            return false;
        }

        return false;
    }

    /**
     * Evalúa si dos turnos se superponen de forma incompatible.
     * - Si es el mismo servicio o empiezan a la misma hora: tolerancia 0 min.
     * - Si son servicios distintos (y el nuevo dura > 20 min): tolera hasta 15 min de cruce en el borde
     *   para evitar tiempos muertos entre grillas con distinta duración (ej. 15:45-16:45 vs 16:30-17:15).
     */
    private function hayConflictoHorario(
        Carbon $iniA,
        Carbon $finA,
        Carbon $iniB,
        Carbon $finB,
        int $servicioIdA,
        ?int $servicioIdB,
        int $duracionA
    ): bool {
        if (!$iniA->lt($finB) || !$finA->gt($iniB)) {
            return false;
        }

        // Nunca permitir dos turnos arrancando a la misma hora
        if ($iniA->equalTo($iniB)) {
            return true;
        }

        $solapeIni = $iniA->gt($iniB) ? $iniA : $iniB;
        $solapeFin = $finA->lt($finB) ? $finA : $finB;
        $solapeMin = $solapeIni->lt($solapeFin) ? $solapeIni->diffInMinutes($solapeFin) : 0;

        $sonDistintosServicios = $servicioIdB !== null && $servicioIdB !== $servicioIdA;
        $tolerancia = ($sonDistintosServicios && $duracionA > 20) ? 15 : 0;

        return $solapeMin > $tolerancia;
    }
}
