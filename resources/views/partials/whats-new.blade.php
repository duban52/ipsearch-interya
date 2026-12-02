{{-- Novedades: se muestra al iniciar sesión hasta que el usuario marca "No volver a mostrar".
     Para anunciar otra novedad, cambia WHATS_NEW_KEY. --}}
<div class="modal fade" id="whatsNewModal" tabindex="-1" aria-labelledby="whatsNewTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title h5" id="whatsNewTitle">
                    <i class="bi bi-stars me-2 text-primary"></i>Novedad: busca sin la MAC
                </h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <p>Ahora también puedes encontrar la IP de un cliente escribiendo su:</p>
                <ul class="mb-3">
                    <li><strong>Cédula</strong> (con o sin puntos)</li>
                    <li><strong>Número de abonado</strong></li>
                    <li><strong>Nombre y apellido</strong> (sin importar tildes ni mayúsculas)</li>
                </ul>
                <div class="alert alert-info small mb-0">
                    Se busca en lo que está escrito en el router: usuario y comentario de las cuentas PPPoE, y
                    comentario y active host de los leases DHCP. Si el cliente no tiene esos datos registrados,
                    búscalo por <strong>MAC</strong>.
                </div>
            </div>
            <div class="modal-footer justify-content-between">
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" id="whatsNewHide">
                    <label class="form-check-label small" for="whatsNewHide">No volver a mostrar</label>
                </div>
                <button type="button" class="btn btn-primary" data-bs-dismiss="modal">Entendido</button>
            </div>
        </div>
    </div>
</div>
<script>
(() => {
    const WHATS_NEW_KEY = 'ipsearch.whatsnew.text-search';
    const el = document.getElementById('whatsNewModal');
    try { if (localStorage.getItem(WHATS_NEW_KEY)) return; } catch (_) {}

    el.addEventListener('hidden.bs.modal', () => {
        try {
            if (document.getElementById('whatsNewHide').checked) localStorage.setItem(WHATS_NEW_KEY, '1');
        } catch (_) {}
        document.getElementById('mac')?.focus();
    });

    new bootstrap.Modal(el).show();
})();
</script>
