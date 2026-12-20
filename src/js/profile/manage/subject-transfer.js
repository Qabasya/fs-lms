import { createApi } from '../api.js';

export async function prepareSubjectImport(file, data) {
    const format = file.name.split('.').at(-1).toLowerCase();
    if (format !== 'json' && format !== 'zip') throw new Error('Выберите файл .json или .zip.');

    const zip = format === 'zip';
    const api = createApi(zip ? data.bundle : data.edit);
    const params = zip ? { bundle: file } : { json: await file.text() };
    if (!zip) {
        try { JSON.parse(params.json); } catch { throw new Error('Не удалось прочитать JSON-файл.'); }
    }
    const preview = await api(zip ? 'getPreviewZip' : 'getPreviewJson', params);
    return { format, preview, submit: () => api(zip ? 'importZip' : 'importJson', params) };
}

export function importDescription(preview) {
    if (!preview.importable) return (preview.collisions || []).join('\n') || 'Импорт невозможен.';
    const rows = Object.entries(preview.counts || {}).filter(([, count]) => count > 0);
    return [
        `Импортировать «${preview.subject_name || preview.subject_key || 'предмет'}»?`,
        ...rows.map(([section, count]) => `${section}: ${count}`),
        ...(preview.warnings || []).slice(0, 10),
    ].join('\n');
}

function download(url, filename) {
    const link = document.createElement('a');
    link.href = url;
    if (filename) link.download = filename;
    document.body.append(link);
    link.click();
    link.remove();
}

export async function exportSubject(key, data, form) {
    if (form?.get('format') === 'zip') {
        const bundle = await createApi(data.bundle)('exportZip', {
            key, include_curriculum: form.has('curriculum') ? 1 : 0, include_media: form.has('media') ? 1 : 0,
            include_students: data.bundle.allowStudents && form.has('students') ? 1 : 0,
        });
        if (!bundle.url) throw new Error('Ссылка на пакет отсутствует.');
        download(bundle.url);
        return (bundle.warnings || []).slice(0, 5).join('; ');
    }
    const payload = await createApi(data.edit)('exportJson', { key });
    const url = URL.createObjectURL(new Blob([JSON.stringify(payload, null, 2)], { type: 'application/json' }));
    try { download(url, `subject_${key}_export.json`); }
    finally { setTimeout(() => URL.revokeObjectURL(url), 1000); }
    return '';
}
