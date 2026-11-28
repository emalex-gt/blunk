@if(bccomp((string) $quantity, '0', 4) > 0)
    <div style="color: #b91c1c; font-weight: 700; print-color-adjust: exact; -webkit-print-color-adjust: exact;">
        Producto anulado: {{ str_contains((string) $quantity, '.') ? rtrim(rtrim((string) $quantity, '0'), '.') : $quantity }} unidades
    </div>
@endif
