import { drawFlatCartoonScene } from '@/render/motion/renderers/flat';
import { drawKineticTypographyScene } from '@/render/motion/renderers/kinetic';
import { drawHistoryMapScene } from '@/render/motion/renderers/map';
import { drawPaperCutScene } from '@/render/motion/renderers/papercut';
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
};

export function getMotionRenderer(style: string): MotionDrawFn {
    return REGISTRY[style] ?? drawStickmanScene;
}

export function listMotionRenderers(): string[] {
    return Object.keys(REGISTRY);
}
