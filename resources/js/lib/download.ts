export function safeFilename(raw: string, fallback = 'audio'): string {
    const cleaned = raw.trim().replace(/[^a-z0-9-_]+/gi, '_').replace(/^_+|_+$/g, '');
    return cleaned || fallback;
}

export async function downloadFileFromUrl(url: string, filename: string): Promise<void> {
    const response = await fetch(url, { credentials: 'same-origin' });
    if (!response.ok) {
        throw new Error(`HTTP ${response.status}`);
    }
    const blob = await response.blob();
    const objectUrl = URL.createObjectURL(blob);
    try {
        const link = document.createElement('a');
        link.href = objectUrl;
        link.download = filename;
        document.body.appendChild(link);
        link.click();
        link.remove();
    } finally {
        URL.revokeObjectURL(objectUrl);
    }
}
