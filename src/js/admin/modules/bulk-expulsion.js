// A batch always targets exactly one enrollment in the same group per student.
export function commonExpulsionGroups(students) {
    if (!students.length) return [];
    const groups = new Map();
    const first = students[0].enrollments;
    if (!Array.isArray(first)) return [];
    for (const enrollment of first) {
        const id = Number(enrollment.group_id);
        if (Number.isSafeInteger(id) && id > 0) groups.set(id, enrollment);
    }
    return [...groups].filter(([id]) => expulsionTargets(students, id).length === students.length)
        .map(([id, enrollment]) => ({ id, label: `${enrollment.subject_name} — ${enrollment.group_title}` }));
}

export function expulsionTargets(students, groupId) {
    const id = Number(groupId);
    if (!Number.isSafeInteger(id) || id <= 0 || !students.length) return [];
    const targets = [];
    for (const student of students) {
        if (!Array.isArray(student.enrollments)) return [];
        const records = student.enrollments.filter(record => Number(record.group_id) === id);
        const recordId = Number(records[0]?.record_id);
        if (records.length !== 1 || !Number.isSafeInteger(recordId) || recordId <= 0) return [];
        targets.push({ student_id: student.id, record_id: recordId });
    }
    return targets;
}
