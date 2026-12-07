import Ajv from 'ajv';
import schema from '@/render/motion/schema.json';
import type { MotionPlanData, MotionScene } from '@/render/motion/renderers/types';

const ajv = new Ajv({ allErrors: true, removeAdditional: true });
const validateFn = ajv.compile(schema);

export interface ValidationFixResult {
    valid: boolean;
    plan: MotionPlanData;
    fixes: string[];
    errors: string[];
}

export function validateAndFixMotionPlan(
    raw: unknown,
    fallbackStyle = 'stickman',
    fallbackOrientation: '9:16' | '16:9' = '9:16',
): ValidationFixResult {
    const fixes: string[] = [];
    const input = structuredClone(typeof raw === 'object' && raw !== null ? raw : {}) as Record<string, unknown>;

    const allowedRoot = new Set(['version', 'style', 'orientation', 'fps', 'palette', 'scenes']);
    for (const key of Object.keys(input)) {
        if (!allowedRoot.has(key)) {
            fixes.push(`Properti asing "${key}" dihapus`);
            delete input[key];
        }
    }

    if (input.version !== 1) {
        input.version = 1;
        fixes.push('Versi skema diatur ke 1');
    }

    if (typeof input.style !== 'string' || !input.style) {
        input.style = fallbackStyle;
        fixes.push(`Gaya diatur ke ${fallbackStyle}`);
    }

    if (input.orientation !== '9:16' && input.orientation !== '16:9') {
        input.orientation = fallbackOrientation;
        fixes.push(`Orientasi diatur ke ${fallbackOrientation}`);
    }

    if (typeof input.fps !== 'number' || input.fps < 24 || input.fps > 60) {
        input.fps = 30;
        fixes.push('FPS disesuaikan ke 30');
    }

    const rawPalette = (typeof input.palette === 'object' && input.palette !== null ? input.palette : {}) as Record<
        string,
        unknown
    >;
    input.palette = {
        bg: typeof rawPalette.bg === 'string' ? rawPalette.bg : '#FFF1D6',
        accent: typeof rawPalette.accent === 'string' ? rawPalette.accent : '#F59E0B',
        ink: typeof rawPalette.ink === 'string' ? rawPalette.ink : '#1B1B1B',
    };

    const rawScenes = Array.isArray(input.scenes) ? input.scenes : [];
    if (rawScenes.length === 0) {
        fixes.push('Menambahkan adegan default karena scenes kosong');
        rawScenes.push({
            id: 's1',
            duration_ms: 5000,
            narration: 'Adegan pembuka.',
            background: { preset: 'studio_minimal', variant: 1 },
        });
    }

    let cursorMs = 0;
    const fixedScenes: MotionScene[] = rawScenes.map((s, idx) => {
        const scene = (typeof s === 'object' && s !== null ? s : {}) as Record<string, unknown>;
        const id = typeof scene.id === 'string' && scene.id ? scene.id : `s${idx + 1}`;
        let durationMs = typeof scene.duration_ms === 'number' ? Math.round(scene.duration_ms) : 5000;
        if (durationMs < 3000 || durationMs > 7000) {
            const clamped = Math.max(3000, Math.min(7000, durationMs));
            fixes.push(`Durasi ${id} disesuaikan dari ${durationMs}ms ke ${clamped}ms`);
            durationMs = clamped;
        }

        const bg = (typeof scene.background === 'object' && scene.background !== null ? scene.background : {}) as Record<
            string,
            unknown
        >;
        const actors = Array.isArray(scene.actors)
            ? scene.actors.slice(0, 3).map((a, aIdx) => {
                  const actor = (typeof a === 'object' && a !== null ? a : {}) as Record<string, unknown>;
                  const pos = Array.isArray(actor.pos) && actor.pos.length >= 2 ? actor.pos : [0.5, 0.78];
                  return {
                      id: typeof actor.id === 'string' ? actor.id : `a${aIdx + 1}`,
                      type: typeof actor.type === 'string' ? actor.type : String(input.style),
                      variant: typeof actor.variant === 'string' ? actor.variant : 'dewasa',
                      pos: [
                          Math.max(0.08, Math.min(0.92, Number(pos[0]) || 0.5)),
                          Math.max(0.2, Math.min(0.95, Number(pos[1]) || 0.78)),
                      ] as [number, number],
                      scale: Math.max(0.3, Math.min(2.2, Number(actor.scale) || 1.0)),
                      expression: typeof actor.expression === 'string' ? actor.expression : 'datar',
                      action: typeof actor.action === 'string' ? actor.action : 'berdiri',
                      props: Array.isArray(actor.props) ? actor.props.map(String) : [],
                  };
              })
            : [];

        const fixed: MotionScene = {
            id,
            start_ms: cursorMs,
            duration_ms: durationMs,
            title_big: typeof scene.title_big === 'string' ? scene.title_big : '',
            title_small: typeof scene.title_small === 'string' ? scene.title_small : '',
            narration: typeof scene.narration === 'string' ? scene.narration : '',
            subtitle:
                typeof scene.subtitle === 'string'
                    ? scene.subtitle
                    : typeof scene.narration === 'string'
                      ? scene.narration
                      : '',
            background: {
                preset: typeof bg.preset === 'string' ? bg.preset : 'studio_minimal',
                variant: typeof bg.variant === 'number' ? bg.variant : 1,
            },
            actors,
            objects: Array.isArray(scene.objects)
                ? scene.objects.slice(0, 6).map((o) => {
                      const obj = (typeof o === 'object' && o !== null ? o : {}) as Record<string, unknown>;
                      const opos = Array.isArray(obj.pos) && obj.pos.length >= 2 ? obj.pos : [0.2, 0.8];
                      return {
                          type: typeof obj.type === 'string' ? obj.type : 'ikon',
                          pos: [Number(opos[0]) || 0.2, Number(opos[1]) || 0.8] as [number, number],
                      };
                  })
                : [],
            camera: {
                move:
                    typeof (scene.camera as Record<string, unknown> | undefined)?.move === 'string'
                        ? String((scene.camera as Record<string, unknown>).move)
                        : 'zoom_in_pelan',
            },
            transition_in: typeof scene.transition_in === 'string' ? scene.transition_in : 'fade',
        };

        cursorMs += durationMs;
        return fixed;
    });

    input.scenes = fixedScenes;

    const valid = Boolean(validateFn(input));
    const errors = valid
        ? []
        : (validateFn.errors ?? []).map((e) => `${e.instancePath || '/'} ${e.message ?? 'invalid'}`);

    return {
        valid,
        plan: input as unknown as MotionPlanData,
        fixes,
        errors,
    };
}
