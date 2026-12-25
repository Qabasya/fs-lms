/** One notification count in flight and one timer per cabinet tab.
 * Visible/hidden cadence is measured from the last completed attempt.
 * Returning to the tab refreshes immediately unless a successful read just
 * finished (or is already in flight); errors never suppress the next read.
 */
export function createNotificationPoller({
    refresh, isHidden, visibleMs = 60000, hiddenMs = 300000, resumeGraceMs = 5000,
    now = () => performance.now(), schedule = setTimeout, cancel = clearTimeout,
}) {
    let timer = null;
    let pending = null;
    let lastSettled = -Infinity;
    let lastSuccess = -Infinity;
    let started = false;

    function clearTimer() {
        if (timer !== null) cancel(timer);
        timer = null;
    }

    function arm() {
        clearTimer();
        if (!started || pending) return;
        const interval = isHidden() ? hiddenMs : visibleMs;
        timer = schedule(run, Math.max(0, interval - (now() - lastSettled)));
    }

    function run() {
        clearTimer();
        if (pending) return pending;
        // Hold ownership before refresh starts, including synchronous failures.
        pending = Promise.resolve().then(refresh).then(
            () => { lastSuccess = now(); },
            () => { /* polling errors remain silent; next attempt is scheduled */ },
        ).finally(() => {
            pending = null;
            lastSettled = now();
            arm();
        });
        return pending;
    }

    return {
        start() {
            if (started) return;
            started = true;
            return run();
        },
        visibilityChanged() {
            if (!started || pending) return;
            if (!isHidden() && now() - lastSuccess >= resumeGraceMs) return run();
            arm();
        },
    };
}
