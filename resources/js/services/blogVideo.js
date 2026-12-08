// Preview only. The server independently validates every saved URL and builds
// the public player URL; pasted HTML and arbitrary iframe sources are never used.
export function previewBlogVideo(video = {}, depth = 0) {
    if (!video || typeof video.url !== 'string') return null;
    const input = video.url.trim();
    if (!input || input.length > 2048 || /[\\\x00-\x20\x7f<>]/.test(input)) return null;
    // Keep the raw path/authority: URL() silently removes :443 and dot path
    // segments which the PHP validator rejects. Only exact HTTPS hosts pass.
    const parts = input.match(/^https:\/\/([^/?#]+)([^?#]*)(?:\?([^#]*))?(?:#.*)?$/i);
    if (!parts || /[@:]/.test(parts[1])) return null;
    const host = parts[1].toLowerCase();
    const path = parts[2].replace(/\/+$/, '');
    const query = new URLSearchParams(parts[3] || '');
    // PHP parse_str() takes the last repeated scalar and rejects an array in
    // place of an id. Match that behavior instead of previewing another id.
    const queryValue = (name) => {
        let value = null;
        for (const [key, item] of query) {
            if (key === name) value = item;
            else if (key.startsWith(`${name}[`)) value = null;
        }
        return value;
    };
    let provider, embed, source, portrait = false;
    const youtubeHosts = ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'music.youtube.com'];
    const youtubePlayers = ['youtube-nocookie.com', 'www.youtube-nocookie.com'];
    if ([...youtubeHosts, ...youtubePlayers, 'youtu.be', 'www.youtu.be'].includes(host)) {
        const match = path.match(/^\/(shorts|embed|live)\/([A-Za-z0-9_-]{11})$/);
        if (youtubePlayers.includes(host) && match?.[1] !== 'embed') return null;
        const id = ['youtu.be', 'www.youtu.be'].includes(host) ? path.slice(1)
            : (path === '/watch' && youtubeHosts.includes(host) ? queryValue('v') : match?.[2]);
        if (!/^[A-Za-z0-9_-]{11}$/.test(id || '')) return null;
        portrait = match?.[1] === 'shorts';
        provider = 'youtube';
        source = `https://www.youtube.com/${portrait ? 'shorts/' : 'watch?v='}${id}`;
        embed = `https://www.youtube-nocookie.com/embed/${id}`;
    } else if (['facebook.com', 'www.facebook.com', 'm.facebook.com', 'web.facebook.com', 'mbasic.facebook.com'].includes(host)) {
        if (/^\/(?:v\d+(?:\.\d+)?\/)?plugins\/video\.php$/.test(path)) {
            if (depth > 0) return null;
            const nested = previewBlogVideo({ ...video, url: queryValue('href') }, depth + 1);
            return nested?.provider === 'facebook' ? nested : null;
        }
        const reel = path.match(/^\/reels?\/(\d{5,30})$/);
        const direct = path.match(/^\/[A-Za-z0-9._-]+\/videos\/(?:[A-Za-z0-9._-]+\/)?(\d{5,30})$/);
        const id = reel?.[1] || direct?.[1] || (['/watch', '/video.php'].includes(path) ? queryValue('v') : null);
        if (!/^\d{5,30}$/.test(id || '')) return null;
        portrait = !!reel;
        provider = 'facebook';
        source = portrait ? `https://www.facebook.com/reel/${id}/` : `https://www.facebook.com/watch/?v=${id}`;
        embed = `https://www.facebook.com/plugins/video.php?href=${encodeURIComponent(source)}&show_text=false`;
    } else if (['tiktok.com', 'www.tiktok.com', 'm.tiktok.com'].includes(host)) {
        const direct = path.match(/^\/@([A-Za-z0-9._]{1,32})\/video\/(\d{10,25})$/);
        const id = direct?.[2] || path.match(/^\/(?:player\/v1|embed\/v2)\/(\d{10,25})$/)?.[1];
        if (!id) return null;
        provider = 'tiktok';
        portrait = true;
        source = direct ? `https://www.tiktok.com/@${direct[1]}/video/${id}` : `https://www.tiktok.com/player/v1/${id}`;
        embed = `https://www.tiktok.com/player/v1/${id}?autoplay=0&loop=0&rel=0`;
    } else { return null; }
    const ratio = video.aspect_ratio == null || video.aspect_ratio === '' || video.aspect_ratio === 'auto'
        ? (portrait ? '9:16' : '16:9') : video.aspect_ratio;
    const dimensions = parseVideoRatio(ratio);
    if (!dimensions) return null;
    return { ...video, url: source, provider, embed_url: embed, aspect_ratio: `${dimensions.width}:${dimensions.height}` };
}

export function parseVideoRatio(value) {
    if (typeof value !== 'string') return null;
    const match = value.trim().match(/^(\d{1,5})\s*:\s*(\d{1,5})$/);
    if (!match) return null;
    const width = Number(match[1]), height = Number(match[2]);
    if (width < 1 || height < 1 || width > 10000 || height > 10000 || width / height < 0.1 || width / height > 10) return null;
    return { width, height, ratio: width / height };
}

export function videoFrameStyle(value) {
    const { width, height, ratio } = parseVideoRatio(value) || parseVideoRatio('16:9');
    // Narrow portrait players stay within a comfortable viewing height on
    // desktop. Both dimensions shrink together to fit phones without cropping.
    return { aspectRatio: `${width} / ${height}`, maxWidth: `${Math.max(200, Math.round(720 * ratio))}px` };
}

export function emptyBlogVideo() {
    return { url: '', aspect_ratio: 'auto', title: '', description: '', thumbnail_url: '', upload_date: '', transcript: '' };
}
