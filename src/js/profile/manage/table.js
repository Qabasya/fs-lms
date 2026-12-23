import { tableHtml } from '../../common/components/table.js';

/** The Manage layout provides the scroll region and table styles. */
export function manageTable(options) {
    return tableHtml({ regionClass: 'fs-directory-scroll', ...options });
}

/** Give server-rendered legacy tables the same scroll wrapper and semantic column geometry. */
export function wrapLegacyTables(surface, label, kind) {
    for (const table of surface.querySelectorAll('table.wp-list-table')) {
        table.dataset.directoryKind = kind;
        // WP percentages assumed a different font, padding and button geometry.
        // In the cabinet these columns expand based on their actual content.
        for (const cell of table.querySelectorAll('thead th')) {
            if (cell.textContent.trim() === 'Действия') cell.classList.add('column-actions');
            if (kind === 'tab-1' || cell.classList.contains('column-actions')) {
                for (const cls of [...cell.classList]) if (/^tw-\d+$/.test(cls)) cell.classList.remove(cls);
            }
        }
        const scroll = document.createElement('div');
        scroll.className = 'fs-directory-scroll';
        scroll.setAttribute('role', 'region');
        scroll.setAttribute('aria-label', label);
        scroll.tabIndex = 0;
        table.before(scroll);
        scroll.append(table);
    }
}
