/** Одинаковая структура курса для SPA и редактора WordPress. */
export function courseStructure(modules) {
    return modules.map(m => ({
        id: m.id,
        title: m.title,
        description: m.description || '',
        supplementary: m.supplementary ? 1 : 0,
        lesson_ids: m.lessons.map(l => l.id),
    }));
}
