/** Build each write only when its predecessor has settled. A failed write does not advance its revision. */
export function createWriteQueue() {
    let tail = Promise.resolve();
    return operation => {
        const result = tail.then(operation);
        tail = result.catch(() => {});
        return result;
    };
}
