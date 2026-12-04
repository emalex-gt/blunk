# Diseño administrativo de Blunk

Antes de crear una pantalla administrativa, revisa una pantalla madura del mismo tipo y reutiliza sus componentes. Para reportes, toma como referencia `resources/js/Pages/Reports/Sales.tsx` (Ventas) dentro de `AuthenticatedLayout`. Conserva las excepciones funcionales existentes, como la tabla contable compacta y neutra del cuaderno de créditos.

- Usa el ancho de Ventas para listados y reportes amplios (`max-w-[1800px]`), con márgenes adaptables y separación uniforme entre paneles. Mantén etiquetas y detalles secundarios en la escala tipográfica existente.
- Agrupa los filtros en un panel. Usa una acción principal naranja para aplicar y una secundaria con borde para limpiar. Ubica la exportación arriba a la derecha y conserva los filtros vigentes.
- Usa las cabeceras, divisiones y espaciado de tabla de Ventas. Alinea importes y cantidades a la derecha, centra el estado vacío y reúne el conteo y la paginación en el pie.
- Reutiliza campos, botones y modales existentes. Separa las acciones de los datos y muestra indicadores solo cuando ayuden a tomar una decisión.
- Permite que filtros y acciones se reorganicen en móvil, y limita el desplazamiento horizontal al área de la tabla. Traduce acciones, estados, paginación y mensajes con el vocabulario de Blunk.
