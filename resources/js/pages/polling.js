// Shared by the auto-refreshing console pages: a request cap, so one stalled
// response can never wedge a page, and the wording of the "last updated" chip.
export const POLL_TIMEOUT_MS = 8000;

export const pollSignal = () => AbortSignal.timeout(POLL_TIMEOUT_MS);

export const clockLabel = (timestamp) => new Date(timestamp).toLocaleTimeString('en-GB', { hour12: false });

export const syncLabel = (idleLabel, failed, syncedAt) => {
    if (!failed) return idleLabel;

    return syncedAt === null ? 'Not updating' : `Not updated since ${clockLabel(syncedAt)}`;
};
