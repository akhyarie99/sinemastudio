export interface MotionPalette {
    bg: string;
    accent: string;
    ink: string;
}

export interface MotionActor {
    id: string;
    type: string;
    variant: string;
    pos: [number, number];
    scale: number;
    expression: string;
    action: string;
    props: string[];
}

export interface MotionObject {
    type: string;
    pos: [number, number];
}

export interface MotionScene {
    id: string;
    start_ms: number;
    duration_ms: number;
    title_big: string;
    title_small: string;
    narration: string;
    subtitle: string;
    background: {
        preset: string;
        variant: number;
    };
    actors: MotionActor[];
    objects: MotionObject[];
    camera: {
        move: string;
    };
    transition_in: string;
}

export interface MotionPlanData {
    version: number;
    style: string;
    orientation: '9:16' | '16:9';
    fps: number;
    palette: MotionPalette;
    scenes: MotionScene[];
}

export type MotionDrawFn = (
    ctx: CanvasRenderingContext2D,
    localTimeSec: number,
    scene: MotionScene,
    plan: MotionPlanData,
    width: number,
    height: number,
) => void;
