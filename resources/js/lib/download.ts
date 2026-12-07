export function safeFilename(raw: string, fallback = 'audio'): string {
    const cleaned = raw.trim().replace(/[^a-z0-9-_]+/gi, '_').replace(/^_+|_+$/g, '');
    return cleaned || fallback;
}

async function fetchWithFreshSignedUrl(url: string): Promise<Response> {
    let response = await fetch(url, { credentials: 'same-origin' });
    if (response.status === 403) {
        const match = url.match(/\/api\/assets\/([^/?]+)\/download/i);
        if (match?.[1]) {
            const refreshRes = await fetch(`/api/assets/${match[1]}/url`, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            });
            if (refreshRes.ok) {
                const payload = (await refreshRes.json()) as { url?: string };
                if (payload.url) {
                    response = await fetch(payload.url, { credentials: 'same-origin' });
                }
            }
        }
    }
    return response;
}

export async function downloadFileFromUrl(url: string, filename: string): Promise<void> {
    const response = await fetchWithFreshSignedUrl(url);
    if (!response.ok) {
        throw new Error(`HTTP ${response.status}`);
    }
    const blob = await response.blob();
    const objectUrl = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = objectUrl;
    link.download = filename;
    link.style.display = 'none';
    document.body.appendChild(link);
    link.click();

    // Delay revoking blob URL so Chromium/Edge finishes streaming large WAV files asynchronously.
    setTimeout(() => {
        link.remove();
        URL.revokeObjectURL(objectUrl);
    }, 60_000);
}
