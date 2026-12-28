<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Category;
use App\Models\Local;
use App\Models\Articulo;

class MarketplaceController extends Controller
{
    /**
     * Obtener todas las categorías globales del marketplace con sus subcategorías
     */
    /**
     * Feed consolidado para la página principal del marketplace
     * Agrupa categorias, nuevos, destacados, tendencias, recomendados y anuncios en una sola petición.
     */
    public function feed()
    {
        $feed = \Illuminate\Support\Facades\Cache::remember('marketplace_feed_home', 120, function () {
            $categorias = Category::with('subcategories')
                ->whereIn('state', ['active', 'activo'])
                ->orderBy('orden')
                ->get();

            $withRelations = ['categories:id,name,slug,icon', 'subcategories:id,name,slug,category_id'];

            // Nuevos en Qhatu: prioriza planes pagos y completa con las últimas altas callejeras (excluyendo farmacias masivas)
            $nuevos = Local::with($withRelations)
                ->where('estado', 'activo')
                ->where('mostrar_feed', true)
                ->where('tipo', '!=', 'farmacia')
                ->orderByRaw("CASE WHEN plan != 'free' THEN 0 ELSE 1 END ASC")
                ->orderBy('created_at', 'desc')
                ->take(8)
                ->get();

            $destacados = Local::with($withRelations)
                ->where('estado', 'activo')
                ->where('mostrar_feed', true)
                ->where('destacado', true)
                ->orderBy('rating_promedio', 'desc')
                ->take(10)
                ->get();

            // Todos los locales activos para el listado principal inteligente de Monteros
            $seedFecha = date('Y-m-d');
            $todosLocales = Local::with($withRelations)
                ->where('estado', 'activo')
                ->where('mostrar_feed', true)
                ->get()
                ->sortByDesc(function (Local $local) use ($seedFecha) {
                    $abiertoScore = $local->abierto_ahora ? 100000 : 0;
                    $destacadoScore = $local->destacado ? 20000 : 0;

                    // Completitud de ficha (logo, horario/24hs, teléfono, categorías, portada)
                    $completitud = 0;
                    if (!empty($local->foto_logo)) $completitud += 3000;
                    if ($local->siempre_abierto || !empty($local->horario)) $completitud += 2500;
                    if (!empty($local->telefono)) $completitud += 2000;
                    if ($local->categories->isNotEmpty()) $completitud += 1500;
                    if (!empty($local->foto_portada)) $completitud += 1000;

                    // Penalizar farmacias que NO están de turno en el listado general para que no tapen comercios
                    $farmaciaPenalty = ($local->tipo === 'farmacia' && !$local->abierto_ahora) ? -5000 : 0;

                    // Rotación diaria justa dentro del mismo nivel
                    $dailyRotation = abs(crc32($local->id . '-' . $seedFecha)) % 900;

                    return $abiertoScore + $destacadoScore + $completitud + $farmaciaPenalty + $dailyRotation;
                })
                ->values();

            $destacadosPago = Articulo::with(['local', 'categoria'])
                ->whereHas('local', function($q) {
                    $q->where('estado', 'activo')
                      ->where('mostrar_feed', true)
                      ->where(function($pq) {
                          $pq->where('plan', '!=', 'free')
                             ->orWhereHas('planInfo', function($ppq) {
                                 $ppq->where('precio_mensual', '>', 0);
                             });
                      });
                })
                ->where('estado', 'activo')
                ->where('mostrar_feed', true)
                ->where('destacado', true)
                ->inRandomOrder()
                ->take(10)
                ->get();

            if ($destacadosPago->count() < 10) {
                $idsUsados = $destacadosPago->pluck('idarticulo');
                $extra = Articulo::with(['local', 'categoria'])
                    ->whereHas('local', function($q) {
                        $q->where('estado', 'activo')->where('mostrar_feed', true);
                    })
                    ->where('estado', 'activo')
                    ->where('mostrar_feed', true)
                    ->where('destacado', true)
                    ->whereNotIn('idarticulo', $idsUsados)
                    ->inRandomOrder()
                    ->take(10 - $destacadosPago->count())
                    ->get();
                $destacadosPago = $destacadosPago->merge($extra);
            }

            // Anuncios reales (globales de la ciudad + menús/ofertas de locales)
            $anuncios = \App\Models\Anuncio::with('local:id,nombre,foto_logo,tipo,slug,telefono,direccion')
                ->where('estado', 'activo')
                ->orderBy('created_at', 'desc')
                ->take(12)
                ->get();

            // Farmacias de turno hoy (cacheadas por 24hs hasta las 08:00 AM del día siguiente)
            $farmaciasTurno = Local::obtenerFarmaciasDeTurno();

            return [
                'categorias'      => $categorias,
                'nuevos'          => $nuevos,
                'destacados'      => $destacados,
                'recomendados'    => $todosLocales->take(12)->values(),
                'abiertos_count'  => $todosLocales->filter(fn($l) => $l->abierto_ahora || $l->siempre_abierto)->count(),
                'tendencias'      => $destacadosPago->values(),
                'anuncios'        => $anuncios->values(),
                'farmacias_turno' => $farmaciasTurno,
            ];
        });

        return response()->json($feed);
    }

