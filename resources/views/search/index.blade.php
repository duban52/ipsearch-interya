@extends('layouts.app')

@section('title', 'Buscador')

@section('content')
<div class="row">
    <div class="col-lg-8 mx-auto">
        <div class="d-flex align-items-center justify-content-between mb-4">
            <div>
                <h1 class="h3 mb-1">Buscador de dispositivos</h1>
                <p class="text-muted mb-0 small">Busca por MAC, o por nombre, documento o número de abonado, para identificar la IP asociada en nuestra infraestructura.</p>
            </div>
        </div>

        <div class="card shadow-sm mb-4">
            <div class="card-body p-4">
                <form id="macForm" autocomplete="off">
                    @csrf
                    <label class="form-label fw-semibold" for="mac">MAC, nombre, documento o número de abonado</label>
                    <div class="input-group input-group-lg">
                        <span class="input-group-text"><i class="bi bi-upc-scan"></i></span>
                        <input type="text" class="form-control" id="mac" name="mac"
                               placeholder="AA:BB:CC:DD:EE:FF · Juan Pérez · 1032456789" maxlength="100" required autofocus>
                        <button type="submit" class="btn btn-primary px-4" id="btnSearch">
                            <i class="bi bi-search me-2"></i>Buscar dispositivo
                        </button>
                    </div>
                    <div class="form-text">
                        <strong>MAC:</strong> <code>AA:BB:CC:DD:EE:FF</code>, <code>AA-BB-CC-DD-EE-FF</code> o <code>AABBCCDDEEFF</code>.
                        Es la búsqueda más fiable: encuentra cualquier equipo conectado.
                    </div>
                    <div class="alert alert-info small mt-3 mb-0 d-flex gap-2 align-items-start">
                        <i class="bi bi-info-circle-fill mt-1"></i>
                        <div>
                            <strong>Nombre, documento o abonado</strong> se buscan solo en lo que está escrito en el router:
                            usuario y comentario de las cuentas PPPoE, y comentario y active host de los leases DHCP.
                            <strong>Muchos leases solo tienen IP y MAC</strong>: esos clientes no aparecen por nombre ni por documento;
                            para ellos usa la MAC. Los números deben ir completos (el abonado 123 no encuentra el 1234).
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <div id="searchProgress" class="d-none mb-4">
            <div class="card shadow-sm">
                <div class="card-body d-flex align-items-center gap-3">
                    <div class="spinner-border text-primary" role="status"></div>
                    <div>
                        <div class="fw-semibold">Consultando routers&hellip;</div>
                        <div class="small text-muted">Se están consultando todos los routers activos de la infraestructura.</div>
                    </div>
                </div>
            </div>
        </div>

        <div id="resultsContainer" class="d-none"></div>

        @if ($recent->isNotEmpty())
            <div class="card shadow-sm mt-4">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span class="fw-semibold">Búsquedas recientes</span>
                    <a href="{{ route('search.history') }}" class="small">Ver historial completo</a>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover mb-0 align-middle small">
                        <thead>
                            <tr>
                                <th>Búsqueda</th>
                                <th>IP</th>
                                <th>Resultados</th>
                                <th>Estado</th>
                                <th>Fecha</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($recent as $s)
                                <tr>
                                    <td class="{{ $s->mac_normalized ? 'font-monospace' : '' }}">{{ $s->mac_normalized ?? $s->mac_input }}</td>
                                    <td class="font-monospace">{{ $s->ip_address ?? '—' }}</td>
                                    <td><span class="badge bg-secondary">{{ $s->result_count }}</span></td>
                                    <td>
                                        @switch($s->status)
                                            @case('completed')<span class="badge bg-success">Completa</span>@break
                                            @case('partial')<span class="badge bg-warning text-dark">Parcial</span>@break
                                            @case('no_results')<span class="badge bg-secondary">Sin resultados</span>@break
                                            @case('error')<span class="badge bg-danger">Error</span>@break
                                            @default<span class="badge bg-secondary">{{ $s->status }}</span>
                                        @endswitch
                                    </td>
                                    <td>{{ $s->created_at->diffForHumans() }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif
    </div>
</div>
@endsection

@push('scripts')
<script>
const macInput = document.getElementById('mac');
const form = document.getElementById('macForm');
const btn = document.getElementById('btnSearch');
const progress = document.getElementById('searchProgress');
const container = document.getElementById('resultsContainer');

form.addEventListener('submit', async function (e) {
    e.preventDefault();
    const mac = macInput.value.trim();
    if (!mac) return;

    btn.disabled = true;
    progress.classList.remove('d-none');
    container.classList.add('d-none');

    try {
        const res = await fetch("{{ route('search.perform') }}", {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('input[name="_token"]').value,
            },
            body: JSON.stringify({ mac }),
        });

        const data = await res.json();

        if (!res.ok) {
            const msg = data.message || data.errors?.mac?.[0] || 'No se pudo completar la búsqueda.';
            renderError(msg);
            return;
        }

        renderResults(data);
    } catch (err) {
        renderError('Error de red. Intenta nuevamente.');
    } finally {
        btn.disabled = false;
        progress.classList.add('d-none');
    }
});

