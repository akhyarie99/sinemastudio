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
        direction: 'ltr',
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
        bezierCurveTo: vi.fn(),
        setLineDash: vi.fn(),
        arc: vi.fn(),
        ellipse: vi.fn(),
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
    it('registers all 11 motion renderers as pure draw functions', () => {
        const names = listMotionRenderers();
        expect(names).toHaveLength(11);
        for (const name of [
            'stickman',
            'flat',
            'whiteboard',
            'stickman_prehistoric',
            'papercut',
            'map',
            'kinetic',
            'roblox_blocky',
            'muslim_flat',
            'dark_silhouette',
            'chibi_2d',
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

    it('renders flat, whiteboard, papercut, and map styles across variants and empty-actor scenes cleanly', () => {
        const variants = ['dewasa', 'wanita', 'anak', 'orang_tua', 'purba'];
        const styles = ['flat', 'whiteboard', 'papercut', 'map'] as const;

        for (const style of styles) {
            const drawFn = getMotionRenderer(style);
            variants.forEach((variant, idx) => {
                const ctx = createMockCanvasContext();
                const plan: MotionPlanData = {
                    version: 1,
                    style,
                    orientation: idx % 2 === 0 ? '9:16' : '16:9',
                    fps: 30,
                    palette: { bg: '#FFF1D6', accent: '#F59E0B', ink: '#1B1B1B' },
                    scenes: [
                        {
                            id: `s_${idx}`,
                            start_ms: idx * 4000,
                            duration_ms: 4000,
                            title_big: 'GAYA CERITA',
                            title_small: '',
                            narration: 'Ibu dan anak berjalan menuju taman sambil melihat ide baru.',
                            subtitle: 'Ibu dan anak berjalan menuju taman sambil melihat ide baru.',
                            background: { preset: 'taman', variant: (idx % 3) + 1 },
                            actors:
                                idx === 0
                                    ? []
                                    : [
                                          {
                                              id: `a_${idx}`,
                                              type: style,
                                              variant,
                                              pos: [0.5, 0.77],
                                              scale: 1,
                                              expression: 'senang',
                                              action: 'melambai',
                                              props: ['tas', 'topi_biru', 'laptop'],
                                          },
                                      ],
                            objects: [],
                            camera: { move: 'pan_kanan' },
                            transition_in: 'fade',
                        },
                    ],
                };
                drawFn(ctx, 1.2, plan.scenes[0], plan, idx % 2 === 0 ? 720 : 1280, idx % 2 === 0 ? 1280 : 720);
                expect(ctx.fillRect).toHaveBeenCalled();
            });
        }
    });

    it('renders trending faceless styles (roblox_blocky, muslim_flat, dark_silhouette, chibi_2d) cleanly', () => {
        const styles = ['roblox_blocky', 'muslim_flat', 'dark_silhouette', 'chibi_2d'] as const;
        const variants = ['dewasa', 'wanita'];

        for (const style of styles) {
            const drawFn = getMotionRenderer(style);
            variants.forEach((variant, idx) => {
                const ctx = createMockCanvasContext();
                const plan: MotionPlanData = {
                    version: 1,
                    style,
                    orientation: idx % 2 === 0 ? '9:16' : '16:9',
                    fps: 30,
                    palette: { bg: '#0F172A', accent: '#F59E0B', ink: '#FFFFFF' },
                    scenes: [
                        {
                            id: `trend_${style}_${idx}`,
                            start_ms: 0,
                            duration_ms: 4500,
                            title_big: 'KISAH INSPIRATIF',
                            title_small: '',
                            narration: 'Seorang muslimah dan sahabatnya berjalan tenang menimba ilmu.',
                            subtitle: 'Menimba ilmu dengan tenang dan fokus.',
                            background: { preset: 'masjid', variant: 1 },
                            actors: [
                                {
                                    id: `actor_${idx}`,
                                    type: style,
                                    variant,
                                    pos: [0.5, 0.78],
                                    scale: 1.1,
                                    expression: 'senang',
                                    action: 'berjalan',
                                    props: ['buku', 'laptop'],
                                },
                            ],
                            objects: [],
                            camera: { move: 'zoom_in_pelan' },
                            transition_in: 'fade',
                        },
                    ],
                };
                drawFn(ctx, 1.4, plan.scenes[0], plan, idx % 2 === 0 ? 720 : 1280, idx % 2 === 0 ? 1280 : 720);
                expect(ctx.fillRect).toHaveBeenCalled();
            });
        }
    });

    it('normalizes legacy floating corner actors/objects, diversifies staging & SFX events', async () => {
        const { resolveMotionActors, resolveSceneObjects, groundStageY } = await import('@/render/motion/renderers/shared');
        const { buildMotionSfxEvents, resolveBgmMood } = await import('@/render/motion/audioFx');

        const legacyPlan: MotionPlanData = {
            version: 1,
            style: 'roblox_blocky',
            orientation: '9:16',
            fps: 30,
            palette: { bg: '#DBEAFE', accent: '#F59E0B', ink: '#0F172A' },
            scenes: [
                {
                    id: 's1',
                    start_ms: 0,
                    duration_ms: 4000,
                    title_big: 'MISTERI MALAM',
                    title_small: '',
                    narration: 'Tiba-tiba dia menghilang di tengah gelapnya hutan.',
                    subtitle: 'Tiba-tiba menghilang',
                    background: { preset: 'langit_malam', variant: 1 },
                    actors: [
                        { id: 'a1', type: 'roblox_blocky', variant: 'anak', pos: [0.08, 0.2], scale: 1, expression: 'datar', action: 'berdiri', props: [] },
                    ],
                    objects: [{ type: 'pohon', pos: [0.95, 0.1] }],
                    camera: { move: 'zoom_in_pelan' },
                    transition_in: 'fade',
                },
                {
                    id: 's2',
                    start_ms: 4000,
                    duration_ms: 4000,
                    title_big: '',
                    title_small: '',
                    narration: 'Semua warga mencari tanpa henti hingga fajar tiba.',
                    subtitle: 'Warga mencari',
                    background: { preset: 'hutan', variant: 2 },
                    actors: [
                        { id: 'a1', type: 'roblox_blocky', variant: 'anak', pos: [0.08, 0.2], scale: 1, expression: 'datar', action: 'berdiri', props: [] },
                    ],
                    objects: [{ type: 'awas_jam', pos: [0.95, 0.9] }],
                    camera: { move: 'zoom_in_pelan' },
                    transition_in: 'fade',
                },
            ],
        };

        const actorsS1 = resolveMotionActors(legacyPlan.scenes[0], legacyPlan, 0);
        const actorsS2 = resolveMotionActors(legacyPlan.scenes[1], legacyPlan, 1);
        expect(actorsS1[0].actor.pos[0]).toBeGreaterThanOrEqual(0.2);
        expect(actorsS1[0].actor.pos[1]).toBeGreaterThanOrEqual(0.7);
        expect(actorsS1[0].actor.pos[0]).not.toBe(actorsS2[0].actor.pos[0]);

        const treeObjs = resolveSceneObjects(legacyPlan.scenes[0], 0, false, true);
        expect(treeObjs[0].pos[1]).toBeGreaterThanOrEqual(0.72);
        expect(groundStageY(0.2, 720 * 0.77, 720)).toBeCloseTo(720 * 0.77, 0);

        expect(resolveBgmMood('auto', legacyPlan.scenes[0].narration)).toBe('mystery');
        expect(buildMotionSfxEvents(legacyPlan).length).toBeGreaterThan(0);

        const { DEFAULT_SUBTITLE_STYLE } = await import('@/render/subtitles');
        expect(DEFAULT_SUBTITLE_STYLE.box).toBeNull();
    });

    it('resolves Motion Multi-Style Fusion (alternate & kinetic_overlay) cleanly', async () => {
        const { resolveSceneStyleForFusion, drawKineticKeywordAccentOverlay } = await import(
            '@/render/motion/renderers/shared'
        );
        const plan: MotionPlanData = {
            version: 1,
            style: 'roblox_blocky',
            secondary_style: 'kinetic',
            fusion_mode: 'alternate',
            orientation: '9:16',
            fps: 30,
            palette: { bg: '#0F172A', accent: '#F59E0B', ink: '#FFFFFF' },
            scenes: [
                {
                    id: 's1',
                    start_ms: 0,
                    duration_ms: 4000,
                    title_big: '',
                    title_small: '',
                    narration: 'Dia berjalan menyusuri lorong gelap dengan senter.',
                    subtitle: 'Lorong gelap',
                    background: { preset: 'langit_malam', variant: 1 },
                    actors: [],
                    objects: [],
                    camera: { move: 'zoom_in_pelan' },
                    transition_in: 'fade',
                },
                {
                    id: 's2',
                    start_ms: 4000,
                    duration_ms: 4000,
                    title_big: '',
                    title_small: '',
                    narration: 'Ternyata ada rahasia mengejutkan di balik pintu biru!',
                    subtitle: 'Rahasia pintu biru!',
                    background: { preset: 'ruang_tamu', variant: 2 },
                    actors: [],
                    objects: [],
                    camera: { move: 'zoom_out' },
                    transition_in: 'slide',
                },
            ],
        };

        expect(resolveSceneStyleForFusion(plan, plan.scenes[0], 0)).toBe('roblox_blocky');
        expect(resolveSceneStyleForFusion(plan, plan.scenes[1], 1)).toBe('kinetic');

        const ctx = createMockCanvasContext();
        drawKineticKeywordAccentOverlay(ctx, 0.2, plan.scenes[0], plan.palette, 720, 1280);
        expect(ctx.fillText).toHaveBeenCalled();

        // Arabic RTL kinetic keyword & RTL subtitle rendering
        const { drawSubtitle, DEFAULT_SUBTITLE_STYLE, splitIntoSubtitleChunks } = await import('@/render/subtitles');
        const arabicScene = {
            ...plan.scenes[0],
            narration: 'بِسْمِ اللَّهِ الرَّحْمَٰنِ الرَّحِيمِ',
        };
        drawKineticKeywordAccentOverlay(ctx, 0.25, arabicScene, plan.palette, 720, 1280);
        expect(ctx.fillText).toHaveBeenCalled();

        const arChunks = splitIntoSubtitleChunks(arabicScene.narration, 4000, 0, 30, 2);
        drawSubtitle(ctx, 720, 1280, arChunks[0], DEFAULT_SUBTITLE_STYLE, 'bottom', 'medium', 0.5);
        expect((ctx as unknown as { direction?: string }).direction).toBe('rtl');

        // Inline mixed Latin + Arabic narration automatically splits Arabic into its own subtitle chunk
        const mixedChunks = splitIntoSubtitleChunks(
            'Mari resapi firman-Nya: وَاصْبِرْ وَمَا صَبْرُكَ إِلَّا بِاللَّهِ. Keep moving forward!',
            6000,
            0,
            42,
            2,
        );
        expect(mixedChunks.map((c) => c.text)).toEqual([
            'Mari resapi firman-Nya:',
            'وَاصْبِرْ وَمَا صَبْرُكَ إِلَّا بِاللَّهِ.',
            'Keep moving forward!',
        ]);
    });

    it('renders 2-character Podcast Studio frames in 16:9 and 9:16 with active speaker switch & RTL subtitles', async () => {
        const { drawPodcastFrame, resolveActiveTurn } = await import('@/render/podcast/renderer');
        const state = {
            podcast_style: 'kajian_islami' as const,
            backdrop_theme: 'islamic_majlis' as const,
            host_name: 'Dimas',
            guest_name: 'Nadia',
            host_voice_id: 1,
            guest_voice_id: 2,
            host_avatar: 'pria_peci' as const,
            guest_avatar: 'wanita_hijab' as const,
            host_color: '#FACC15',
            guest_color: '#38BDF8',
            show_subtitle: true,
            subtitle_box: false,
            show_speaker_badge: true,
            tone: '',
            turns: [
                { speaker: 'host' as const, emotion: 'antusias', text: 'Assalamu alaikum Nadia!', start_ms: 0, end_ms: 2500 },
                { speaker: 'guest' as const, emotion: 'tenang', text: 'وَاصْبِرْ وَمَا صَبْرُكَ إِلَّا بِاللَّهِ.', start_ms: 2680, end_ms: 6000 },
            ],
        };

        expect(resolveActiveTurn(state.turns, 1200)?.speaker).toBe('host');
        expect(resolveActiveTurn(state.turns, 3500)?.speaker).toBe('guest');

        const ctx = createMockCanvasContext();
        drawPodcastFrame(ctx, { state, title: 'Podcast Uji', timeMs: 1200, width: 1280, height: 720 });
        expect(ctx.fillText).toHaveBeenCalled();

        drawPodcastFrame(ctx, { state, title: 'Podcast Uji', timeMs: 3500, width: 720, height: 1280 });
        expect((ctx as unknown as { direction?: string }).direction).toBe('rtl');

        // Storyboard mode renders Ken Burns image keyframe cleanly
        const storyboardState = {
            ...state,
            visual_mode: 'storyboard' as const,
            turns: [
                { ...state.turns[0], camera_angle: 'mcu_host' as const, image_url: '/fake/shot1.png' },
                state.turns[1],
            ],
        };
        const turnMedia = new Map([
            [0, { kind: 'image' as const, source: {} as CanvasImageSource, width: 1280, height: 720 }],
        ]);
        const ctxDrawImg = { ...createMockCanvasContext(), drawImage: vi.fn() } as unknown as CanvasRenderingContext2D;
        drawPodcastFrame(ctxDrawImg, { state: storyboardState, title: 'Podcast Flow', timeMs: 1200, width: 1280, height: 720, turnMedia });
        expect(ctxDrawImg.drawImage).toHaveBeenCalled();
    });
});
