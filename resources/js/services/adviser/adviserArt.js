/**
 * The adviser mascot's pictures (2026-12-05), all in public/images/art.
 *
 * Each clip is four seconds of H.264 at 320 px, drawn so its last frame is
 * its first: it loops without a jump, and its still is that same frame. The
 * names below are pinned by BrandArtTest, which also holds the clips to
 * 60 KB each - they are fetched over a phone connection mid-conversation.
 */
export const ART_BASE = "/images/art/";

/** Poses that move. */
export const CLIPS = ["idle", "hello", "noting", "thinking", "found", "celebrate", "handover", "caring"];

/** Poses with a picture of their own. */
export const STILLS = ["idle", "noting", "thinking", "found", "celebrate", "handover", "caring", "oops"];

/** Her face, for the round button every storefront page carries. */
export const LAUNCHER = "mascot-launcher.webp";

function join(base, file) {
    return String(base || "").replace(/\/+$/, "") + ART_BASE + file;
}

/** The clip for a pose, or null for a pose that only has a still ("oops"). */
export function clipUrl(base, pose) {
    return CLIPS.includes(pose) ? join(base, "mascot-" + pose + ".mp4") : null;
}

/**
 * The still for a pose. "hello" starts and ends on the standing pose, so it
 * borrows that still; an unknown pose gets it too rather than a broken image.
 */
export function stillUrl(base, pose) {
    return join(base, "mascot-" + (STILLS.includes(pose) ? pose : "idle") + ".webp");
}

export function launcherUrl(base) {
    return join(base, LAUNCHER);
}
