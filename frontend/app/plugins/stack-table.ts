import type { Directive } from 'vue';

/**
 * v-stack: on phones a table shows each row as a card ("Status   Voted").
 * It copies each column header into the cells (data-label); main.css does the layout.
 * Cell classes: stack-title (leads the card, no label), stack-hide (hidden on phones),
 * stack-corner (a selection checkbox in the card's top-right corner).
 */
function label(table: HTMLTableElement) {
    const heads = Array.from(table.tHead?.rows[0]?.cells ?? []).map(th => (th.textContent ?? '').replace(/\s+/g, ' ').trim());
    for (const body of Array.from(table.tBodies)) {
        for (const row of Array.from(body.rows)) {
            let col = 0;
            for (const cell of Array.from(row.cells)) {
                const text = heads[col] ?? '';
                if (cell.dataset.label !== text) cell.dataset.label = text;
                col += cell.colSpan || 1;
            }
        }
    }
}

const stack: Directive<HTMLTableElement> = {
    mounted(el) {
        el.classList.add('stack');
        label(el);
    },
    updated(el) {
        label(el);
    },
};

declare module 'vue' {
    interface GlobalDirectives {
        vStack: typeof stack;
    }
}

export default defineNuxtPlugin((nuxtApp) => {
    nuxtApp.vueApp.directive('stack', stack);
});
