// Listen im Büro: die ganze Zeile führt zum Ziel von a[data-row-link], und auf schmalen
// Bildschirmen zeigt jede Zelle ihre Spaltenüberschrift (table[data-cards] in app.css).

export function labelCells(root) {
    for (const table of root.querySelectorAll('table[data-cards]:not([data-labelled])')) {
        const labels = [...table.querySelectorAll('thead th')].map((th) => th.textContent.trim());
        // Als Karte (display: block) verliert die Tabelle sonst ihre Bedeutung für Screenreader.
        table.setAttribute('role', 'table');
        for (const body of table.querySelectorAll('tbody')) body.setAttribute('role', 'rowgroup');
        for (const row of table.querySelectorAll('tbody tr')) {
            row.setAttribute('role', 'row');
            [...row.children].forEach((cell, i) => {
                cell.setAttribute('role', 'cell');
                cell.setAttribute('data-label', labels[i] ?? '');
                if (!cell.textContent.trim()) cell.setAttribute('data-empty', '');
            });
        }
        table.setAttribute('data-labelled', '');
    }
}

/** Der Link, dem ein Klick folgen soll, oder null, wenn der Klick etwas anderem in der Zeile galt. */
export function rowLink(target) {
    const row = target.closest('tr');
    const link = row?.querySelector('a[data-row-link]');
    const control = target.closest('a, button, input, select, textarea, label, summary, [x-data]');
    return link && !(control && row.contains(control)) ? link : null;
}

export function installTables() {
    labelCells(document);
    // Die Monatsübersicht lädt ihre Tagesliste nach.
    new MutationObserver(() => labelCells(document)).observe(document.body, { childList: true, subtree: true });
    document.addEventListener('click', (event) => {
        // Markierter Text soll kopierbar bleiben.
        if (event.defaultPrevented || String(window.getSelection())) return;
        const link = rowLink(event.target);
        if (!link) return;
        if (event.ctrlKey || event.metaKey) window.open(link.href);
        else link.click();
    });
}
