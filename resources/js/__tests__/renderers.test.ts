import { describe, expect, it } from 'vitest';
import { getMotionRenderer, listMotionRenderers } from '@/render/motion/renderers';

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
});
