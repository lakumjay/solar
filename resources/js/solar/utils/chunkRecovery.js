// Auto-recovery for stale chunk errors after a new deploy replaces hashed JS files.
// An already-open app session may request an old page chunk that no longer exists on
// the server, which fails with a MIME type / dynamic import error. Reloading once
// fetches the fresh HTML and new chunks. A cooldown guard prevents reload loops.
const RELOAD_KEY = 'solarflow_chunk_reload_at';
const RELOAD_COOLDOWN_MS = 30000;

export function isChunkLoadError(error) {
    const message = String(error?.message || error || '');
    return /Failed to fetch dynamically imported module|Importing a module script failed|is not a valid JavaScript MIME type|Loading chunk|ChunkLoadError|error loading dynamically imported module/i.test(message);
}

export function reloadOnceForChunkError() {
    try {
        const last = Number(window.sessionStorage.getItem(RELOAD_KEY) || 0);
        if (Date.now() - last < RELOAD_COOLDOWN_MS) return false;
        window.sessionStorage.setItem(RELOAD_KEY, String(Date.now()));
    } catch (_) {}
    window.location.reload();
    return true;
}

export function installChunkRecovery() {
    if (typeof window === 'undefined') return;
    window.addEventListener('vite:preloadError', (event) => {
        event.preventDefault?.();
        reloadOnceForChunkError();
    });
    window.addEventListener('error', (event) => {
        if (isChunkLoadError(event?.error || event?.message)) reloadOnceForChunkError();
    });
    window.addEventListener('unhandledrejection', (event) => {
        if (isChunkLoadError(event?.reason)) reloadOnceForChunkError();
    });
}

// Installed from app.js on startup; boundaries also call reloadOnceForChunkError directly.

// The server also returns a real 404 for missing /build/ files (see .htaccess),
// so a stale chunk fails fast and this handler reloads into the fresh build.
