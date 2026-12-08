<p class="no-print" role="alert" data-fel-print-error hidden>
    No se pudo cargar el QR de verificación.
    <a href="{{ request()->getRequestUri() }}">Reintentar impresión</a>
</p>
<script>
(() => {
    const qr = document.querySelector('[data-fel-qr]');
    const button = document.querySelector('[data-fel-print]');
    const error = document.querySelector('[data-fel-print-error]');
    const canPrint = () => qr?.complete && qr.naturalWidth > 0;
    const print = () => {
        if (canPrint()) {
            window.print();
        } else {
            error.hidden = false;
        }
    };

    button.addEventListener('click', print);
    window.addEventListener('load', () => {
        if (canPrint()) {
            button.disabled = false;
            setTimeout(print, 300);
        } else {
            error.hidden = false;
        }
    });
})();
</script>