function renderError(message) {
    container.innerHTML = `
        <div class="alert alert-warning d-flex gap-2 align-items-start">
            <i class="bi bi-exclamation-triangle-fill mt-1"></i>
            <div>${escapeHtml(message)}</div>
        </div>`;
    container.classList.remove('d-none');
}

const MECHANISM_LABEL = {
    pppoe_active: 'PPPoE activo',
    dhcp_active: 'DHCP activo',
    arp_complete: 'ARP',
    dhcp_static: 'DHCP estático',
    hotspot_binding: 'Hotspot binding',
};

function mechanismsOf(result) {
    const list = (result.mechanisms && result.mechanisms.length) ? result.mechanisms : [result.mechanism];
    return list.map(m => MECHANISM_LABEL[m] || m);
}

function activeBadge(result) {
    return result.is_active_match
        ? '<span class="badge bg-success">Activo</span>'
        : '<span class="badge bg-secondary">Histórico</span>';
}

// Aviso cuando la búsqueda no cubrió toda la red: routers caídos o routers
// que respondieron solo en parte (algún endpoint sin respuesta).
function coverageNotice(data) {
    const failed = (data.failures || []).map(f => f.router);
    const partial = data.partial_routers || [];
    if (failed.length === 0 && partial.length === 0) return '';

    const parts = [];
    if (failed.length) parts.push(`sin respuesta: <strong>${failed.map(escapeHtml).join(', ')}</strong>`);
    if (partial.length) parts.push(`respuesta incompleta: <strong>${partial.map(escapeHtml).join(', ')}</strong>`);

    return `<div class="alert alert-warning d-flex gap-2 align-items-start small">
        <i class="bi bi-exclamation-triangle-fill mt-1"></i>
        <div>Cobertura parcial — ${parts.join(' · ')}. El dispositivo podría estar en un router no consultado.</div>
    </div>`;
}

