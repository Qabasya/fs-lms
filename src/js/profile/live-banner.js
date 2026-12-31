/**
 * Баннер «Занятие уже идёт» по центру шапки кабинета ученика.
 *
 * Данные — `window.fsProfile.live` (LiveLessonService::windowsForStudent): окна занятий
 * ученика на ближайшие сутки с готовыми адресами урока и трансляции. Время сверяем
 * с серверным (`live.now`), а не с часами устройства, и перепроверяем раз в 15 секунд —
 * баннер появляется и пропадает сам, без перезагрузки страницы.
 *
 * Весь блок — кнопка «Подключиться к трансляции»: открывает трансляцию группы в новой вкладке.
 * Урок баннер не открывает (урок открывается кликом по самому занятию). Нет ссылки на трансляцию —
 * блок остаётся пометкой «Идёт сейчас», а клик ведёт на урок.
 */
const TICK_MS = 15000;

const activeAt = (lesson, time) => lesson.start <= time && time < lesson.end;

export function initLiveBanner() {
    const live = window.fsProfile?.live;
    const box  = document.getElementById('profLive');
    const text = document.getElementById('profLiveText');
    if (!live || !box || !Array.isArray(live.lessons) || !live.lessons.length) { return; }

    const skew = live.now - Math.floor(Date.now() / 1000);
    let current = null;

    const pick = () => {
        const t = Math.floor(Date.now() / 1000) + skew;
        return live.lessons.find(l => activeAt(l, t));
    };

    const render = () => {
        current = pick();
        box.hidden = !current;
        if (current) {
            box.title = [current.group_name, current.topic].filter(Boolean).join(' · ');
            if (text) { text.textContent = current.stream_url ? 'Подключиться к трансляции' : 'Открыть урок'; }
        }
    };

    box.addEventListener('click', () => {
        if (!current) { return; }
        if (current.stream_url) { window.open(current.stream_url, '_blank', 'noopener'); return; }
        if (current.player_url) { window.location.href = current.player_url; }
    });

    render();
    window.setInterval(render, TICK_MS);
}

/** Шапка преподавателя. Обновляем кнопку на границах встреч без опроса сервера. */
export function createGroupLiveBanner(box, api, openSchedule) {
    const text = box.querySelector('.prof-tb-live-text');
    box.classList.add('prof-tb-live--group');
    let group, calendar, request = 0, timer;

    function clear() {
        clearTimeout(timer);
        box.hidden = true;
        box.onclick = null;
    }

    function show(live) {
        clear();
        if (!live?.lessons?.length) return;
        const received = Date.now();
        function render() {
            clear();
            const now = live.now + (Date.now() - received) / 1000;
            // У назначенного вручную урока начало может отличаться от типового окна.
            const active = live.lessons.filter(l => activeAt(l, now));
            const lesson = active.find(l => l.player_url) || active[0];
            if (lesson) {
                text.textContent = lesson.player_url ? 'Открыть урок' : 'К расписанию';
                box.title = lesson.player_url ? 'Идёт занятие · Открыть урок в новой вкладке' : 'Тема не назначена · Перейти к занятию';
                box.setAttribute('aria-label', box.title);
                box.hidden = false;
                box.onclick = () => {
                    if (lesson.player_url) window.open(lesson.player_url, '_blank', 'noopener');
                    else openSchedule(group, lesson);
                };
            }
            const next = Math.min(lesson?.end ?? Infinity, live.lessons.find(l => l.start > now)?.start ?? Infinity);
            if (Number.isFinite(next)) timer = setTimeout(render, Math.ceil((next - now) * 1000));
        }
        render();
    }

    return {
        async select(gid, fromCalendar) {
            if (gid === group && calendar === fromCalendar) return;
            group = gid;
            calendar = fromCalendar;
            const current = ++request;
            clear();
            if (!gid || fromCalendar) return;
            try {
                const live = await api('getCalendar', { group_id: gid, live_only: 1 });
                if (current === request) show(live);
            } catch {
                if (current === request) group = null;
            }
        },
        onCalendar(gid, live) {
            if (group === gid && calendar) show(live);
        },
    };
}
