/** Одинаковая структура курса для SPA и редактора WordPress. */
export function courseStructure(modules) {
    return modules.map(m => ({
        id: m.id,
        title: m.title,
        description: m.description || '',
        ...(m.section_id !== undefined ? { section_id: m.section_id } : {}),
        supplementary: m.supplementary ? 1 : 0,
        lesson_ids: m.lessons.map(l => l.id),
    }));
}

export function moveCourseLesson(modules, lesson, moduleId) {
    const source = modules.find(m => m.lessons.includes(lesson));
    const destination = modules.find(m => m.id === moduleId);
    if (!source || !destination || destination.lessons.some(l => l.id === lesson.id)) return modules;
    return modules.map(m => m === source ? { ...m, lessons: m.lessons.filter(l => l !== lesson) }
        : m === destination ? { ...m, lessons: [...m.lessons, lesson] } : m);
}

/** Prefer the requested occurrence when one lesson is used in several modules. */
export function findCourseLesson(modules, lessonId, moduleId = '') {
    return modules.find(m => m.id === moduleId)?.lessons.find(l => l.id === lessonId)
        || modules.flatMap(m => m.lessons).find(l => l.id === lessonId);
}

/** Keep distinct navigation occurrences of the same lesson on the same saved revision. */
export function syncCourseLesson(modules, lesson) {
    if (!lesson) return;
    for (const module of modules) {
        for (const occurrence of module.lessons) {
            if (occurrence !== lesson && occurrence.id === lesson.id) Object.assign(occurrence, lesson);
        }
    }
}

/** Return the original array when a move is outside the list. */
export function moveAdjacent(items, index, direction) {
    const destination = index + direction;
    if (!Number.isInteger(index) || ![-1, 1].includes(direction) || index < 0 || index >= items.length || destination < 0 || destination >= items.length) return items;
    const next = [...items];
    [next[index], next[destination]] = [next[destination], next[index]];
    return next;
}

/** Modules can change order inside their section, not silently change sections. */
export function moveCourseModule(modules, index, direction) {
    const next = moveAdjacent(modules, index, direction);
    if (next === modules) return modules;
    const group = m => m.supplementary ? 'supplementary' : `section:${m.section_id || ''}`;
    return group(modules[index]) === group(modules[index + direction]) ? next : modules;
}

/** Keep section modules together, supplementary modules last; preserve order within each group. */
export function orderCourseModules(modules, sections) {
    const positions = new Map(sections.map((s, i) => [s.id, i + 1]));
    const rank = m => m.supplementary ? sections.length + 1 : positions.get(m.section_id) || 0;
    return [...modules].sort((a, b) => rank(a) - rank(b));
}