function renderResults(data) {
    const statusLabel = {
        completed: 'Completa',
        partial: 'Parcial',
        no_results: 'Sin resultados',
        error: 'Error',
        no_routers: 'Sin routers activos',
    }[data.status] || data.status;

    const statusBadge = {
        completed: 'bg-success',
        partial: 'bg-warning text-dark',
        no_results: 'bg-secondary',
        error: 'bg-danger',
        no_routers: 'bg-secondary',
    }[data.status] || 'bg-secondary';

    const isText = data.search_type === 'text';
    const subject = isText
        ? `<strong>«${escapeHtml(data.query)}»</strong>`
        : `la MAC <strong class="font-monospace">${escapeHtml(data.mac)}</strong>`;

    if (!data.results || data.results.length === 0) {
        let msg;
        if (data.status === 'no_routers') {
            msg = 'No hay routers activos configurados. Contacta al administrador.';
        } else if (isText) {
            msg = `No encontramos ningún dispositivo conectado para ${subject}.
                <div class="mt-2 small">La búsqueda por texto solo revisa el usuario y el comentario de las cuentas PPPoE y el
                comentario y active host de los leases DHCP. Si el cliente tiene un lease sin comentario (solo IP y MAC),
                <strong>no se puede encontrar por nombre ni por documento: búscalo por MAC</strong>.</div>`;
        } else {
            msg = `No encontramos una dirección IP asociada a ${subject} en los routers disponibles.`;
        }
        container.innerHTML = coverageNotice(data) + truncatedNotice(data)
            + `<div class="alert alert-info d-flex gap-2 align-items-start"><i class="bi bi-info-circle-fill mt-1"></i><div>${msg}</div></div>`
            + unresolvedBlock(data);
        container.classList.remove('d-none');
        bindOpenButtons();
        return;
    }

    // El primer resultado es el principal; el resto se ofrece como información
    // secundaria (por ejemplo, la misma MAC en otro router).
    const primary = data.results[0];
    const others = data.results.slice(1);

    let html = coverageNotice(data) + truncatedNotice(data) + `
        <div class="card shadow-sm">
            <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                <div>
                    <div class="fw-semibold">Resultado para ${isText ? '«' + escapeHtml(data.query) + '»' : '<span class="font-monospace">' + escapeHtml(data.mac) + '</span>'}</div>
                    <div class="small text-muted">
                        ${data.count} ${data.count === 1 ? 'dispositivo' : 'dispositivos'}
                        &middot; ${data.reachable}/${data.total_routers} routers consultados
                        &middot; ${data.duration_ms} ms
                    </div>
                </div>
                <span class="badge ${statusBadge}">${statusLabel}</span>
            </div>
            <div class="card-body">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
                    <div>
                        <div class="text-muted small">Dirección IP</div>
                        <div class="display-6 font-monospace fw-bold">${escapeHtml(primary.ip_address)}</div>
                        <div class="small">
                            <i class="bi bi-router me-1"></i>${escapeHtml(primary.router_name)}
                            ${primary.municipality ? ' &middot; ' + escapeHtml(primary.municipality) : ''}
                        </div>
                        <div class="mt-2 d-flex flex-wrap gap-1">
                            ${mechanismsOf(primary).map((label, i) => `<span class="badge ${i === 0 ? 'bg-success' : 'bg-secondary'}">${escapeHtml(label)}</span>`).join('')}
                            ${primary.is_active_match ? '<span class="badge bg-success">Activo</span>' : '<span class="badge bg-secondary">Histórico</span>'}
                            ${primary.hostname ? `<span class="badge bg-light text-dark border"><i class="bi bi-pc-display me-1"></i>${escapeHtml(primary.hostname)}</span>` : ''}
                        </div>
                        ${primary.mac_address && isText ? `<div class="small mt-2">MAC <span class="font-monospace">${escapeHtml(primary.mac_address)}</span></div>` : ''}
                        ${matchLine(primary)}
                    </div>
                    <button class="btn btn-primary px-4" data-ip="${escapeHtml(primary.ip_address)}">
                        <i class="bi bi-box-arrow-up-right me-2"></i>Abrir dispositivo
                    </button>
                </div>
            </div>`;

    if (others.length > 0) {
        html += `
            <details class="border-top">
                <summary class="px-3 py-2 small text-muted" style="cursor: pointer;">
                    ${others.length} ${others.length === 1 ? 'resultado adicional' : 'resultados adicionales'}
                    (misma MAC en otro equipo o con otra IP)
                </summary>
                <div class="table-responsive">
                    <table class="table table-sm table-hover mb-0 align-middle">
                        <thead>
                            <tr><th>IP</th><th>Router</th><th>Mecanismo</th><th>Estado</th>${isText ? '<th>Coincidencia</th>' : ''}<th></th></tr>
                        </thead>
                        <tbody>`;

        others.forEach(r => {
            html += `
                <tr>
                    <td class="font-monospace fw-semibold">${escapeHtml(r.ip_address)}</td>
                    <td class="small">${escapeHtml(r.router_name)}</td>
                    <td class="small">${mechanismsOf(r).map(l => escapeHtml(l)).join(', ')}</td>
                    <td>${activeBadge(r)}</td>
                    ${isText ? `<td class="small">${matchLine(r, true)}</td>` : ''}
                    <td><button class="btn btn-sm btn-outline-primary" data-ip="${escapeHtml(r.ip_address)}">Abrir</button></td>
                </tr>`;
        });

        html += '</tbody></table></div></details>';
    }

    html += '</div>' + unresolvedBlock(data);
    container.innerHTML = html;
    container.classList.remove('d-none');
    bindOpenButtons();
}

