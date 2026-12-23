import { escapeHtml as esc } from '../utils.js';

function attributes(values = {}) {
    return Object.entries(values)
        .filter(([name, value]) => /^(?:data|aria)-[a-z][a-z0-9-]*$/.test(name) && value != null)
        .map(([name, value]) => ` ${name}="${esc(value)}"`).join('');
}

function columnClass(column) {
    const classes = [column.actions ? 'column-actions' : '', column.selection ? 'check-column' : '', column.identifier ? 'column-identifier' : '', column.date ? 'column-date' : '', Number.isInteger(column.width) && column.width > 0 && column.width <= 100 ? `tw-${column.width}` : ''].filter(Boolean);
    return classes.length ? ` class="${classes.join(' ')}"` : '';
}

/** Columns define header, cells and empty state together. render() returns trusted markup. */
export function tableHtml({ label, columns, rows, empty = 'Нет данных.', regionClass = '', rowAttrs = () => ({}) }) {
    return `<div class="${esc(regionClass)}" role="region" aria-label="${esc(label)}" tabindex="0"><table>
        <thead><tr>${columns.map(column => `<th scope="col"${columnClass(column)}${attributes(column.headerAttrs)}>${column.header ? column.header() : esc(column.label)}</th>`).join('')}</tr></thead>
        <tbody>${rows.length ? rows.map(row => `<tr${attributes(rowAttrs(row))}>${columns.map(column => {
            const tag = column.rowHeader ? 'th' : 'td';
            const value = column.render ? column.render(row) : esc(row[column.key] ?? '');
            return `<${tag}${column.rowHeader ? ' scope="row"' : ''}${columnClass(column)}${attributes(column.attrs)}>${value}</${tag}>`;
        }).join('')}</tr>`).join('') : `<tr><td colspan="${columns.length}">${esc(empty)}</td></tr>`}</tbody>
    </table></div>`;
}
