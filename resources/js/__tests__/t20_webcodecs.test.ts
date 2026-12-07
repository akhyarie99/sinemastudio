import { describe, expect, it } from 'vitest';
import { isWebCodecsSupported, renderMotionToMp4 } from '@/render/engine';

describe('T20 WebCodecs compatibility & graceful fallback message', () => {
    it('reports unsupported WebCodecs cleanly and throws user-friendly guidance without crashing', async () => {
        expect(await isWebCodecsSupported(1280, 720)).toBe(false);

        await expect(
            renderMotionToMp4({
                plan: {
                    version: 1,
                    style: 'stickman',
                    orientation: '9:16',
                    fps: 30,
                    palette: { bg: '#FFF1D6', accent: '#F59E0B', ink: '#1B1B1B' },
                    scenes: [
                        {
                            id: 's1',
                            start_ms: 0,
                            duration_ms: 4000,
                            title_big: 'UJI',
                            title_small: '',
                            narration: 'Uji render',
                            subtitle: 'Uji render',
                            background: { preset: 'studio_minimal', variant: 1 },
                            actors: [],
                            objects: [],
                            camera: { move: 'static' },
                            transition_in: 'fade',
                        },
                    ],
                },
                showSubtitle: true,
            }),
        ).rejects.toThrow(/WebCodecs/);
    });
});