    public function categorias()
    {
        $categorias = Category::with('subcategories')
            ->whereIn('state', ['active', 'activo'])
            ->orderBy('orden')
            ->get();
            
        return response()->json($categorias);
    }

    /**
     * Obtener los anuncios activos del marketplace
     */
    public function anuncios()
    {
        $anuncios = \App\Models\Anuncio::with('local:id,nombre,foto_logo,tipo,slug,telefono,direccion')
            ->where('estado', 'activo')
            ->orderBy('created_at', 'desc')
            ->take(12)
            ->get();
            
        $farmaciasTurno = Local::obtenerFarmaciasDeTurno()->map(function ($f, $idx) {
            return [
                'id' => 'auto-farmacia-' . ($f['id'] ?? $idx),
                'local_id' => $f['id'],
                'titulo' => 'Hoy de turno (08:00 a 08:00 hs)',
                'descripcion' => $f['direccion'] ? "Dirección: " . $f['direccion'] : 'Farmacia de turno habilitada en el día de hoy.',
                'tipo' => 'farmacia_turno',
                'estado' => 'activo',
                'local' => [
                    'id' => $f['id'],
                    'nombre' => $f['nombre'],
                    'slug' => $f['slug'],
                    'foto_logo_url' => $f['foto_logo_url'],
                    'direccion' => $f['direccion'],
                    'telefono' => $f['telefono'],
                ],
                'created_at' => now(),
            ];
        });

        $combinados = collect($anuncios)->concat($farmaciasTurno)
            ->sortByDesc('created_at')
            ->take(15)
            ->values();

        return response()->json($combinados);
    }

    /**
     * Obtener locales activos que se muestran en el feed
     */
    public function locales(Request $request)
    {
        $query = Local::with(['categories:id,name,slug,icon', 'subcategories:id,name,slug,category_id'])
            ->where('estado', 'activo')
            ->where('mostrar_feed', true);

        if ($request->filled('search')) {
            $query->buscarTexto((string) $request->search);
        }
        
        if ($request->has('categoria')) {
            $slug = $request->categoria;
            $query->where(function($q) use ($slug) {
                $q->whereHas('categories', function($q2) use ($slug) {
                    $q2->where('slug', $slug);
                })->orWhereHas('subcategories', function($q3) use ($slug) {
                    $q3->where('slug', $slug);
                });
            });
        }

        // Filtro por tipo (tienda=venta, servicio=servicio)
        if ($request->has('tipo')) {
            $tipo = $request->tipo;
            if ($tipo === 'tienda') {
                $query->where('tipo', 'venta');
            } elseif ($tipo === 'servicio') {
                $query->where('tipo', 'servicio');
            } else {
                $query->where('tipo', $tipo);
            }
        }

        $locales = $query->orderBy('created_at', 'desc')->get();

        // Registrar término buscado (>= 3 caracteres) para analítica de demanda local
        if ($request->filled('search')) {
            $termino = mb_strtolower(trim((string) $request->search), 'UTF-8');
            $termino = preg_replace('/\s+/u', ' ', $termino);
            if (mb_strlen($termino, 'UTF-8') >= 3 && mb_strlen($termino, 'UTF-8') <= 100) {
                try {
                    if (\Illuminate\Support\Facades\Schema::hasTable('busquedas_log')) {
                        $countRes = $locales->count();
                        $existe = \Illuminate\Support\Facades\DB::table('busquedas_log')->where('termino', $termino)->first();
                        if ($existe) {
                            \Illuminate\Support\Facades\DB::table('busquedas_log')
                                ->where('id', $existe->id)
                                ->update([
                                    'cantidad' => $existe->cantidad + 1,
                                    'ultimo_resultado_count' => $countRes,
                                    'updated_at' => now(),
                                ]);
                        } else {
                            \Illuminate\Support\Facades\DB::table('busquedas_log')->insert([
                                'termino' => $termino,
                                'cantidad' => 1,
                                'ultimo_resultado_count' => $countRes,
                                'created_at' => now(),
                                'updated_at' => now(),
                            ]);
                        }
                    }
                } catch (\Throwable $e) {}
            }
        }

        return response()->json($locales);
    }

