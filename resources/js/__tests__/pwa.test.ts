import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vitest';

describe('PWA assets', () => {
    it('defines a valid web app manifest and service worker excluding API routes', () => {
        const manifestRaw = readFileSync(resolve(process.cwd(), 'public/manifest.webmanifest'), 'utf8');
        const manifest = JSON.parse(manifestRaw) as {
            name: string;
            display: string;
            start_url: string;
            icons: Array<{ src: string }>;
        };

        expect(manifest.name).toBe('Studio Produksi');
        expect(manifest.display).toBe('standalone');
        expect(manifest.start_url).toBe('/dashboard');
        expect(manifest.icons.length).toBeGreaterThanOrEqual(2);

        const sw = readFileSync(resolve(process.cwd(), 'public/sw.js'), 'utf8');
        expect(sw).toContain('/offline.html');
        expect(sw).toContain("url.pathname.startsWith('/api/')");
    });
});
