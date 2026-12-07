import { describe, expect, it } from 'vitest';
import { computeCameraTransform, easeInOutSine } from '@/render/effects/camera';
import { buildTimeline, resolveAspectDimensions } from '@/render/timeline';

describe('timeline builder', () => {
    it('computes proportional clip durations with 2s minimum per shot', () => {
        const built = buildTimeline([
            {
                id: 1,
                position: 1,
                title: 'Adegan 1',
                narration: 'Teks narasi pertama.',
                voice_duration_ms: 8000,
                voice_url: '/audio/1.wav',
                shots: [
                    { id: 11, position: 1, title: 'S1', camera_effect: 'zoom_in', overlay_effect: 'none', image_url: '/1.png', video_url: null },
                    { id: 12, position: 2, title: 'S2', camera_effect: 'pan_left', overlay_effect: 'snow', image_url: '/2.png', video_url: null },
                    { id: 13, position: 3, title: 'S3', camera_effect: 'static', overlay_effect: 'none', image_url: null, video_url: '/3.mp4' },
                    { id: 14, position: 4, title: 'S4', camera_effect: 'zoom_out', overlay_effect: 'none', image_url: '/4.png', video_url: null },
                ],
            },
        ]);

        expect(built.clips).toHaveLength(4);
        expect(built.clips[0].durationMs).toBe(2000);
        expect(built.clips[2].sourceKind).toBe('video');
        expect(built.totalDurationMs).toBe(8000);
        expect(built.voiceWindows).toHaveLength(1);
    });

    it('resolves PRD aspect dimensions and bitrates', () => {
        expect(resolveAspectDimensions('16:9')).toEqual({ width: 1280, height: 720, bitrate: 4_000_000 });
        expect(resolveAspectDimensions('9:16')).toEqual({ width: 720, height: 1280, bitrate: 4_000_000 });
        expect(resolveAspectDimensions('1:1')).toEqual({ width: 1080, height: 1080, bitrate: 5_000_000 });
        expect(resolveAspectDimensions('4:5')).toEqual({ width: 864, height: 1080, bitrate: 4_000_000 });
        expect(resolveAspectDimensions('4:3')).toEqual({ width: 960, height: 720, bitrate: 3_500_000 });
    });

    it('computes Ken Burns camera easing transforms', () => {
        expect(easeInOutSine(0)).toBe(0);
        expect(easeInOutSine(1)).toBe(1);
        const start = computeCameraTransform('zoom_in', 0, 1280, 720);
        const end = computeCameraTransform('zoom_in', 1, 1280, 720);
        expect(start.scale).toBe(1);
        expect(end.scale).toBeCloseTo(1.15);
    });
});
