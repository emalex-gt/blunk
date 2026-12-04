export const notebookCategories = {
    sale: 'Venta',
    payment: 'Abono',
    adjustment: 'Ajuste',
    cancellation: 'Anulación',
    other: 'Otro movimiento',
} as const;

export type NotebookCategory = keyof typeof notebookCategories;
export type NotebookColors = Record<NotebookCategory, string>;

export const defaultNotebookColors: NotebookColors = {
    sale: '#ea580c',
    payment: '#047857',
    adjustment: '#4338ca',
    cancellation: '#b91c1c',
    other: '#475569',
};

export function notebookTone(category: NotebookCategory, colors?: Partial<NotebookColors> | null) {
    const custom = colors?.[category];
    const color = custom && /^#[0-9a-f]{6}$/i.test(custom) ? custom : defaultNotebookColors[category];
    return { backgroundColor: `${color}12`, borderColor: color };
}