// En qué campo del router coincidió la búsqueda por texto.
function matchLine(r, compact = false) {
    if (!r.matched_field) return '';
    const value = `«${escapeHtml(r.matched_value)}»`;
    return compact
        ? `${escapeHtml(r.matched_field)}: ${value}`
        : `<div class="small mt-2 text-muted"><i class="bi bi-search me-1"></i>Coincidió en <strong>${escapeHtml(r.matched_field)}</strong>: ${value}</div>`;
}

function truncatedNotice(data) {
    if (!data.truncated) return '';
    return `<div class="alert alert-warning small d-flex gap-2 align-items-start">
        <i class="bi bi-funnel-fill mt-1"></i>
        <div>Hay demasiadas coincidencias; solo se muestran las primeras. Escribe nombre y apellido, o el documento o abonado completos.</div>
    </div>`;
}

// Clientes encontrados por texto que hoy no tienen una IP que abrir.
function unresolvedBlock(data) {
    const list = data.unresolved || [];
    if (list.length === 0) return '';

    const rows = list.map(u => `
        <tr>
            <td class="fw-semibold">${escapeHtml(u.account)}</td>
            <td class="small">${escapeHtml(u.comment || '—')}</td>
            <td class="small">${escapeHtml(u.router_name)}</td>
            <td class="small">${escapeHtml(u.reason)}
                ${u.fixed_ip ? `<div class="text-muted">IP fija configurada: <span class="font-monospace">${escapeHtml(u.fixed_ip)}</span></div>` : ''}
                ${u.last_mac ? `<div class="text-muted">Última MAC: <span class="font-monospace">${escapeHtml(u.last_mac)}</span></div>` : ''}
            </td>
        </tr>`).join('');

    return `
        <div class="card shadow-sm mt-3">
            <div class="card-header small fw-semibold">
                <i class="bi bi-person-x me-1"></i>${list.length} ${list.length === 1 ? 'cuenta encontrada' : 'cuentas encontradas'} sin IP en este momento
            </div>
            <div class="table-responsive">
                <table class="table table-sm mb-0 align-middle">
                    <thead><tr><th>Cuenta PPPoE</th><th>Comentario</th><th>Router</th><th>Situación</th></tr></thead>
                    <tbody>${rows}</tbody>
                </table>
            </div>
        </div>`;
}

function bindOpenButtons() {
    document.querySelectorAll('[data-ip]').forEach(btn => {
        btn.addEventListener('click', async () => {
            const ip = btn.getAttribute('data-ip');
            try {
                const res = await fetch(`/device/open/${encodeURIComponent(ip)}`, {
                    headers: { 'Accept': 'application/json' },
                });
                const data = await res.json();
                if (data.url) window.open(data.url, '_blank', 'noopener,noreferrer');
            } catch (_) {
                alert('No se pudo abrir la URL.');
            }
        });
    });
}

function escapeHtml(s) {
    if (s == null) return '';
    return String(s).replace(/[&<>"']/g, m => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    }[m]));
}
</script>
@endpush