export interface MotionPalette {
    bg: string;
    accent: string;
    ink: string;
}

export type KineticLayoutPreset =
    | 'auto'
    | 'corner_3d'
    | 'slam_center'
    | 'editorial_split'
    | 'diagonal_slash'
    | 'orbit_stack';

export type KineticEnterFrom =
    | 'auto'
    | 'left'
    | 'right'
    | 'top'
    | 'bottom'
    | 'zoom'
    | 'corner_turn';

export type KineticExitTo =
    | 'auto'
    | 'none'
    | 'left'
    | 'right'
    | 'top'
    | 'bottom'
    | 'zoom_out'
    | 'orbit_turn';

export type KineticAnchorPosition = 'center' | 'upper' | 'lower' | 'left' | 'right';
export type KineticWeightMode = 'mixed' | 'thin' | 'bold' | 'ultra';
export type KineticThemeId =
    | 'cinema_amber'
    | 'teal_lime'
    | 'neon_cyber'
    | 'ivory_editorial'
    | 'crimson_dark'
    | 'custom';

export interface KineticEffectsConfig {
    spotlight: boolean;
    particles: boolean;
    grid: boolean;
    watermark: boolean;
    letterbox: boolean;
    glow: boolean;
    shake: boolean;
}

export interface KineticStyleConfig {
    preset: KineticLayoutPreset;
    enterFrom: KineticEnterFrom;
    exitTo: KineticExitTo;
    position: KineticAnchorPosition;
    weightMode: KineticWeightMode;
    fontScale: number;
    tiltDeg: number;
    theme: KineticThemeId;
    bgColor: string;
    textColor: string;
    accentColor: string;
    highlightColor: string;
    effects: KineticEffectsConfig;
}

export const KINETIC_THEME_PRESETS: Record<
    Exclude<KineticThemeId, 'custom'>,
    { bgColor: string; textColor: string; accentColor: string; highlightColor: string }
> = {
    cinema_amber: {
        bgColor: '#060A14',
        textColor: '#F8FAFC',
        accentColor: '#F59E0B',
        highlightColor: '#EA580C',
    },
    teal_lime: {
        bgColor: '#05384B',
        textColor: '#FFFFFF',
        accentColor: '#D9F93B',
        highlightColor: '#F59E0B',
    },
    neon_cyber: {
        bgColor: '#090617',
        textColor: '#F1F5F9',
        accentColor: '#22D3EE',
        highlightColor: '#F43F5E',
    },
    ivory_editorial: {
        bgColor: '#F5F0E6',
        textColor: '#111827',
        accentColor: '#DC2626',
        highlightColor: '#D97706',
    },
    crimson_dark: {
        bgColor: '#120508',
        textColor: '#FFF1F2',
        accentColor: '#FB7185',
        highlightColor: '#FBBF24',
    },
};

export const DEFAULT_KINETIC_CONFIG: KineticStyleConfig = {
    preset: 'auto',
    enterFrom: 'auto',
    exitTo: 'auto',
    position: 'center',
    weightMode: 'mixed',
    fontScale: 1,
    tiltDeg: 14,
    theme: 'cinema_amber',
    bgColor: KINETIC_THEME_PRESETS.cinema_amber.bgColor,
    textColor: KINETIC_THEME_PRESETS.cinema_amber.textColor,
    accentColor: KINETIC_THEME_PRESETS.cinema_amber.accentColor,
    highlightColor: KINETIC_THEME_PRESETS.cinema_amber.highlightColor,
    effects: {
        spotlight: true,
        particles: true,
        grid: true,
        watermark: true,
        letterbox: true,
        glow: true,
        shake: true,
    },
};

export type StickmanEnergyPreset = 'auto' | 'energetic' | 'storyteller' | 'comedy' | 'calm';
export type StickmanDirection = 'auto' | 'left_to_right' | 'right_to_left' | 'center';
export type StickmanThemeId = 'auto' | 'warm_comic' | 'prehistoric_cave' | 'chalk_dark' | 'notebook_blue' | 'custom';

export interface StickmanEffectsConfig {
    reactions: boolean;
    particles: boolean;
    shadows: boolean;
    autoPopulate: boolean;
}

export interface StickmanStyleConfig {
    energy: StickmanEnergyPreset;
    direction: StickmanDirection;
    strokeScale: number;
    actorScale: number;
    cameraIntensity: number;
    theme: StickmanThemeId;
    bgColor: string;
    inkColor: string;
    accentColor: string;
    effects: StickmanEffectsConfig;
}

export const STICKMAN_THEME_PRESETS: Record<
    Exclude<StickmanThemeId, 'auto' | 'custom'>,
    { bgColor: string; inkColor: string; accentColor: string }
> = {
    warm_comic: {
        bgColor: '#FFF1D6',
        inkColor: '#1B1B1B',
        accentColor: '#F59E0B',
    },
    prehistoric_cave: {
        bgColor: '#E7D3B0',
        inkColor: '#291D12',
        accentColor: '#C2410C',
    },
    chalk_dark: {
        bgColor: '#0F172A',
        inkColor: '#F8FAFC',
        accentColor: '#38BDF8',
    },
    notebook_blue: {
        bgColor: '#F8FAFC',
        inkColor: '#1E3A8A',
        accentColor: '#EF4444',
    },
};

export const DEFAULT_STICKMAN_CONFIG: StickmanStyleConfig = {
    energy: 'auto',
    direction: 'auto',
    strokeScale: 1,
    actorScale: 1,
    cameraIntensity: 1,
    theme: 'auto',
    bgColor: STICKMAN_THEME_PRESETS.warm_comic.bgColor,
    inkColor: STICKMAN_THEME_PRESETS.warm_comic.inkColor,
    accentColor: STICKMAN_THEME_PRESETS.warm_comic.accentColor,
    effects: {
        reactions: true,
        particles: true,
        shadows: true,
        autoPopulate: true,
    },
};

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
    style?: string;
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
    video_asset_uuid?: string | null;
    video_url?: string | null;
}

export type MotionFusionMode = 'none' | 'alternate' | 'kinetic_overlay';

export interface MotionPlanData {
    version: number;
    style: string;
    secondary_style?: string | null;
    fusion_mode?: MotionFusionMode;
    orientation: '9:16' | '16:9';
    fps: number;
    palette: MotionPalette;
    scenes: MotionScene[];
    kinetic?: KineticStyleConfig;
    stickman?: StickmanStyleConfig;
}

export type MotionDrawFn = (
    ctx: CanvasRenderingContext2D,
    localTimeSec: number,
    scene: MotionScene,
    plan: MotionPlanData,
    width: number,
    height: number,
) => void;