    /**
     * Obtener locales recomendados
     */
    public function recomendados()
    {
        $locales = Local::with(['categories:id,name,slug,icon', 'subcategories:id,name,slug,category_id'])
            ->where('estado', 'activo')
            ->where('mostrar_feed', true)
            ->inRandomOrder()
            ->take(10)
            ->get();

        return response()->json($locales);
    }

    /**
     * Obtener locales destacados
     */
    public function destacados()
    {
        $locales = Local::with(['categories:id,name,slug,icon', 'subcategories:id,name,slug,category_id'])
            ->where('estado', 'activo')
            ->where('mostrar_feed', true)
            ->where('destacado', true)
            ->orderBy('rating_promedio', 'desc')
            ->take(10)
            ->get();

        return response()->json($locales);
    }

    /**
     * Obtener locales nuevos
     */
    public function nuevos()
    {
        $locales = Local::with(['categories:id,name,slug,icon', 'subcategories:id,name,slug,category_id'])
            ->where('estado', 'activo')
            ->where('mostrar_feed', true)
            ->where('tipo', '!=', 'farmacia')
            ->orderByRaw("CASE WHEN plan != 'free' THEN 0 ELSE 1 END ASC")
            ->orderBy('created_at', 'desc')
            ->take(8)
            ->get();

        return response()->json($locales);
    }

    /**
     * Listado profundo de locales nuevos para la página /tienda/nuevos
     * Últimos 20, priorizando los que pagan
     */
    public function nuevosTodos()
    {
        $todos = Local::with(['categories:id,name,slug,icon', 'subcategories:id,name,slug,category_id'])
            ->where('estado', 'activo')
            ->where('mostrar_feed', true)
            ->orderByRaw("CASE WHEN plan != 'free' THEN 0 ELSE 1 END ASC")
            ->orderBy('created_at', 'desc')
            ->take(20)
            ->get();

        return response()->json($todos);
    }

    /**
     * Obtener locales de la misma localidad ("Cerca tuyo")
     */
    public function cercaTuyo(Request $request)
    {
        $request->validate([
            'localidad' => 'required|string|max:100',
        ]);

        $localidad = $request->localidad;

        $locales = Local::with(['categories:id,name,slug,icon', 'subcategories:id,name,slug,category_id'])
            ->where('estado', 'activo')
            ->where('mostrar_feed', true)
            ->whereRaw('LOWER(localidad) = ?', [mb_strtolower($localidad)])
            ->orderBy('rating_promedio', 'desc')
            ->take(10)
            ->get();

        return response()->json($locales);
    }

    /**
     * Obtener perfil público de un local específico
     */
    public function showLocal(Request $request, $identifier)
    {
        $local = Local::with(['categories', 'subcategories', 'anuncios' => function ($q) {
                $q->where('estado', 'activo')->orderBy('created_at', 'desc');
            }])
            ->where('estado', 'activo')
            ->where('mostrar_feed', true)
            ->where(function($q) use ($identifier) {
                $q->where('slug', $identifier)
                  ->orWhere('id', $identifier);
            })
            ->firstOrFail();

        // Incrementar contador de visitas reales (omitir si es prefetch de metadata/SEO con ?no_track=1)
        if (!$request->boolean('no_track')) {
            try {
                if (\Illuminate\Support\Facades\Schema::hasColumn('locales', 'vistas_perfil')) {
                    Local::where('id', $local->id)->increment('vistas_perfil');
                    $local->vistas_perfil = ($local->vistas_perfil ?? 0) + 1;
                }
            } catch (\Throwable $e) {}
        }
            
        return response()->json($local);
    }

    /**
     * Registrar clic a WhatsApp / Teléfono de un local
     */
    public function trackClick($identifier)
    {
        try {
            if (\Illuminate\Support\Facades\Schema::hasColumn('locales', 'clicks_whatsapp')) {
                Local::where('id', $identifier)->orWhere('slug', $identifier)->increment('clicks_whatsapp');
            }
        } catch (\Throwable $e) {}

        return response()->json(['ok' => true]);
    }

