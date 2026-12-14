import { describe, expect, it, vi } from 'vitest';
import { colorToRgba, drawSpectrumToOffscreen, mixHexRgb, renderFlare } from '@/render/visualizer/effects';
import {
    analyzeAudioEnvelopeSync,
    detectVocalOnsets,
    exportLrcText,
    exportSrtText,
    importSubtitleFileText,
    isRtlText,
    parseLyricsForRender,
    shiftLyricsTimestamps,
    snapTimestampsToOnsets,
} from '@/render/visualizer/lyrics';
import { createDefaultVisualizerSettings, EFFECT_DEFINITIONS, VISUALIZER_TEMPLATES } from '@/render/visualizer/types';

function createMockCanvasCtx(): CanvasRenderingContext2D {
    const grad = { addColorStop: vi.fn() };
    return {
        save: vi.fn(),
        restore: vi.fn(),
        clearRect: vi.fn(),
        fillRect: vi.fn(),
        strokeRect: vi.fn(),
        beginPath: vi.fn(),
        moveTo: vi.fn(),
        lineTo: vi.fn(),
        arc: vi.fn(),
        rect: vi.fn(),
        clip: vi.fn(),
        fill: vi.fn(),
        stroke: vi.fn(),
        createLinearGradient: vi.fn(() => grad),
        createRadialGradient: vi.fn(() => grad),
        lineWidth: 1,
        lineCap: 'butt',
        fillStyle: '#000',
        strokeStyle: '#000',
    } as unknown as CanvasRenderingContext2D;
}

describe('visualizer studio modules', () => {
    it('parses LRC lyrics with inline position/scale tags, translations, and RTL detection', () => {
        const lrc = '[00:05.50] {c,130} يا نبي سلام عليك | Wahai Nabi salam atasmu\nBaris tanpa waktu';
        const parsed = parseLyricsForRender(lrc, 60);

        expect(parsed).toHaveLength(2);
        expect(parsed[0].t).toBeCloseTo(5.5, 2);
        expect(parsed[0].p).toBe('c');
        expect(parsed[0].z).toBe(130);
        expect(parsed[0].tr).toBe('Wahai Nabi salam atasmu');
        expect(isRtlText(parsed[0].x)).toBe(true);
        expect(parsed[1].t).toBeGreaterThan(5.5);

        const shifted = shiftLyricsTimestamps('[00:10.00] Tes baris', -0.5);
        expect(shifted).toContain('[00:09.50]');

        const srt = exportSrtText(parsed, 60);
        expect(srt).toContain('00:00:05,500 --> ');
        const roundTrip = importSubtitleFileText(srt);
        expect(roundTrip).toContain('يا نبي سلام عليك | Wahai Nabi salam atasmu');
        expect(exportLrcText(parsed)).toContain('[00:05.50]');
    });

    it('analyzes local audio envelope and onset peaks cleanly', () => {
        const sr = 8000;
        const samples = new Float32Array(sr * 4);
        for (let i = sr; i < sr * 3; i++) {
            samples[i] = Math.sin(i * 0.1) * 0.5;
        }
        const timestamps = analyzeAudioEnvelopeSync(samples, sr, ['Baris satu', 'Baris dua', 'Baris tiga']);
        expect(timestamps).toHaveLength(3);
        expect(timestamps[1]).toBeGreaterThanOrEqual(timestamps[0]);

        const onsets = detectVocalOnsets(samples, sr);
        const snapped = snapTimestampsToOnsets(timestamps, onsets);
        expect(snapped.out).toHaveLength(3);
    });

    it('initializes all 25 effects, templates, hex color alpha conversion, and draws all 4 spectrum styles cleanly', () => {
        const settings = createDefaultVisualizerSettings();
        expect(settings.fx).toHaveLength(EFFECT_DEFINITIONS.length);
        expect(EFFECT_DEFINITIONS).toHaveLength(25);
        expect(VISUALIZER_TEMPLATES).toHaveLength(5);
        expect(VISUALIZER_TEMPLATES[0].id).toBe('murotal_quran');
        expect(VISUALIZER_TEMPLATES[0].patch.tp).toBe('tr');
        expect(VISUALIZER_TEMPLATES[0].patch.ls).toBe('fade');

        expect(colorToRgba('#ff3d81', 0.5)).toBe('rgba(255,61,129,0.5)');
        expect(mixHexRgb('#000000', '#ffffff', 0.5)).toBe('rgb(128,128,128)');

        const ctx = createMockCanvasCtx();
        const freq = new Uint8Array(1024).fill(140);
        const wave = new Uint8Array(2048).fill(160);

        for (const style of ['bars', 'mirror', 'circle', 'wave'] as const) {
            drawSpectrumToOffscreen(ctx, 1280, 720, {
                style,
                mode: 'gradient',
                c1: '#ff3d81',
                c2: '#3dc8ff',
                n: 64,
                bh: 100,
                bw: 80,
                sens: 100,
                area: { x: 0, y: 20, w: 1280, h: 680 },
                hue: 45,
                bass: 0.7,
                freqData: freq,
                waveData: wave,
                rndPalette: [],
            });
        }

        renderFlare(ctx, 1280, 720, settings, { x: 640, y: 360 }, 0.8);
        expect(ctx.fillRect).toHaveBeenCalled();
    });

    it('sanitizes null fields converted by backend middleware without breaking split calls', () => {
        const sanitized = createDefaultVisualizerSettings({
            lyr: null as unknown as string,
            tt1: null as unknown as string,
            tt2: null as unknown as string,
            rs: null as unknown as '1280x720',
            spl: null as unknown as [],
        });

        expect(sanitized.lyr).toBe('');
        expect(sanitized.tt1).toBe('');
        expect(sanitized.tt2).toBe('');
        expect(sanitized.rs).toBe('1280x720');
        expect(sanitized.spl).toEqual([]);
        expect(parseLyricsForRender(sanitized.lyr, 60)).toEqual([]);
    });
});
