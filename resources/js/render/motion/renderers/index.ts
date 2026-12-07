import { drawFlatCartoonScene } from '@/render/motion/renderers/flat';
import { drawStickmanScene } from '@/render/motion/renderers/stickman';
import type { MotionDrawFn } from '@/render/motion/renderers/types';

const REGISTRY: Record<string, MotionDrawFn> = {
    stickman: drawStickmanScene,
    flat: drawFlatCartoonScene,
};

export function getMotionRenderer(style: string): MotionDrawFn {
    return REGISTRY[style] ?? drawStickmanScene;
}
