import { drawChibiScene } from '@/render/motion/renderers/chibi';
import { drawDarkSilhouetteScene } from '@/render/motion/renderers/dark_silhouette';
import { drawFlatCartoonScene } from '@/render/motion/renderers/flat';
import { drawKineticTypographyScene } from '@/render/motion/renderers/kinetic';
import { drawHistoryMapScene } from '@/render/motion/renderers/map';
import { drawMuslimFlatScene } from '@/render/motion/renderers/muslim_flat';
import { drawPaperCutScene } from '@/render/motion/renderers/papercut';
import { drawRobloxScene } from '@/render/motion/renderers/roblox';
import { drawStickmanScene } from '@/render/motion/renderers/stickman';
import { drawPrehistoricStickmanScene } from '@/render/motion/renderers/stickman_prehistoric';
import type { MotionDrawFn } from '@/render/motion/renderers/types';
import { drawWhiteboardScene } from '@/render/motion/renderers/whiteboard';

const REGISTRY: Record<string, MotionDrawFn> = {
    stickman: drawStickmanScene,
    flat: drawFlatCartoonScene,
    whiteboard: drawWhiteboardScene,
    stickman_prehistoric: drawPrehistoricStickmanScene,
    papercut: drawPaperCutScene,
    map: drawHistoryMapScene,
    kinetic: drawKineticTypographyScene,
    roblox_blocky: drawRobloxScene,
    muslim_flat: drawMuslimFlatScene,
    dark_silhouette: drawDarkSilhouetteScene,
    chibi_2d: drawChibiScene,
};

export function getMotionRenderer(style: string): MotionDrawFn {
    return REGISTRY[style] ?? drawStickmanScene;
}

export function listMotionRenderers(): string[] {
    return Object.keys(REGISTRY);
}