    /**
     * Obtener productos públicos de un local
     */
    public function productosLocal($identifier, Request $request)
    {
        $local = Local::with('planInfo')->where('estado', 'activo')
            ->where('mostrar_feed', true)
            ->where(function($q) use ($identifier) {
                $q->where('slug', $identifier)
                  ->orWhere('id', $identifier);
            })
            ->firstOrFail();
            
        $withProd = ['categoria', 'imagenes', 'variantesActivas.atributoValores.atributo', 'variantesActivas.imagenes'];
        if (\Illuminate\Support\Facades\Schema::hasTable('grupos_opciones')) {
            $withProd['gruposOpciones'] = function ($q) {
                $q->where('activo', true)->with('opcionesDisponibles');
            };
        }
        $query = Articulo::with($withProd)
            ->where('id_local', $local->id)
            ->where('estado', 'activo')
            ->where('mostrar_feed', true);

        // Apply plan restrictions to public feed (hide blocked products)
        $plan = $local->planInfo;
        if (!$plan) {
            $planString = $local->plan ?? 'free';
            $maxLimit = match($planString) {
                'free' => 10, // Max 10 in feed for Free plan
                'basic' => 2000,
                'premium' => 999999,
                default => 10,
            };
        } else {
            $maxLimit = $plan->slug === 'free' ? 10 : ($plan->max_productos ?? 999999);
        }

        if ($maxLimit !== null) {
            $allowedIds = Articulo::where('id_local', $local->id)
                ->where('codigo', 'not like', '__VENTA_RAPIDA_%')
                ->orderBy('idarticulo', 'desc')
                ->limit($maxLimit)
                ->pluck('idarticulo')
                ->toArray();
            
            $query->whereIn('idarticulo', $allowedIds);
        }
            
        if ($request->has('destacados')) {
            $query->where('destacado', true);
        }

        if ($request->has('search') && !empty($request->search)) {
            $searchTerm = '%' . $request->search . '%';
            $query->where(function($q) use ($searchTerm) {
                $q->where('nombre', 'like', $searchTerm)
                  ->orWhere('descripcion', 'like', $searchTerm);
            });
        }
        $productos = $query->orderBy('idarticulo', 'desc')->paginate(10);
            
        return response()->json($productos);
    }
    
    /**
     * Obtener servicios públicos de un local
     */
    public function serviciosLocal($identifier)
    {
        $local = Local::where('estado', 'activo')
            ->where('mostrar_feed', true)
            ->where(function($q) use ($identifier) {
                $q->where('slug', $identifier)
                  ->orWhere('id', $identifier);
            })
            ->firstOrFail();
            
        $servicios = \App\Models\Servicio::with(['recursos', 'empleados:idpersona,nombre,telefono'])
            ->where('id_local', $local->id)
            ->where('estado', true)
            ->where('mostrar_feed', true)
            ->where('es_reservable', true)
            ->orderBy('nombre', 'asc')
            ->get();
            
        return response()->json($servicios);
    }
    
    /**
     * Productos destacados a nivel global
     * Prioridad: locales con plan pago primero
     */
    public function tendencias()
    {
        // Productos destacados de locales con plan pago
        $destacadosPago = Articulo::with(['local', 'categoria'])
            ->whereHas('local', function($q) {
                $q->where('estado', 'activo')
                  ->where('mostrar_feed', true)
                  ->where(function($pq) {
                      $pq->where('plan', '!=', 'free')
                         ->orWhereHas('planInfo', function($ppq) {
                             $ppq->where('precio_mensual', '>', 0);
                         });
                  });
            })
            ->where('estado', 'activo')
            ->where('mostrar_feed', true)
            ->where('destacado', true)
            ->inRandomOrder()
            ->take(10)
            ->get();

        // Completar con gratuitos si no hay suficientes
        if ($destacadosPago->count() < 10) {
            $idsUsados = $destacadosPago->pluck('idarticulo');
            $extra = Articulo::with(['local', 'categoria'])
                ->whereHas('local', function($q) {
                    $q->where('estado', 'activo')->where('mostrar_feed', true);
                })
                ->where('estado', 'activo')
                ->where('mostrar_feed', true)
                ->where('destacado', true)
                ->whereNotIn('idarticulo', $idsUsados)
                ->inRandomOrder()
                ->take(10 - $destacadosPago->count())
                ->get();
            $destacadosPago = $destacadosPago->merge($extra);
        }
            
        return response()->json($destacadosPago->values());
    }

