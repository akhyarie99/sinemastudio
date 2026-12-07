export interface CameraTransform {
    scale: number;
    translateX: number;
    translateY: number;
}

export function easeInOutSine(t: number): number {
    const clamped = Math.max(0, Math.min(1, t));
    const val = -(Math.cos(Math.PI * clamped) - 1) / 2;
    return val === 0 ? 0 : val;
}

export function computeCameraTransform(
    effect: string,
    progressRatio: number,
    width: number,
    height: number,
): CameraTransform {
    const p = easeInOutSine(progressRatio);
    const isFast = effect.endsWith('_fast');
    const mult = isFast ? 1.5 : 1.0;

    switch (effect) {
        case 'zoom_in':
            return { scale: 1 + 0.15 * p, translateX: 0, translateY: 0 };
        case 'zoom_out':
            return { scale: 1.15 - 0.15 * p, translateX: 0, translateY: 0 };
        case 'pan_left':
            return { scale: 1.12, translateX: (0.06 - 0.12 * p) * width, translateY: 0 };
        case 'pan_right':
            return { scale: 1.12, translateX: (-0.06 + 0.12 * p) * width, translateY: 0 };
        case 'tilt_up':
        case 'tilt_up_fast':
            return { scale: 1.12 * (isFast ? 1.04 : 1), translateX: 0, translateY: (0.06 - 0.12 * p) * height * mult };
        case 'tilt_down':
            return { scale: 1.12, translateX: 0, translateY: (-0.06 + 0.12 * p) * height };
        case 'static':
        default:
            return { scale: 1, translateX: 0, translateY: 0 };
    }
}
