import { describe, expect, it, vi } from 'vitest';
import { getMotionRenderer, listMotionRenderers } from '@/render/motion/renderers';
import { DEFAULT_KINETIC_CONFIG, type KineticLayoutPreset, type MotionPlanData } from '@/render/motion/renderers/types';

function createMockCanvasContext(): CanvasRenderingContext2D {
    const grad = { addColorStop: vi.fn() };
    return {
        fillStyle: '',
        strokeStyle: '',
        lineWidth: 1,
        font: '',
        textAlign: 'center',
        textBaseline: 'middle',
        globalAlpha: 1,
        shadowColor: '',
        shadowBlur: 0,
        save: vi.fn(),
        restore: vi.fn(),
        translate: vi.fn(),
        scale: vi.fn(),
        rotate: vi.fn(),
        transform: vi.fn(),
        beginPath: vi.fn(),
        moveTo: vi.fn(),
        lineTo: vi.fn(),
        arc: vi.fn(),
        roundRect: vi.fn(),
        fill: vi.fn(),
        stroke: vi.fn(),
        fillRect: vi.fn(),
        fillText: vi.fn(),
        strokeText: vi.fn(),
        measureText: vi.fn((text: string) => ({ width: text.length * 14 })),
        createLinearGradient: vi.fn(() => grad),
        createRadialGradient: vi.fn(() => grad),
    } as unknown as CanvasRenderingContext2D;
}

describe('motion renderer registry', () => {
    it('registers all 7 motion renderers as pure draw functions', () => {
        const names = listMotionRenderers();
        expect(names).toHaveLength(7);
        for (const name of [
            'stickman',
            'flat',
            'whiteboard',
            'stickman_prehistoric',
            'papercut',
            'map',
            'kinetic',
        ]) {
            expect(names).toContain(name);
            expect(typeof getMotionRenderer(name)).toBe('function');
        }
    });

    it('renders all kinetic typography presets cleanly without throwing', () => {
        const drawKinetic = getMotionRenderer('kinetic');
        const presets: KineticLayoutPreset[] = [
            'auto',
            'corner_3d',
            'slam_center',
            'editorial_split',
            'diagonal_slash',
            'orbit_stack',
        ];

        for (const preset of presets) {
            const ctx = createMockCanvasContext();
            const plan: MotionPlanData = {
                version: 1,
                style: 'kinetic',
                orientation: '9:16',
                fps: 30,
                palette: { bg: '#05384B', accent: '#D9F93B', ink: '#FFFFFF' },
                kinetic: { ...DEFAULT_KINETIC_CONFIG, preset, enterFrom: 'left', exitTo: 'orbit_turn' },
                scenes: [
                    {
                        id: 's1',
                        start_ms: 0,
                        duration_ms: 5000,
                        title_big: 'KINETIC',
                        title_small: 'TEST',
                        narration: 'Gimana sih cara bikin typography kayak gini?',
                        subtitle: 'Gimana sih cara bikin typography kayak gini?',
                        background: { preset: 'studio_minimal', variant: 1 },
                        actors: [],
                        objects: [],
                        camera: { move: 'zoom_in_pelan' },
                        transition_in: 'fade',
                    },
                ],
            };

            drawKinetic(ctx, 2.1, plan.scenes[0], plan, 720, 1280);
            expect(ctx.fillText).toHaveBeenCalled();
        }
    });
});
