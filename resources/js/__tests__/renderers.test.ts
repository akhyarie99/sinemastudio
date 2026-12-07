import { describe, expect, it, vi } from 'vitest';
import { getMotionRenderer, listMotionRenderers } from '@/render/motion/renderers';
import {
    DEFAULT_KINETIC_CONFIG,
    DEFAULT_STICKMAN_CONFIG,
    type KineticLayoutPreset,
    type MotionPlanData,
    type StickmanEnergyPreset,
} from '@/render/motion/renderers/types';

function createMockCanvasContext(): CanvasRenderingContext2D {
    const grad = { addColorStop: vi.fn() };
    return {
        fillStyle: '',
        strokeStyle: '',
        lineWidth: 1,
        lineCap: 'round',
        lineJoin: 'round',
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
        closePath: vi.fn(),
        moveTo: vi.fn(),
        lineTo: vi.fn(),
        quadraticCurveTo: vi.fn(),
        arc: vi.fn(),
        roundRect: vi.fn(),
        fill: vi.fn(),
        stroke: vi.fn(),
        fillRect: vi.fn(),
        strokeRect: vi.fn(),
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

    it('renders stickman and stickman_prehistoric with varied actions, backdrops, objects, and auto-populated empty actors', () => {
        const drawStickman = getMotionRenderer('stickman');
        const drawPrehistoric = getMotionRenderer('stickman_prehistoric');

        const actions = ['berdiri', 'berjalan', 'melambai', 'menunjuk', 'duduk', 'berpikir', 'berlari'];
        const expressions = ['datar', 'senang', 'sedih', 'kaget', 'marah', 'bingung', 'serius'];
        const backgrounds = ['gua_purba', 'hutan', 'jalan_kota', 'ruang_tamu', 'kantor', 'langit_malam', 'papan_tulis'];
        const energies: StickmanEnergyPreset[] = ['auto', 'energetic', 'storyteller', 'comedy', 'calm'];

        for (let i = 0; i < actions.length; i++) {
            const ctx = createMockCanvasContext();
            const plan: MotionPlanData = {
                version: 1,
                style: 'stickman',
                orientation: '9:16',
                fps: 30,
                palette: { bg: '#FFF1D6', accent: '#F59E0B', ink: '#1B1B1B' },
                stickman: {
                    ...DEFAULT_STICKMAN_CONFIG,
                    energy: energies[i % energies.length],
                },
                scenes: [
                    {
                        id: `s${i + 1}`,
                        start_ms: i * 5000,
                        duration_ms: 5000,
                        title_big: 'GERAK DINAMIS',
                        title_small: '',
                        narration: 'Aku berjalan menelusuri jejak di tanah berbatu tanpa rasa takut.',
                        subtitle: 'Aku berjalan menelusuri jejak di tanah berbatu tanpa rasa takut.',
                        background: { preset: backgrounds[i], variant: (i % 3) + 1 },
                        actors:
                            i === 0
                                ? [] // empty actor fallback test
                                : [
                                      {
                                          id: 'a1',
                                          type: 'stickman',
                                          variant: i % 2 === 0 ? 'anak' : 'dewasa',
                                          pos: [0.5, 0.77],
                                          scale: 1,
                                          expression: expressions[i],
                                          action: actions[i],
                                          props: ['topi_biru', 'kacamata', 'kopi'],
                                      },
                                  ],
                        objects: [
                            { type: 'api_unggun', pos: [0.2, 0.77] },
                            { type: 'mamut', pos: [0.8, 0.77] },
                        ],
                        camera: { move: i % 2 === 0 ? 'pan_kanan' : 'follow_actor' },
                        transition_in: i % 2 === 0 ? 'slide' : 'fade',
                    },
                ],
            };

            drawStickman(ctx, 1.5, plan.scenes[0], plan, 720, 1280);
            expect(ctx.stroke).toHaveBeenCalled();

            const ctxCave = createMockCanvasContext();
            drawPrehistoric(ctxCave, 1.8, plan.scenes[0], { ...plan, style: 'stickman_prehistoric' }, 720, 1280);
            expect(ctxCave.stroke).toHaveBeenCalled();
            expect(ctxCave.fill).toHaveBeenCalled();
        }
    });
});
