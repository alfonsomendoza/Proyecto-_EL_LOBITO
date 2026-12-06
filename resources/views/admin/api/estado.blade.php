@extends('layouts.app')

@section('content')
@php
    $estadoModuloTexto = [
        'probado' => 'PROBADO — PRUEBAS OK',
        'implementado' => 'IMPLEMENTADO SIN PRUEBAS COMPLETAS',
        'en_desarrollo' => 'EN DESARROLLO',
        'no_implementado' => 'NO IMPLEMENTADO',
    ];

    $estadoModuloClase = [
        'probado' => 'api-badge--ok',
        'implementado' => 'api-badge--pendiente',
        'en_desarrollo' => 'api-badge--error',
        'no_implementado' => 'api-badge--gris',
    ];
@endphp

<style>
    .api-panel { max-width: 1400px; margin: 0 auto; }
    .api-panel__hero {
        background: linear-gradient(135deg, #1f2937 0%, #111827 100%);
        color: #fff;
        border-radius: 12px;
        padding: 24px 28px;
        margin-bottom: 22px;
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 18px;
        flex-wrap: wrap;
    }
    .api-panel__hero h1 { margin: 0 0 6px; font-size: 22px; letter-spacing: .5px; }
    .api-panel__hero p { margin: 0; color: #cbd5e1; font-size: 14px; }
    .api-panel__hero-tag {
        background: rgba(255,255,255,.12);
        border: 1px solid rgba(255,255,255,.25);
        border-radius: 999px;
        padding: 7px 14px;
        font-size: 12px;
        font-weight: 700;
        letter-spacing: .6px;
        white-space: nowrap;
    }
    .api-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
        gap: 14px;
        margin-bottom: 22px;
    }
    .api-card {
        background: #fff;
        border: 1px solid #e5e7eb;
        border-radius: 10px;
        padding: 16px;
        display: flex;
        gap: 14px;
        align-items: flex-start;
        box-shadow: 0 1px 2px rgba(15,23,42,.04);
    }
    .api-card__icon {
        width: 44px; height: 44px; flex: 0 0 44px;
        border-radius: 10px;
        display: flex; align-items: center; justify-content: center;
        background: #f1f5f9; color: #334155; font-size: 18px;
    }
    .api-card__label { color: #64748b; font-size: 11px; text-transform: uppercase; letter-spacing: .7px; font-weight: 700; }
    .api-card__value { font-size: 20px; font-weight: 800; color: #0f172a; margin: 2px 0 4px; }
    .api-card__note { color: #64748b; font-size: 12px; line-height: 1.35; }

    .api-badge {
        display: inline-block;
        border-radius: 999px;
        padding: 3px 9px;
        font-size: 10px;
        font-weight: 800;
        letter-spacing: .5px;
        white-space: nowrap;
    }
    .api-badge--ok { background: #dcfce7; color: #166534; }
    .api-badge--pendiente { background: #fef3c7; color: #92400e; }
    .api-badge--error { background: #fee2e2; color: #991b1b; }
    .api-badge--gris { background: #e5e7eb; color: #4b5563; }
    .api-badge--info { background: #dbeafe; color: #1e40af; }

    .api-section {
        background: #fff;
        border: 1px solid #e5e7eb;
        border-radius: 12px;
        margin-bottom: 18px;
        overflow: hidden;
    }
    .api-section__head {
        padding: 14px 18px;
        background: #f8fafc;
        border-bottom: 1px solid #e5e7eb;
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 10px;
        flex-wrap: wrap;
    }
    .api-section__head h2 { margin: 0; font-size: 16px; color: #0f172a; display: flex; align-items: center; gap: 9px; }
    .api-section__head h2 i { color: #2563eb; }
    .api-section__body { padding: 18px; }
    .api-section__body--flush { padding: 0; }

    .api-table-wrap { overflow-x: auto; }
    .api-table { width: 100%; border-collapse: collapse; font-size: 12.5px; min-width: 980px; }
    .api-table th {
        text-align: left; padding: 10px 12px; background: #f1f5f9; color: #475569;
        font-size: 10.5px; text-transform: uppercase; letter-spacing: .6px;
        border-bottom: 1px solid #e2e8f0; white-space: nowrap;
    }
    .api-table td { padding: 10px 12px; border-bottom: 1px solid #f1f5f9; vertical-align: top; color: #1e293b; }
    .api-table tr:last-child td { border-bottom: none; }
    .api-table code { background: #f1f5f9; border-radius: 4px; padding: 1px 5px; font-size: 11.5px; color: #334155; word-break: break-all; }
    .api-method {
        display: inline-block; min-width: 48px; text-align: center;
        border-radius: 5px; padding: 2px 7px; font-size: 10.5px; font-weight: 800;
        background: #e0e7ff; color: #3730a3;
    }
    .api-method--post { background: #dcfce7; color: #166534; }

    .api-module-status { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
    .api-hint {
        background: #eff6ff;
        border: 1px solid #bfdbfe;
        color: #1e3a8a;
        border-radius: 8px;
        padding: 12px 14px;
        font-size: 13px;
        margin-bottom: 18px;
        display: flex;
        gap: 10px;
        align-items: flex-start;
    }
    .api-hint i { margin-top: 2px; }

    .api-ping-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));
        gap: 12px;
        margin-bottom: 14px;
    }
    .api-ping-stat {
        border: 1px solid #e5e7eb; border-radius: 8px; padding: 12px 14px; background: #f8fafc;
    }
    .api-ping-stat span { display: block; color: #64748b; font-size: 11px; text-transform: uppercase; letter-spacing: .6px; }
    .api-ping-stat strong { font-size: 18px; color: #0f172a; }
    .api-btn {
        display: inline-flex; align-items: center; gap: 8px;
        background: #2563eb; color: #fff; border: none; border-radius: 8px;
        padding: 11px 18px; font-weight: 700; font-size: 13px; cursor: pointer;
        letter-spacing: .4px;
    }
    .api-btn:hover { background: #1d4ed8; }
    .api-btn:disabled { background: #94a3b8; cursor: wait; }
    .api-ping-json {
        margin: 14px 0 0; background: #0f172a; color: #e2e8f0;
        border-radius: 8px; padding: 14px; font-size: 12px; line-height: 1.5;
        overflow: auto; max-height: 320px; white-space: pre-wrap; word-break: break-word;
    }
    .api-legend { display: flex; gap: 14px; flex-wrap: wrap; font-size: 12px; color: #64748b; align-items: center; }

    /* ------------------------------------------------------------------
     * Pestañas principales y consola de pruebas
     * ------------------------------------------------------------------ */
    .api-tabs {
        display: flex;
        gap: 8px;
        flex-wrap: wrap;
        margin-bottom: 16px;
        border-bottom: 1px solid #e5e7eb;
    }
    .api-tab {
        background: #f8fafc;
        border: 1px solid #e5e7eb;
        border-bottom: none;
        border-radius: 8px 8px 0 0;
        padding: 10px 16px;
        font-weight: 700;
        font-size: 12.5px;
        letter-spacing: .3px;
        color: #475569;
        cursor: pointer;
    }
    .api-tab:hover { color: #1d4ed8; background: #eff6ff; }
    .api-tab.is-active {
        background: #fff;
        color: #1d4ed8;
        box-shadow: inset 0 2px 0 #2563eb;
    }
    .api-tab-panel[hidden] { display: none !important; }
    .api-tabs--inner { margin: 0 0 12px; }
    .api-tabs--inner .api-tab { padding: 7px 13px; font-size: 11.5px; }

    .api-console-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(320px, 1fr));
        gap: 16px;
    }
    .api-console-card {
        border: 1px solid #e5e7eb;
        border-radius: 10px;
        padding: 14px;
        background: #f8fafc;
    }
    .api-console-card h3 { margin: 0 0 8px; font-size: 14px; color: #0f172a; }
    .api-console-card label {
        display: block;
        font-size: 10.5px;
        text-transform: uppercase;
        letter-spacing: .6px;
        color: #64748b;
        font-weight: 800;
        margin: 12px 0 5px;
    }
    .api-console-card input[type="text"],
    .api-console-card input[type="password"],
    .api-console-card select,
    .api-console-card textarea {
        width: 100%;
        border: 1px solid #cbd5e1;
        border-radius: 7px;
        padding: 9px 10px;
        font-size: 12.5px;
        background: #fff;
        color: #0f172a;
        font-family: inherit;
    }
    .api-console-card textarea { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; }
    .api-console-card input:disabled,
    .api-console-card textarea:disabled,
    .api-console-card select:disabled { background: #f1f5f9; color: #94a3b8; }
    .api-console-card input:focus,
    .api-console-card select:focus,
    .api-console-card textarea:focus { outline: 2px solid #bfdbfe; border-color: #2563eb; }

    .api-console-token { display: flex; gap: 8px; align-items: stretch; }
    .api-console-token input { flex: 1; min-width: 0; }
    .api-console-token button {
        border: 1px solid #cbd5e1;
        background: #fff;
        color: #334155;
        border-radius: 7px;
        padding: 0 12px;
        font-size: 11.5px;
        font-weight: 700;
        cursor: pointer;
    }
    .api-console-note { color: #64748b; font-size: 11.5px; line-height: 1.4; margin: 6px 0 0; }
    .api-console-params { display: flex; flex-direction: column; gap: 8px; }
    .api-console-query-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
        gap: 10px;
    }
    .api-console-campo label { margin-top: 0; }
    .api-console-pre {
        margin: 0;
        background: #0f172a;
        color: #e2e8f0;
        border-radius: 8px;
        padding: 12px;
        font-size: 12px;
        line-height: 1.5;
        overflow: auto;
        max-height: 360px;
        white-space: pre-wrap;
        word-break: break-word;
    }
    .api-console-actions {
        display: flex;
        align-items: center;
        gap: 12px;
        flex-wrap: wrap;
        margin-top: 18px;
    }
    .api-btn--ghost { background: #fff; color: #1d4ed8; border: 1px solid #bfdbfe; }
    .api-btn--ghost:hover { background: #eff6ff; }
    .api-btn--ghost:disabled { background: #f1f5f9; color: #94a3b8; border-color: #e2e8f0; cursor: not-allowed; }
    .api-btn:disabled { cursor: not-allowed; }
    .api-console-proceso { color: #1d4ed8; font-size: 13px; font-weight: 700; }
    .api-console-mensaje { font-size: 12.5px; font-weight: 700; }
    .api-console-mensaje--ok { color: #166534; }
    .api-console-mensaje--error { color: #991b1b; }
    .api-console-mensaje--warn { color: #92400e; }
    .api-console-resumen { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
    .api-console-resultado { font-size: 13px; line-height: 1.6; color: #334155; white-space: pre-wrap; }
    .api-console-historial { display: flex; flex-direction: column; gap: 8px; }
    .api-console-historial__item {
        display: flex;
        gap: 10px;
        flex-wrap: wrap;
        align-items: center;
        border: 1px solid #e5e7eb;
        border-radius: 8px;
        padding: 8px 10px;
        background: #f8fafc;
        font-size: 12px;
        color: #334155;
    }
    .api-console-aviso {
        background: #fffbeb;
        border: 1px solid #fde68a;
        color: #92400e;
        border-radius: 8px;
        padding: 9px 11px;
        font-size: 12px;
        margin: 10px 0 0;
    }

    @media (max-width: 640px) {
        .api-panel__hero { padding: 18px; }
        .api-panel__hero h1 { font-size: 18px; }
        .api-section__body { padding: 12px; }
    }
</style>

<div class="api-panel">
    <div class="api-panel__hero">
        <div>
            <h1><i class="fas fa-satellite-dish"></i> EL LOBITO — CENTRO DE CONTROL API</h1>
            <p>Panel temporal de desarrollo. Estado derivado del registro real de Laravel y de la base de datos.</p>
        </div>
        <div class="api-panel__hero-tag">API v1 · {{ $rol }}</div>
    </div>

    <div class="api-tabs" role="tablist" aria-label="Secciones del centro de control API">
        <button type="button" class="api-tab is-active" data-vista="estado" role="tab" aria-selected="true">
            <i class="fas fa-chart-simple"></i> ESTADO Y MÓDULOS
        </button>
        <button type="button" class="api-tab" data-vista="consola" role="tab" aria-selected="false">
            <i class="fas fa-terminal"></i> CONSOLA DE PRUEBAS API
        </button>
    </div>

    <div id="vista-estado" class="api-tab-panel">

    <div class="api-hint">
        <i class="fas fa-circle-info"></i>
        <div>
            Solo el botón <strong>PROBAR CONEXIÓN API</strong> y la <strong>CONSOLA DE PRUEBAS API</strong>
            ejecutan solicitudes HTTP reales (GET). El resto de estados se calcula con las rutas registradas,
            los controladores existentes y las tablas/configuración presentes. Este panel no crea tokens,
            no inicia sesión de API y no modifica datos.
        </div>
    </div>

    {{-- ============================================================
         TARJETAS DE ESTADO
    ============================================================ --}}
    <div class="api-grid">
        <div class="api-card">
            <div class="api-card__icon"><i class="fas fa-satellite-dish"></i></div>
            <div>
                <div class="api-card__label">API REST</div>
                <div class="api-card__value">v1</div>
                @if ($apiDisponible)
                    <span class="api-badge api-badge--pendiente" id="badge-api-rest">HABILITADA — VERIFICAR</span>
                    <div class="api-card__note">Ejecuta la prueba HTTP para confirmar.</div>
                @else
                    <span class="api-badge api-badge--error">NO DISPONIBLE</span>
                    <div class="api-card__note">Faltan migraciones de sesiones/tokens.</div>
                @endif
            </div>
        </div>

        <div class="api-card">
            <div class="api-card__icon"><i class="fas fa-shield-halved"></i></div>
            <div>
                <div class="api-card__label">Sanctum</div>
                <div class="api-card__value">{{ $sanctumConfigurado ? 'Configurado' : 'Pendiente' }}</div>
                <span class="api-badge {{ $sanctumConfigurado ? 'api-badge--ok' : 'api-badge--error' }}">
                    {{ $sanctumConfigurado ? 'OK' : 'REVISAR' }}
                </span>
            </div>
        </div>

        <div class="api-card">
            <div class="api-card__icon"><i class="fas fa-users-viewfinder"></i></div>
            <div>
                <div class="api-card__label">Sesiones globales</div>
                <div class="api-card__value">{{ $sesionesGlobalesDisponibles ? 'Disponible' : 'Pendiente' }}</div>
                <span class="api-badge {{ $sesionesGlobalesDisponibles ? 'api-badge--ok' : 'api-badge--error' }}">
                    {{ $sesionesGlobalesDisponibles ? 'TABLA OK' : 'FALTA TABLA' }}
                </span>
            </div>
        </div>

        <div class="api-card">
            <div class="api-card__icon"><i class="fas fa-ticket"></i></div>
            <div>
                <div class="api-card__label">Tokens</div>
                <div class="api-card__value">{{ $tokensDisponibles ? 'Disponible' : 'Pendiente' }}</div>
                <span class="api-badge {{ $tokensDisponibles ? 'api-badge--ok' : 'api-badge--error' }}">
                    {{ $tokensDisponibles ? 'VÍNCULO OK' : 'FALTA VÍNCULO' }}
                </span>
            </div>
        </div>

        <div class="api-card">
            <div class="api-card__icon"><i class="fas fa-database"></i></div>
            <div>
                <div class="api-card__label">Base de datos</div>
                <div class="api-card__value">{{ $baseDatosConectada ? 'Conectada' : 'Desconectada' }}</div>
                <span class="api-badge {{ $baseDatosConectada ? 'api-badge--ok' : 'api-badge--error' }}">
                    {{ $baseDatosConectada ? 'OK' : 'ERROR' }}
                </span>
                @if ($errorBaseDatos)
                    <div class="api-card__note">{{ $errorBaseDatos }}</div>
                @endif
            </div>
        </div>

        <div class="api-card">
            <div class="api-card__icon"><i class="fas fa-route"></i></div>
            <div>
                <div class="api-card__label">Endpoints registrados</div>
                <div class="api-card__value">{{ $totalEndpoints }}</div>
                <span class="api-badge api-badge--info">/api/v1</span>
            </div>
        </div>

        <div class="api-card">
            <div class="api-card__icon"><i class="fas fa-cubes"></i></div>
            <div>
                <div class="api-card__label">Módulos disponibles</div>
                <div class="api-card__value">{{ $modulosDisponibles }} / {{ $totalModulosDefinidos }}</div>
                <span class="api-badge api-badge--info">CON RUTAS</span>
            </div>
        </div>
    </div>

    {{-- ============================================================
         PRUEBA REAL DEL PING
    ============================================================ --}}
    <div class="api-section">
        <div class="api-section__head">
            <h2><i class="fas fa-plug"></i> Prueba real de conexión</h2>
            <span class="api-badge api-badge--info">GET {{ route('api.v1.ping', [], false) }}</span>
        </div>
        <div class="api-section__body">
            <p style="margin-top:0; color:#475569; font-size:13px;">
                Consulta pública (sin token) que solo lee el estado de la API. No altera datos.
            </p>

            <button type="button" class="api-btn" id="btn-probar-ping">
                <i class="fas fa-bolt"></i> PROBAR CONEXIÓN API
            </button>

            <div class="api-ping-grid" style="margin-top:16px;">
                <div class="api-ping-stat">
                    <span>Código HTTP</span>
                    <strong id="ping-http">—</strong>
                </div>
                <div class="api-ping-stat">
                    <span>Tiempo de respuesta</span>
                    <strong id="ping-ms">—</strong>
                </div>
                <div class="api-ping-stat">
                    <span>Resultado</span>
                    <strong id="ping-resultado" style="font-size:14px;">Sin probar</strong>
                </div>
            </div>

            <pre class="api-ping-json" id="ping-json">Aún no se ha ejecutado la prueba.</pre>
        </div>
    </div>

    {{-- ============================================================
         MÓDULOS
    ============================================================ --}}
    <div class="api-section">
        <div class="api-section__head">
            <h2><i class="fas fa-cubes"></i> Estado de los módulos</h2>
            <div class="api-legend">
                <span><span class="api-badge api-badge--ok">VERDE</span> OK</span>
                <span><span class="api-badge api-badge--pendiente">ÁMBAR</span> pendiente / sin pruebas</span>
                <span><span class="api-badge api-badge--error">ROJO</span> error</span>
                <span><span class="api-badge api-badge--gris">GRIS</span> no implementado</span>
            </div>
        </div>
        <div class="api-section__body">
            <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(260px,1fr)); gap:12px;">
                @foreach ($modulos as $modulo)
                    <div style="border:1px solid #e5e7eb; border-radius:9px; padding:13px 15px; background:#fff;">
                        <div class="api-module-status" style="justify-content:space-between;">
                            <strong style="color:#0f172a; font-size:13.5px;">
                                <i class="fas {{ $modulo['icono'] }}" style="color:#2563eb; width:18px;"></i>
                                {{ $modulo['nombre'] }}
                            </strong>
                            <span class="api-badge {{ $estadoModuloClase[$modulo['estado']] }}">
                                {{ $estadoModuloTexto[$modulo['estado']] }}
                            </span>
                        </div>
                        <div style="margin-top:8px; color:#64748b; font-size:12px;">
                            {{ $modulo['total'] }} endpoint(s) registrado(s)
                            @if ($modulo['estado'] === 'probado')
                                · implementados, protegidos y probados
                            @elseif ($modulo['pendientes'] > 0)
                                · {{ $modulo['pendientes'] }} con controlador pendiente
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
    </div>

    {{-- ============================================================
         ENDPOINTS POR CATEGORÍA
    ============================================================ --}}
    @foreach ($modulos as $modulo)
        <div class="api-section">
            <div class="api-section__head">
                <h2><i class="fas {{ $modulo['icono'] }}"></i> {{ $modulo['nombre'] }}</h2>
                <div class="api-module-status">
                    <span class="api-badge {{ $estadoModuloClase[$modulo['estado']] }}">
                        {{ $estadoModuloTexto[$modulo['estado']] }}
                    </span>
                    <span class="api-badge api-badge--info">{{ $modulo['total'] }} endpoint(s)</span>
                </div>
            </div>

            @if ($modulo['total'] === 0)
                <div class="api-section__body" style="color:#64748b; font-size:13px;">
                    <i class="fas fa-circle-minus"></i>
                    Todavía no hay rutas registradas para este módulo.
                </div>
            @else
                <div class="api-section__body api-section__body--flush">
                    <div class="api-table-wrap">
                        <table class="api-table">
                            <thead>
                                <tr>
                                    <th>Método</th>
                                    <th>URL</th>
                                    <th>Nombre de ruta</th>
                                    <th>Controlador</th>
                                    <th>Middleware</th>
                                    <th>Registro</th>
                                    <th>Acceso</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($modulo['rutas'] as $ruta)
                                    <tr>
                                        <td>
                                            <span class="api-method {{ $ruta['metodo'] === 'POST' ? 'api-method--post' : '' }}">
                                                {{ $ruta['metodo'] }}
                                            </span>
                                        </td>
                                        <td><code>{{ $ruta['uri'] }}</code></td>
                                        <td><code>{{ $ruta['nombre'] }}</code></td>
                                        <td>
                                            <code>{{ $ruta['controlador'] }}</code>
                                            @if ($ruta['metodo_controlador'] !== '—')
                                                <div style="color:#64748b; font-size:11px; margin-top:2px;">
                                                    {{ $ruta['metodo_controlador'] }}()
                                                </div>
                                            @endif
                                        </td>
                                        <td>
                                            @forelse ($ruta['middleware'] as $mw)
                                                <code>{{ $mw }}</code>@if (! $loop->last) <br> @endif
                                            @empty
                                                <span style="color:#94a3b8;">—</span>
                                            @endforelse
                                        </td>
                                        <td>
                                            @if ($ruta['probado'])
                                                <span class="api-badge api-badge--ok">PROBADO</span>
                                            @elseif ($ruta['implementado'])
                                                <span class="api-badge api-badge--pendiente">REGISTRADO SIN PRUEBA</span>
                                            @else
                                                <span class="api-badge api-badge--gris">PENDIENTE</span>
                                            @endif
                                        </td>
                                        <td>
                                            @if ($ruta['protegida'])
                                                <span class="api-badge api-badge--info">PROTEGIDO</span>
                                            @else
                                                <span class="api-badge api-badge--pendiente">PÚBLICO</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endif
        </div>
    @endforeach
    </div>{{-- /vista-estado --}}

    {{-- ============================================================
         CONSOLA DE PRUEBAS API (solo GET ejecutable)
    ============================================================ --}}
    <div id="vista-consola" class="api-tab-panel" hidden>
        <div class="api-hint">
            <i class="fas fa-shield-halved"></i>
            <div>
                Consola local estilo Postman. Construye la URL únicamente con endpoints registrados bajo
                <code>/api/v1</code>. El token Bearer se mantiene solo en memoria de esta página: no se guarda en
                MySQL, <code>localStorage</code> ni <code>sessionStorage</code>. En esta versión solo se ejecutan
                peticiones <strong>GET</strong>.
            </div>
        </div>

        <div class="api-section">
            <div class="api-section__head">
                <h2><i class="fas fa-terminal"></i> CONSOLA DE PRUEBAS API</h2>
                <div class="api-console-resumen">
                    <span class="api-badge api-badge--ok">GET HABILITADO</span>
                    <span class="api-badge api-badge--gris">ESCRITURA DESHABILITADA</span>
                </div>
            </div>
            <div class="api-section__body">
                <div class="api-console-grid">
                    {{-- Columna izquierda: endpoint, token y parámetros --}}
                    <div class="api-console-card">
                        <h3><i class="fas fa-sliders"></i> Solicitud</h3>

                        <label for="consola-endpoint">Módulo y endpoint registrado</label>
                        <select id="consola-endpoint"></select>

                        <div style="display:grid; grid-template-columns: 120px 1fr; gap:10px; align-items:end;">
                            <div>
                                <label for="consola-metodo">Método</label>
                                <select id="consola-metodo"></select>
                            </div>
                            <div>
                                <label for="consola-url">URL (solo /api/v1, mismo host)</label>
                                <input type="text" id="consola-url" spellcheck="false" autocomplete="off">
                            </div>
                        </div>

                        <p id="consola-aviso-metodo" class="api-console-aviso" hidden></p>

                        <label for="consola-token">Bearer Token (temporal, solo memoria)</label>
                        <div class="api-console-token">
                            <input type="password" id="consola-token" autocomplete="off" spellcheck="false" placeholder="Pega aquí un token Sanctum">
                            <button type="button" id="consola-ver-token" aria-label="Mostrar u ocultar token">Ver</button>
                        </div>
                        <p class="api-console-note">
                            No se envía a logs, no se guarda en el historial y no se persiste en el navegador.
                        </p>

                        <label>Parámetros de ruta</label>
                        <div id="consola-ruta-params" class="api-console-params"></div>

                        <label>Parámetros de consulta admitidos</label>
                        <div id="consola-query-campos" class="api-console-query-grid"></div>
                        <p class="api-console-note">
                            Solo se muestran los filtros que el controlador del endpoint seleccionado valida.
                            Los valores inválidos devuelven 422, también comprobable desde aquí.
                        </p>
                    </div>

                    {{-- Columna derecha: headers y body --}}
                    <div class="api-console-card">
                        <h3><i class="fas fa-list-check"></i> Headers y body</h3>

                        <label>Headers de la solicitud</label>
                        <pre id="consola-headers-preview" class="api-console-pre">Accept: application/json</pre>

                        <label for="consola-body">Body JSON (solo métodos con cuerpo)</label>
                        <textarea id="consola-body" rows="9" spellcheck="false" placeholder='{"clave":"valor"}' disabled></textarea>
                        <p id="consola-body-note" class="api-console-note">GET no envía body.</p>
                    </div>
                </div>

                <div class="api-console-actions">
                    <button type="button" class="api-btn" id="consola-enviar">
                        <i class="fas fa-paper-plane"></i> ENVIAR
                    </button>
                    <span id="consola-proceso" class="api-console-proceso" hidden>
                        <i class="fas fa-spinner fa-spin"></i> Solicitud en proceso…
                    </span>
                    <span id="consola-mensaje" class="api-console-mensaje" role="status" aria-live="polite"></span>
                </div>
            </div>
        </div>

        <div class="api-section">
            <div class="api-section__head">
                <h2><i class="fas fa-reply"></i> Respuesta</h2>
                <div class="api-console-resumen">
                    <span id="consola-status" class="api-badge api-badge--gris">—</span>
                    <span id="consola-duracion" class="api-badge api-badge--gris">— ms</span>
                    <span id="consola-tamano" class="api-badge api-badge--gris">— B</span>
                    <button type="button" class="api-btn api-btn--ghost" id="consola-copiar">
                        <i class="fas fa-copy"></i> Copiar
                    </button>
                </div>
            </div>
            <div class="api-section__body">
                <div class="api-tabs api-tabs--inner" role="tablist" aria-label="Detalle de la respuesta">
                    <button type="button" class="api-tab is-active" data-respuesta-tab="body" role="tab" aria-selected="true">Body</button>
                    <button type="button" class="api-tab" data-respuesta-tab="headers" role="tab" aria-selected="false">Headers</button>
                    <button type="button" class="api-tab" data-respuesta-tab="resultado" role="tab" aria-selected="false">Resultado</button>
                </div>
                <div id="consola-respuesta-body" class="api-tab-panel">
                    <pre id="consola-json" class="api-console-pre">Sin respuesta todavía. Pulsa ENVIAR para ejecutar una consulta GET.</pre>
                </div>
                <div id="consola-respuesta-headers" class="api-tab-panel" hidden>
                    <pre id="consola-respuesta-headers-lista" class="api-console-pre">Sin respuesta todavía.</pre>
                </div>
                <div id="consola-respuesta-resultado" class="api-tab-panel" hidden>
                    <div id="consola-resultado" class="api-console-resultado">Sin respuesta todavía.</div>
                </div>
            </div>
        </div>

        <div class="api-section">
            <div class="api-section__head">
                <h2><i class="fas fa-clock-rotate-left"></i> Historial temporal</h2>
                <button type="button" class="api-btn api-btn--ghost" id="consola-limpiar-historial">
                    Limpiar
                </button>
            </div>
            <div class="api-section__body">
                <p class="api-console-note" style="margin-top:0;">
                    Solo en memoria de esta página. No incluye tokens, headers de autorización ni cuerpos.
                    Al recargar se pierde.
                </p>
                <div id="consola-historial" class="api-console-historial">Sin solicitudes todavía.</div>
            </div>
        </div>
    </div>{{-- /vista-consola --}}
</div>

<script>
/**
 * Helper compartido del panel API (ping + consola).
 *
 * Centraliza:
 *  - Las cabeceras de las solicitudes fetch() al propio backend, incluida
 *    `ngrok-skip-browser-warning` para el dominio gratuito de ngrok.
 *  - La detección de la página de advertencia de ngrok, que puede llegar con
 *    HTTP 200 y Content-Type text/html en lugar del JSON de Laravel.
 *  - La validación del contrato JSON de la API (ok / code / message).
 *
 * No guarda tokens: el token se recibe como argumento y solo se usa para
 * construir el encabezado Authorization de esa petición concreta.
 */
window.ApiPanelHttp = (function () {
    'use strict';

    var CABECERA_NGROK = 'ngrok-skip-browser-warning';
    var VALOR_NGROK = 'true';

    function cabeceras(opciones) {
        opciones = opciones || {};

        var headers = {
            'Accept': 'application/json'
        };

        // Solo se usa en peticiones del mismo origen que hace este panel.
        headers[CABECERA_NGROK] = VALOR_NGROK;

        if (typeof opciones.token === 'string' && opciones.token !== '') {
            headers['Authorization'] = 'Bearer ' + opciones.token;
        }

        if (opciones.conCuerpo) {
            headers['Content-Type'] = 'application/json';
        }

        return headers;
    }

    function lineasPreview(opciones) {
        opciones = opciones || {};

        var lineas = [
            'Accept: application/json',
            CABECERA_NGROK + ': ' + VALOR_NGROK
        ];

        if (opciones.conToken) {
            lineas.push('Authorization: Bearer ' + '•'.repeat(12) + ' (token en memoria)');
        } else {
            lineas.push('Authorization: (sin token; los endpoints protegidos responderán 401)');
        }

        if (opciones.conCuerpo) {
            lineas.push('Content-Type: application/json');
        }

        return lineas;
    }

    function contratoApi(json) {
        return json !== null
            && typeof json === 'object'
            && !Array.isArray(json)
            && typeof json.ok === 'boolean'
            && typeof json.code === 'string';
    }

    function detectarAdvertencia(respuesta, texto) {
        var codigo = '';
        var tipo = '';

        try {
            codigo = (respuesta && respuesta.headers && respuesta.headers.get('ngrok-error-code')) || '';
        } catch (error) {
            codigo = '';
        }

        try {
            tipo = (respuesta && respuesta.headers && respuesta.headers.get('content-type')) || '';
        } catch (error) {
            tipo = '';
        }

        var cuerpo = typeof texto === 'string' ? texto : '';
        var pareceHtml = /text\/html/i.test(tipo) || /^\s*<(!doctype|html)/i.test(cuerpo);
        var codigoNgrok = /^ERR_NGROK_/i.test(codigo.trim());
        var mencionaNgrok = /ngrok/i.test(cuerpo);

        if (codigoNgrok || (pareceHtml && mencionaNgrok)) {
            return {
                esAdvertencia: true,
                codigo: codigoNgrok ? codigo.trim() : 'ERR_NGROK_6024',
                mensaje: 'ngrok devolvió su página de advertencia en lugar del JSON de la API'
                    + (codigoNgrok ? ' (' + codigo.trim() + ')' : ' (ERR_NGROK_6024)')
                    + '. Este panel ya envía ngrok-skip-browser-warning: true en sus fetch(). '
                    + 'Si el navegador la sigue mostrando al abrir el dominio directamente, '
                    + 'pulsa "Visit Site" en esa pestaña y vuelve a intentarlo.'
            };
        }

        return {
            esAdvertencia: false,
            codigo: '',
            mensaje: ''
        };
    }

    function mensajeNoJson(respuesta) {
        var tipo = '';

        try {
            tipo = (respuesta && respuesta.headers && respuesta.headers.get('content-type')) || '(no expuesto)';
        } catch (error) {
            tipo = '(no expuesto)';
        }

        return 'La respuesta no es JSON válido (Content-Type: ' + tipo + '). '
            + 'No se muestra el cuerpo para no presentar una página HTML como respuesta de la API. '
            + 'Revisa la ruta, el estado de ngrok o que Laravel esté levantado.';
    }

    return {
        cabeceras: cabeceras,
        lineasPreview: lineasPreview,
        contratoApi: contratoApi,
        detectarAdvertencia: detectarAdvertencia,
        mensajeNoJson: mensajeNoJson
    };
})();
</script>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const boton = document.getElementById('btn-probar-ping');

    if (!boton) {
        return;
    }

    const urlPing = @json(route('api.v1.ping', [], false));
    const salidaHttp = document.getElementById('ping-http');
    const salidaMs = document.getElementById('ping-ms');
    const salidaResultado = document.getElementById('ping-resultado');
    const salidaJson = document.getElementById('ping-json');
    const badgeApiRest = document.getElementById('badge-api-rest');

    boton.addEventListener('click', async function () {
        boton.disabled = true;
        const textoOriginal = boton.innerHTML;
        boton.innerHTML = '<i class="fas fa-spinner fa-spin"></i> PROBANDO…';

        salidaHttp.textContent = '…';
        salidaMs.textContent = '…';
        salidaResultado.textContent = 'Consultando…';
        salidaJson.textContent = 'Esperando respuesta de ' + urlPing + ' …';

        const inicio = performance.now();

        try {
            const respuesta = await fetch(urlPing, {
                method: 'GET',
                headers: window.ApiPanelHttp.cabeceras(),
                cache: 'no-store',
                credentials: 'omit'
            });

            const duracion = Math.round(performance.now() - inicio);
            const texto = await respuesta.text();

            let json = null;
            try {
                json = JSON.parse(texto);
            } catch (e) {
                json = null;
            }

            salidaHttp.textContent = respuesta.status;
            salidaMs.textContent = duracion + ' ms';

            const advertencia = window.ApiPanelHttp.detectarAdvertencia(respuesta, texto);
            const contratoValido = json !== null && window.ApiPanelHttp.contratoApi(json);

            // ngrok puede devolver HTTP 200 con su HTML de advertencia: no se
            // considera éxito solo por respuesta.ok ni se imprime ese HTML.
            if (advertencia.esAdvertencia) {
                salidaResultado.textContent = 'Advertencia de ngrok';
                salidaResultado.style.color = '#991b1b';
                salidaJson.textContent = advertencia.mensaje;

                if (badgeApiRest) {
                    badgeApiRest.textContent = 'ADVERTENCIA DE NGROK';
                    badgeApiRest.className = 'api-badge api-badge--error';
                }
            } else if (!contratoValido) {
                salidaResultado.textContent = 'Respuesta no válida';
                salidaResultado.style.color = '#991b1b';
                salidaJson.textContent = window.ApiPanelHttp.mensajeNoJson(respuesta);
            } else if (respuesta.ok && json.ok === true) {
                salidaResultado.textContent = 'Correcta';
                salidaResultado.style.color = '#166534';
                salidaJson.textContent = JSON.stringify(json, null, 2);

                if (badgeApiRest) {
                    badgeApiRest.textContent = 'VERIFICADA (' + respuesta.status + ')';
                    badgeApiRest.className = 'api-badge api-badge--ok';
                }
            } else {
                salidaResultado.textContent = 'Con incidencias';
                salidaResultado.style.color = '#991b1b';
                salidaJson.textContent = JSON.stringify(json, null, 2);
            }
        } catch (error) {
            const duracion = Math.round(performance.now() - inicio);

            salidaHttp.textContent = 'SIN RESPUESTA';
            salidaMs.textContent = duracion + ' ms';
            salidaResultado.textContent = 'Error de red';
            salidaResultado.style.color = '#991b1b';
            salidaJson.textContent = 'No se pudo completar la petición GET. ' +
                'Detalle: ' + (error && error.message ? error.message : String(error)) +
                ' Comprueba que el servidor Laravel esté levantado y que la URL sea accesible desde el navegador.';

            if (badgeApiRest) {
                badgeApiRest.textContent = 'SIN RESPUESTA';
                badgeApiRest.className = 'api-badge api-badge--error';
            }
        } finally {
            boton.disabled = false;
            boton.innerHTML = textoOriginal;
        }
    });
});
</script>

<script>
/**
 * Consola de pruebas API (solo GET).
 *
 * Reglas de seguridad:
 *  - Solo construye URLs del mismo origen bajo /api/v1.
 *  - Solo ejecuta métodos GET en esta versión.
 *  - El token vive únicamente en memoria (variable + input password).
 *  - El historial no guarda token, headers de autorización ni cuerpos.
 *  - Ninguna solicitud se ejecuta al cargar: solo con el botón ENVIAR.
 */
document.addEventListener('DOMContentLoaded', function () {
    const botonesVista = document.querySelectorAll('[data-vista]');
    const vistas = {
        estado: document.getElementById('vista-estado'),
        consola: document.getElementById('vista-consola')
    };

    botonesVista.forEach(function (boton) {
        boton.addEventListener('click', function () {
            const destino = boton.dataset.vista;

            botonesVista.forEach(function (b) {
                const activo = b.dataset.vista === destino;
                b.classList.toggle('is-active', activo);
                b.setAttribute('aria-selected', activo ? 'true' : 'false');
            });

            Object.keys(vistas).forEach(function (clave) {
                if (vistas[clave]) {
                    vistas[clave].hidden = clave !== destino;
                }
            });
        });
    });

    const endpointSelect = document.getElementById('consola-endpoint');
    const metodoSelect = document.getElementById('consola-metodo');
    const urlInput = document.getElementById('consola-url');
    const tokenInput = document.getElementById('consola-token');
    const verTokenBtn = document.getElementById('consola-ver-token');
    const rutaParams = document.getElementById('consola-ruta-params');
    const queryCampos = document.getElementById('consola-query-campos');
    const headersPreview = document.getElementById('consola-headers-preview');
    const bodyInput = document.getElementById('consola-body');
    const bodyNote = document.getElementById('consola-body-note');
    const avisoMetodo = document.getElementById('consola-aviso-metodo');
    const enviarBtn = document.getElementById('consola-enviar');
    const proceso = document.getElementById('consola-proceso');
    const mensaje = document.getElementById('consola-mensaje');
    const statusEl = document.getElementById('consola-status');
    const duracionEl = document.getElementById('consola-duracion');
    const tamanoEl = document.getElementById('consola-tamano');
    const jsonEl = document.getElementById('consola-json');
    const headersListaEl = document.getElementById('consola-respuesta-headers-lista');
    const resultadoEl = document.getElementById('consola-resultado');
    const copiarBtn = document.getElementById('consola-copiar');
    const historialEl = document.getElementById('consola-historial');
    const limpiarHistorialBtn = document.getElementById('consola-limpiar-historial');

    if (!endpointSelect || !enviarBtn) {
        return;
    }

    const modulos = @json($modulos, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);

    // Filtros reales que valida cada controlador (fuente: app/Http/Controllers/Api).
    const PARAMS_POR_RUTA = {
        'api.v1.ping': [],
        'api.v1.mesas.index': ['page', 'per_page', 'estado'],
        'api.v1.mesas.show': [],
        'api.v1.productos.index': ['page', 'per_page', 'activo', 'requiere_cocina'],
        'api.v1.productos.show': [],
        'api.v1.categorias.index': [],
        'api.v1.clientes.index': ['page', 'per_page', 'buscar', 'nombre', 'telefono', 'identificacion', 'activo'],
        'api.v1.clientes.show': [],
        'api.v1.ventas.index': ['page', 'per_page', 'estado', 'fecha_desde', 'fecha_hasta', 'mesa_id', 'cliente_id', 'usuario_id', 'mesero_responsable_id'],
        'api.v1.ventas.show': [],
        'api.v1.cuentas.index': ['page', 'per_page', 'estado', 'venta_id', 'cliente_id', 'buscar'],
        'api.v1.cuentas.show': [],
        'api.v1.comandas.index': ['page', 'per_page', 'estado', 'mesa_id', 'venta_id', 'cliente_id', 'usuario_id', 'fecha_desde', 'fecha_hasta'],
        'api.v1.comandas.show': [],
        'api.v1.cocina.pendientes': ['page', 'per_page', 'mesa_id', 'venta_id', 'comanda_id', 'estado', 'fecha_desde', 'fecha_hasta'],
        'api.v1.facturas.index': ['page', 'per_page', 'estado', 'fecha_desde', 'fecha_hasta', 'venta_id', 'cuenta_id', 'usuario_id'],
        'api.v1.facturas.show': [],
        'api.v1.auth.me': []
    };

    const HINTS = {
        page: '1',
        per_page: '20 (máx. 100)',
        estado: 'según módulo',
        fecha_desde: 'YYYY-MM-DD',
        fecha_hasta: 'YYYY-MM-DD',
        mesero_responsable_id: 'ID',
        mesa_id: 'ID',
        venta_id: 'ID',
        cuenta_id: 'ID',
        cliente_id: 'ID',
        usuario_id: 'ID',
        comanda_id: 'ID',
        buscar: 'texto',
        nombre: 'texto',
        telefono: 'texto',
        identificacion: 'texto',
        activo: '0 | 1 | todos',
        requiere_cocina: '0 | 1'
    };

    // Solo lectura: única lista de métodos ejecutables en esta versión.
    const METODOS_EJECUTABLES = ['GET'];
    const MAX_HISTORIAL = 20;
    const TIMEOUT_MS = 30000;
    const HEADERS_RESPUESTA_PERMITIDOS = [
        'content-type', 'content-length', 'cache-control', 'pragma', 'date', 'expires',
        'vary', 'retry-after', 'x-ratelimit-limit', 'x-ratelimit-remaining', 'x-request-id'
    ];

    const endpoints = [];

    Object.keys(modulos).forEach(function (nombreModulo) {
        const modulo = modulos[nombreModulo];

        (modulo.rutas || []).forEach(function (ruta) {
            if (typeof ruta.uri !== 'string' || ruta.uri.indexOf('/api/v1') !== 0) {
                return;
            }

            endpoints.push({
                modulo: nombreModulo,
                metodo: ruta.metodo,
                uri: ruta.uri,
                nombre: ruta.nombre,
                protegida: !!ruta.protegida
            });
        });
    });

    const historial = [];
    let ultimaRespuesta = '';

    function endpointActual() {
        return endpoints[Number(endpointSelect.value)] || null;
    }

    function mostrarMensaje(texto, tipo) {
        mensaje.textContent = texto || '';
        mensaje.className = 'api-console-mensaje' + (tipo ? ' api-console-mensaje--' + tipo : '');
    }

    function clasePorStatus(status) {
        if (status >= 200 && status < 300) {
            return 'api-badge--ok';
        }

        if (status >= 400 && status < 500) {
            return 'api-badge--pendiente';
        }

        if (status >= 500) {
            return 'api-badge--error';
        }

        return 'api-badge--gris';
    }

    function pintarBadge(elemento, texto, clase) {
        elemento.textContent = texto;
        elemento.className = 'api-badge ' + clase;
    }

    function construirUrl() {
        const endpoint = endpointActual();

        if (!endpoint) {
            urlInput.value = '';
            return;
        }

        let uri = endpoint.uri;

        rutaParams.querySelectorAll('[data-ruta-param]').forEach(function (input) {
            const nombre = input.dataset.rutaParam;
            const valor = input.value.trim();
            uri = uri.split('{' + nombre + '}').join(valor === '' ? '{' + nombre + '}' : encodeURIComponent(valor));
        });

        const parametros = new URLSearchParams();

        queryCampos.querySelectorAll('[data-query-param]').forEach(function (input) {
            const valor = input.value.trim();

            if (valor !== '') {
                parametros.append(input.dataset.queryParam, valor);
            }
        });

        const cadena = parametros.toString();
        urlInput.value = uri + (cadena !== '' ? '?' + cadena : '');
    }

    function actualizarHeaders() {
        const metodo = metodoSelect.value || 'GET';
        const conCuerpo = metodo !== 'GET' && metodo !== 'HEAD';

        headersPreview.textContent = window.ApiPanelHttp.lineasPreview({
            conToken: tokenInput.value.trim() !== '',
            conCuerpo: conCuerpo
        }).join('\n');
    }

    function actualizarCuerpo() {
        const metodo = metodoSelect.value || 'GET';
        const conCuerpo = metodo !== 'GET' && metodo !== 'HEAD';

        bodyInput.disabled = !conCuerpo;
        bodyNote.textContent = conCuerpo
            ? 'El JSON se valida antes de enviar. En esta versión los métodos con cuerpo están deshabilitados.'
            : 'GET no envía body.';
    }

    function renderizarRutaParams(endpoint) {
        rutaParams.textContent = '';

        const nombres = [];
        const coincidencias = endpoint.uri.matchAll(/\{([^}]+)\}/g);

        for (const coincidencia of coincidencias) {
            nombres.push(coincidencia[1]);
        }

        if (nombres.length === 0) {
            const nota = document.createElement('p');
            nota.className = 'api-console-note';
            nota.style.margin = '0';
            nota.textContent = 'Sin parámetros de ruta.';
            rutaParams.appendChild(nota);
            return;
        }

        nombres.forEach(function (nombre) {
            const contenedor = document.createElement('div');
            contenedor.className = 'api-console-campo';

            const label = document.createElement('label');
            label.textContent = nombre;

            const input = document.createElement('input');
            input.type = 'text';
            input.dataset.rutaParam = nombre;
            input.placeholder = '{' + nombre + '}';
            input.autocomplete = 'off';
            input.spellcheck = false;
            input.addEventListener('input', construirUrl);

            contenedor.appendChild(label);
            contenedor.appendChild(input);
            rutaParams.appendChild(contenedor);
        });
    }

    function renderizarQueryParams(endpoint) {
        queryCampos.textContent = '';

        const admitidos = PARAMS_POR_RUTA[endpoint.nombre] || [];

        if (admitidos.length === 0) {
            const nota = document.createElement('p');
            nota.className = 'api-console-note';
            nota.style.margin = '0';
            nota.textContent = 'Este endpoint no admite filtros de consulta.';
            queryCampos.appendChild(nota);
            return;
        }

        admitidos.forEach(function (nombre) {
            const contenedor = document.createElement('div');
            contenedor.className = 'api-console-campo';

            const label = document.createElement('label');
            label.textContent = nombre;

            const input = document.createElement('input');
            input.type = 'text';
            input.dataset.queryParam = nombre;
            input.placeholder = HINTS[nombre] || '';
            input.autocomplete = 'off';
            input.spellcheck = false;
            input.addEventListener('input', construirUrl);

            contenedor.appendChild(label);
            contenedor.appendChild(input);
            queryCampos.appendChild(contenedor);
        });
    }

    function renderizarEndpoint() {
        const endpoint = endpointActual();

        if (!endpoint) {
            enviarBtn.disabled = true;
            mostrarMensaje('No se encontraron rutas registradas bajo /api/v1.', 'error');
            return;
        }

        metodoSelect.textContent = '';

        const opcionMetodo = document.createElement('option');
        opcionMetodo.value = endpoint.metodo;
        opcionMetodo.textContent = endpoint.metodo;
        metodoSelect.appendChild(opcionMetodo);

        const ejecutable = METODOS_EJECUTABLES.indexOf(endpoint.metodo) !== -1;
        enviarBtn.disabled = !ejecutable;

        if (ejecutable) {
            avisoMetodo.hidden = true;
            avisoMetodo.textContent = '';
            mostrarMensaje('');
        } else {
            avisoMetodo.hidden = false;
            avisoMetodo.textContent = 'El método ' + endpoint.metodo + ' está registrado, pero su ejecución está ' +
                'deshabilitada en esta versión. Solo se permiten consultas GET.';
            mostrarMensaje('Método ' + endpoint.metodo + ' deshabilitado.', 'warn');
        }

        renderizarRutaParams(endpoint);
        renderizarQueryParams(endpoint);
        construirUrl();
        actualizarHeaders();
        actualizarCuerpo();
    }

    // Poblar el selector con el registro real, agrupado por módulo.
    const grupos = {};

    endpoints.forEach(function (endpoint, indice) {
        if (!grupos[endpoint.modulo]) {
            const grupo = document.createElement('optgroup');
            grupo.label = endpoint.modulo;
            grupos[endpoint.modulo] = grupo;
            endpointSelect.appendChild(grupo);
        }

        const opcion = document.createElement('option');
        opcion.value = String(indice);
        opcion.textContent = endpoint.metodo + ' ' + endpoint.uri + ' · ' + endpoint.nombre;
        grupos[endpoint.modulo].appendChild(opcion);
    });

    const indicePing = endpoints.findIndex(function (endpoint) {
        return endpoint.nombre === 'api.v1.ping';
    });

    endpointSelect.value = String(indicePing >= 0 ? indicePing : 0);
    renderizarEndpoint();

    endpointSelect.addEventListener('change', renderizarEndpoint);
    tokenInput.addEventListener('input', actualizarHeaders);

    verTokenBtn.addEventListener('click', function () {
        const oculto = tokenInput.type === 'password';
        tokenInput.type = oculto ? 'text' : 'password';
        verTokenBtn.textContent = oculto ? 'Ocultar' : 'Ver';
    });

    // Pestañas internas de la respuesta.
    const tabsRespuesta = document.querySelectorAll('[data-respuesta-tab]');
    const panelesRespuesta = {
        body: document.getElementById('consola-respuesta-body'),
        headers: document.getElementById('consola-respuesta-headers'),
        resultado: document.getElementById('consola-respuesta-resultado')
    };

    tabsRespuesta.forEach(function (tab) {
        tab.addEventListener('click', function () {
            const destino = tab.dataset.respuestaTab;

            tabsRespuesta.forEach(function (t) {
                const activo = t.dataset.respuestaTab === destino;
                t.classList.toggle('is-active', activo);
                t.setAttribute('aria-selected', activo ? 'true' : 'false');
            });

            Object.keys(panelesRespuesta).forEach(function (clave) {
                if (panelesRespuesta[clave]) {
                    panelesRespuesta[clave].hidden = clave !== destino;
                }
            });
        });
    });

    function renderizarHistorial() {
        historialEl.textContent = '';

        if (historial.length === 0) {
            historialEl.textContent = 'Sin solicitudes todavía.';
            return;
        }

        historial.forEach(function (item) {
            const fila = document.createElement('div');
            fila.className = 'api-console-historial__item';

            const metodo = document.createElement('span');
            metodo.className = 'api-method';
            metodo.textContent = item.metodo;

            const ruta = document.createElement('code');
            ruta.textContent = item.ruta;

            const status = document.createElement('span');
            const esNumero = typeof item.status === 'number';
            pintarBadge(status, String(item.status), esNumero ? clasePorStatus(item.status) : 'api-badge--error');

            const resultado = document.createElement('span');
            resultado.textContent = item.ok ? 'OK' : 'Error';

            const hora = document.createElement('span');
            hora.style.color = '#64748b';
            hora.textContent = item.hora;

            fila.appendChild(metodo);
            fila.appendChild(ruta);
            fila.appendChild(status);
            fila.appendChild(resultado);
            fila.appendChild(hora);
            historialEl.appendChild(fila);
        });
    }

    function registrarHistorial(metodo, ruta, status, ok) {
        historial.unshift({
            metodo: metodo,
            ruta: ruta,
            status: status,
            ok: ok,
            hora: new Date().toLocaleTimeString()
        });

        if (historial.length > MAX_HISTORIAL) {
            historial.length = MAX_HISTORIAL;
        }

        renderizarHistorial();
    }

    limpiarHistorialBtn.addEventListener('click', function () {
        historial.length = 0;
        renderizarHistorial();
        mostrarMensaje('Historial limpiado.', 'ok');
    });

    copiarBtn.addEventListener('click', async function () {
        if (ultimaRespuesta === '') {
            mostrarMensaje('Todavía no hay una respuesta para copiar.', 'warn');
            return;
        }

        try {
            await navigator.clipboard.writeText(ultimaRespuesta);
            mostrarMensaje('Respuesta copiada al portapapeles.', 'ok');
        } catch (error) {
            // Respaldo para navegadores sin Clipboard API.
            const area = document.createElement('textarea');
            area.value = ultimaRespuesta;
            area.style.position = 'fixed';
            area.style.opacity = '0';
            document.body.appendChild(area);
            area.select();

            try {
                document.execCommand('copy');
                mostrarMensaje('Respuesta copiada al portapapeles.', 'ok');
            } catch (fallo) {
                mostrarMensaje('No se pudo copiar automáticamente. Selecciona el texto manualmente.', 'warn');
            }

            area.remove();
        }
    });

    enviarBtn.addEventListener('click', async function () {
        const endpoint = endpointActual();
        const metodo = metodoSelect.value || 'GET';

        if (!endpoint) {
            mostrarMensaje('Selecciona un endpoint registrado.', 'error');
            return;
        }

        // Validación de JSON antes de enviar (para futuros métodos con cuerpo).
        let cuerpo;
        const conCuerpo = metodo !== 'GET' && metodo !== 'HEAD';

        if (conCuerpo) {
            const texto = bodyInput.value.trim();

            if (texto !== '') {
                try {
                    cuerpo = JSON.stringify(JSON.parse(texto));
                } catch (error) {
                    mostrarMensaje('El body no es JSON válido: ' + error.message, 'error');
                    return;
                }
            }
        }

        if (METODOS_EJECUTABLES.indexOf(metodo) === -1) {
            mostrarMensaje('Solo se permiten solicitudes GET en esta versión.', 'warn');
            return;
        }

        const urlTexto = urlInput.value.trim();
        let url = null;

        try {
            url = new URL(urlTexto, window.location.origin);
        } catch (error) {
            mostrarMensaje('La URL no es válida.', 'error');
            return;
        }

        if (url.origin !== window.location.origin) {
            mostrarMensaje('Solo se permite el mismo host. No se aceptan URLs externas.', 'error');
            return;
        }

        if (url.pathname.indexOf('/api/v1/') !== 0) {
            mostrarMensaje('La URL debe comenzar por /api/v1/.', 'error');
            return;
        }

        const patron = new RegExp(
            '^' + endpoint.uri.replace(/[.*+?^${}()|[\]\\]/g, '\\$&').replace(/\{[^}]+\}/g, '[^/]+') + '$'
        );

        if (!patron.test(url.pathname)) {
            mostrarMensaje('La URL no corresponde al endpoint seleccionado. Usa el selector o completa sus parámetros.', 'error');
            return;
        }

        if (urlTexto.indexOf('{') !== -1) {
            mostrarMensaje('Completa todos los parámetros de ruta antes de enviar.', 'warn');
            return;
        }

        // Helper compartido: Accept, encabezado de ngrok y, si hay token, el
        // Authorization de esta petición. El token no se guarda en el helper.
        const token = tokenInput.value.trim();
        const headers = window.ApiPanelHttp.cabeceras({
            token: token,
            conCuerpo: conCuerpo
        });

        enviarBtn.disabled = true;
        proceso.hidden = false;
        mostrarMensaje('');
        jsonEl.textContent = 'Esperando respuesta de ' + url.pathname + url.search + ' …';
        headersListaEl.textContent = 'Esperando respuesta…';
        resultadoEl.textContent = 'Solicitud en proceso…';
        pintarBadge(statusEl, '…', 'api-badge--gris');
        duracionEl.textContent = '— ms';
        tamanoEl.textContent = '— B';

        const inicio = performance.now();
        const controlador = new AbortController();
        const temporizador = setTimeout(function () {
            controlador.abort();
        }, TIMEOUT_MS);

        try {
            const respuesta = await fetch(url.toString(), {
                method: metodo,
                headers: headers,
                cache: 'no-store',
                credentials: 'omit',
                signal: controlador.signal,
                body: conCuerpo ? cuerpo : undefined
            });

            const duracion = Math.round(performance.now() - inicio);
            const texto = await respuesta.text();
            let json = null;

            if (texto !== '') {
                try {
                    json = JSON.parse(texto);
                } catch (error) {
                    json = null;
                }
            }

            const advertencia = window.ApiPanelHttp.detectarAdvertencia(respuesta, texto);
            const contratoValido = json !== null && window.ApiPanelHttp.contratoApi(json);

            if (advertencia.esAdvertencia) {
                // No se presenta el HTML de ngrok como respuesta de la API.
                ultimaRespuesta = '';
                jsonEl.textContent = advertencia.mensaje;
            } else if (!contratoValido) {
                ultimaRespuesta = '';
                jsonEl.textContent = window.ApiPanelHttp.mensajeNoJson(respuesta);
            } else {
                ultimaRespuesta = JSON.stringify(json, null, 2);
                jsonEl.textContent = ultimaRespuesta;
            }

            pintarBadge(statusEl, String(respuesta.status), clasePorStatus(respuesta.status));
            duracionEl.textContent = duracion + ' ms';
            duracionEl.className = 'api-badge ' + clasePorStatus(respuesta.status);
            tamanoEl.textContent = new Blob([texto]).size + ' B';
            tamanoEl.className = 'api-badge ' + clasePorStatus(respuesta.status);

            const lineasHeaders = [];
            HEADERS_RESPUESTA_PERMITIDOS.forEach(function (nombre) {
                const valor = respuesta.headers.get(nombre);

                if (valor !== null) {
                    lineasHeaders.push(nombre + ': ' + valor);
                }
            });

            headersListaEl.textContent = lineasHeaders.length > 0
                ? lineasHeaders.join('\n')
                : '(El navegador no expone headers adicionales para esta respuesta.)';

            const lineasResultado = [
                'Estado HTTP: ' + respuesta.status + ' ' + (respuesta.statusText || ''),
                'Duración: ' + duracion + ' ms',
                'Tamaño: ' + new Blob([texto]).size + ' B',
                'Content-Type: ' + (respuesta.headers.get('content-type') || '(no expuesto)')
            ];

            if (json !== null && typeof json === 'object' && !Array.isArray(json)) {
                if (json.code) {
                    lineasResultado.push('Código lógico: ' + json.code);
                }

                if (json.message) {
                    lineasResultado.push('Mensaje: ' + json.message);
                }

                if (json.ok === false && json.errors && typeof json.errors === 'object') {
                    lineasResultado.push('Errores: ' + JSON.stringify(json.errors));
                }
            }

            resultadoEl.textContent = lineasResultado.join('\n');

            if (advertencia.esAdvertencia) {
                mostrarMensaje(advertencia.mensaje, 'error');
            } else if (!contratoValido) {
                mostrarMensaje('La respuesta no es el JSON esperado de la API.', 'error');
            } else {
                mostrarMensaje(
                    respuesta.ok ? 'Solicitud completada correctamente.' : 'La API respondió con un error controlado.',
                    respuesta.ok ? 'ok' : 'warn'
                );
            }

            registrarHistorial(
                metodo,
                url.pathname + url.search,
                advertencia.esAdvertencia ? 'NGROK' : respuesta.status,
                contratoValido && respuesta.ok
            );
        } catch (error) {
            const duracion = Math.round(performance.now() - inicio);
            const abortada = error && error.name === 'AbortError';
            const detalle = abortada
                ? 'La solicitud superó el límite de ' + (TIMEOUT_MS / 1000) + ' segundos.'
                : (error && error.message ? error.message : String(error));

            ultimaRespuesta = '';
            pintarBadge(statusEl, 'SIN RESPUESTA', 'api-badge--error');
            duracionEl.textContent = duracion + ' ms';
            duracionEl.className = 'api-badge api-badge--error';
            tamanoEl.textContent = '— B';
            tamanoEl.className = 'api-badge api-badge--gris';
            jsonEl.textContent = 'No se pudo completar la solicitud.\n\n' + detalle;
            headersListaEl.textContent = 'Sin headers: la solicitud no obtuvo respuesta.';
            resultadoEl.textContent = 'Error de conexión.\n\n' + detalle;
            mostrarMensaje('Error de conexión. Revisa que Laravel esté levantado y que el host sea accesible.', 'error');
            registrarHistorial(metodo, url.pathname + url.search, 'ERR', false);
        } finally {
            clearTimeout(temporizador);
            proceso.hidden = true;
            enviarBtn.disabled = METODOS_EJECUTABLES.indexOf(metodoSelect.value || 'GET') === -1;
            actualizarHeaders();
        }
    });
});
</script>
@endsection