    /**
     * Obtener detalle de un producto específico
     */
    public function showProducto($id)
    {
        $with = ['local', 'categoria', 'imagenes', 'variantesActivas.atributoValores.atributo', 'variantesActivas.imagenes'];
        if (\Illuminate\Support\Facades\Schema::hasTable('grupos_opciones')) {
            $with['gruposOpciones'] = function ($q) {
                $q->where('activo', true)->with('opcionesDisponibles');
            };
        }

        $producto = Articulo::with($with)
            ->where('estado', 'activo')
            ->where('mostrar_feed', true)
            ->findOrFail($id);
            
        return response()->json($producto);
    }

    /**
     * Crear un pedido desde el marketplace
     */
    public function createPedido(Request $request)
    {
        $request->validate([
            'id_local' => 'required|exists:locales,id',
            'nombre_cliente' => 'required|string|max:255',
            'telefono' => 'nullable|string|max:50',
            'email' => 'nullable|email|max:255',
            'items' => 'required|array|min:1',
            'items.*.idarticulo' => 'required',
            'items.*.id_variante' => 'nullable',
            'items.*.cantidad' => 'required|integer|min:1',
            'items.*.precio_unitario' => 'required|numeric|min:0',
            'total' => 'required|numeric|min:0',
            'metodo_pago' => 'required|in:efectivo,tarjeta'
        ]);

        try {
            \Illuminate\Support\Facades\DB::beginTransaction();

            $pedido = \App\Models\Pedido::create([
                'id_local' => $request->id_local,
                'nombre_cliente' => $request->nombre_cliente,
                'telefono' => $request->telefono,
                'email' => $request->email,
                'estado' => 'pendiente',
                'total' => $request->total,
                'subtotal' => $request->total,
                'tipo_pedido' => 'producto',
                'metodo_pago' => $request->metodo_pago,
                'id_user' => auth('sanctum')->id() ?? null,
            ]);

            foreach ($request->items as $item) {
                $subtotal = $item['cantidad'] * $item['precio_unitario'];
                $variante = null;
                if (!empty($item['id_variante'])) {
                    $variante = \App\Models\ArticuloVariante::find($item['id_variante']);
                }

                $detalleAttrs = [
                    'pedido_id' => $pedido->id,
                    'idarticulo' => $item['idarticulo'],
                    'id_variante' => $item['id_variante'] ?? null,
                    'cantidad' => $item['cantidad'],
                    'precio_unitario' => $item['precio_unitario'],
                    'subtotal' => $subtotal,
                    'sku_vendido' => $variante ? $variante->sku : null,
                    'descripcion_variante' => $variante ? $variante->descripcion_variante : null,
                ];
                if (!empty($item['opciones']) && \Illuminate\Support\Facades\Schema::hasColumn('detalle_pedidos', 'opciones_seleccionadas')) {
                    $detalleAttrs['opciones_seleccionadas'] = $item['opciones'];
                }
                \App\Models\DetallePedido::create($detalleAttrs);
            }

            \Illuminate\Support\Facades\DB::commit();

            // Notificación Web Push al dueño del local
            try {
                $clienteNombre = $pedido->nombre_cliente ?: 'Un cliente';
                $totalFmt = number_format((float) $pedido->total, 0, ',', '.');
                app(\App\Services\PushNotificationService::class)->sendToLocalOwner((int) $pedido->id_local, [
                    'title' => 'Nuevo pedido recibido',
                    'body'  => "{$clienteNombre} realizó un pedido por \${$totalFmt}",
                    'url'   => '/pedidos',
                    'tag'   => "qhatu-pedido-{$pedido->id}",
                ]);
            } catch (\Throwable $e) {}

            return response()->json(['success' => true, 'pedido_id' => $pedido->id, 'message' => 'Pedido creado exitosamente']);

        } catch (\Exception $e) {
            \Illuminate\Support\Facades\DB::rollBack();
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Rastrear pedidos como invitado usando IDs guardados localmente
     */
    public function trackPedidos(Request $request)
    {
        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'integer'
        ]);

        $pedidos = \App\Models\Pedido::with(['local'])
            ->whereIn('id', $request->ids)
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function ($pedido) {
                // Formatting for the frontend
                return [
                    'id' => $pedido->id,
                    'nombre_cliente' => $pedido->nombre_cliente,
                    'estado' => $pedido->estado,
                    'total' => (float) $pedido->total,
                    'fecha' => $pedido->created_at->format('Y-m-d H:i'),
                    'local_nombre' => $pedido->local ? $pedido->local->nombre : 'Local Desconocido',
                    'local_logo' => $pedido->local ? ($pedido->local->foto_logo ?? $pedido->local->logo) : null,
                ];
            });

        return response()->json(['success' => true, 'pedidos' => $pedidos]);
    }
}
