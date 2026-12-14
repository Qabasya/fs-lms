/** Read a complete rubric; an empty score is not zero. */
export function readHybridGrade(box) {
    const omitted = box.querySelector('.stg-not-started').checked;
    const level = box.querySelector('.stg-level:checked');
    const scores = {};
    if (!omitted) {
        if (box.querySelector('.stg-level') && !level) return null;
        for (const row of box.querySelectorAll('.stg-criterion')) {
            const input = row.querySelector('.stgc-points');
            if (input.value === '' || !input.validity.valid) return null;
            scores[row.dataset.idx] = input.value;
        }
    }
    return { not_started: omitted ? 1 : 0, score: omitted ? '' : (level?.value ?? ''), criteria_scores: JSON.stringify(scores), feedback: box.querySelector('.stg-fb').value.trim() };
}

/** One queue per work: result_version changes on every write, including different tasks. */
export function bindHybridGradeAutosave(boxes, { save, onBusy, onError, delay = 400 }) {
    const states = Array.from(boxes, box => ({ box, saved: JSON.stringify(readHybridGrade(box)), dirty: false, timer: null, queued: false, pending: false }));
    let running = false;
    let stopped = false;
    const status = (state, text) => { state.box.querySelector('.stg-autosave-status').textContent = text; };
    const busy = () => onBusy(running || stopped || states.some(s => s.dirty || s.pending || s.queued));
    async function drain() {
        if (running || stopped) return;
        running = true;
        busy();
        try {
            for (;;) {
                const state = states.find(s => s.queued);
                if (!state) break;
                state.queued = false;
                const payload = readHybridGrade(state.box);
                if (!payload) continue;
                const key = JSON.stringify(payload);
                if (key === state.saved) { state.dirty = false; status(state, ''); continue; }
                state.pending = true;
                try {
                    await save(state.box, payload);
                    state.saved = key;
                    state.dirty = JSON.stringify(readHybridGrade(state.box)) !== key;
                    if (!state.dirty) status(state, '');
                } catch (error) {
                    state.dirty = true;
                    if (error?.code === 'X-STALE') stopped = true;
                    status(state, stopped ? 'Работа изменена другим проверяющим. Обновите страницу.' : 'Не удалось сохранить оценку. Измените значение для повторной попытки.');
                    onError(error);
                    if (stopped) break;
                } finally { state.pending = false; }
            }
        } finally { running = false; busy(); }
    }
    function changed(state, immediate) {
        clearTimeout(state.timer);
        state.queued = false;
        const payload = readHybridGrade(state.box);
        state.dirty = !payload || JSON.stringify(payload) !== state.saved || state.pending;
        status(state, payload || !state.dirty ? '' : 'Заполните все критерии');
        busy();
        if (!payload || !state.dirty || stopped) return;
        const schedule = () => { state.queued = true; void drain(); };
        if (immediate) schedule();
        else state.timer = setTimeout(schedule, delay);
    }
    for (const state of states) {
        const box = state.box;
        box.addEventListener('input', event => {
            if (event.target.matches('.stgc-points, .stg-fb')) {
                if (event.target.matches('.stgc-points')) box.querySelector('.stg-not-started').checked = false;
                changed(state, false);
            }
        });
        box.addEventListener('change', event => {
            if (event.target.matches('.stg-level')) box.querySelector('.stg-not-started').checked = false;
            changed(state, true);
        });
    }
    return () => states.some(s => s.dirty || s.pending || s.queued) || running || stopped;
}
