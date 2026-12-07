import { describe, expect, it } from 'vitest';
import { validateAndFixMotionPlan } from '@/render/motion/validator';
import { splitIntoSubtitleChunks } from '@/render/subtitles';

describe('subtitle compiler', () => {
    it('splits long narration into <= 42 char lines and proportional time windows', () => {
        const text = 'Ayah selalu menjadi standar utama bagi anak perempuan dalam menjalani kehidupan sehari-hari.';
        const chunks = splitIntoSubtitleChunks(text, 6000, 1000, 42, 2);

        expect(chunks.length).toBeGreaterThanOrEqual(1);
        for (const chunk of chunks) {
            expect(chunk.lines.length).toBeLessThanOrEqual(2);
            for (const line of chunk.lines) {
                expect(line.length).toBeLessThanOrEqual(42);
            }
            expect(chunk.endMs).toBeGreaterThan(chunk.startMs);
        }
        expect(chunks[0].startMs).toBe(1000);
        expect(chunks[chunks.length - 1].endMs).toBe(7000);
    });
});

describe('motion plan validator & auto-fix', () => {
    it('strips unknown properties and clamps out-of-range durations with logs', () => {
        const result = validateAndFixMotionPlan({
            version: 1,
            style: 'stickman',
            orientation: '9:16',
            fps: 30,
            unknown_root: 'drop-me',
            scenes: [
                {
                    id: 's1',
                    duration_ms: 500,
                    narration: 'Halo dunia',
                    background: { preset: 'ruang_tamu', variant: 1 },
                    unexpected_prop: true,
                },
            ],
        });

        expect(result.valid).toBe(true);
        expect(result.plan.scenes[0].duration_ms).toBe(3000);
        expect((result.plan as unknown as Record<string, unknown>).unknown_root).toBeUndefined();
        expect(result.fixes.length).toBeGreaterThanOrEqual(2);
    });
});
