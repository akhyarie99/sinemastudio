export interface MergerShotInput {
    id: number;
    position: number;
    title: string;
    camera_effect: string;
    overlay_effect: string;
    image_url: string | null;
    video_url: string | null;
    duration_ms?: number | null;
}

export interface MergerSceneInput {
    id: number;
    position: number;
    title: string;
    narration: string;
    voice_duration_ms: number | null;
    voice_url: string | null;
    shots: MergerShotInput[];
}

export interface TimelineClip {
    shotId: number;
    sceneId: number;
    scenePosition: number;
    shotPosition: number;
    title: string;
    startMs: number;
    durationMs: number;
    endMs: number;
    imageUrl: string | null;
    videoUrl: string | null;
    cameraEffect: string;
    overlayEffect: string;
    narration: string;
    sourceKind: 'video' | 'image' | 'empty';
}

export interface BuiltTimeline {
    clips: TimelineClip[];
    voiceWindows: Array<{ sceneId: number; url: string; startMs: number; durationMs: number }>;
    totalDurationMs: number;
}

/**
 * Compute clip timings: each shot in a scene gets sceneAudioMs / shotCount (min 2000ms).
 * Video clips shorter than slot duration loop/freeze; longer clips trim at slot end.
 */
export function buildTimeline(scenes: MergerSceneInput[]): BuiltTimeline {
    const clips: TimelineClip[] = [];
    const voiceWindows: Array<{ sceneId: number; url: string; startMs: number; durationMs: number }> = [];
    let cursorMs = 0;

    for (const scene of scenes) {
        const shots = scene.shots.length > 0 ? scene.shots : [];
        const shotCount = Math.max(1, shots.length);
        const rawSceneMs = scene.voice_duration_ms && scene.voice_duration_ms > 0 ? scene.voice_duration_ms : shotCount * 4000;
        const perShotMs = Math.max(2000, Math.round(rawSceneMs / shotCount));
        const sceneStartMs = cursorMs;

        shots.forEach((shot, idx) => {
            const dur = idx === shots.length - 1 ? Math.max(2000, rawSceneMs - perShotMs * (shots.length - 1)) : perShotMs;
            clips.push({
                shotId: shot.id,
                sceneId: scene.id,
                scenePosition: scene.position,
                shotPosition: shot.position,
                title: shot.title,
                startMs: cursorMs,
                durationMs: dur,
                endMs: cursorMs + dur,
                imageUrl: shot.image_url,
                videoUrl: shot.video_url,
                cameraEffect: shot.camera_effect || 'zoom_in',
                overlayEffect: shot.overlay_effect || 'none',
                narration: scene.narration,
                sourceKind: shot.video_url ? 'video' : shot.image_url ? 'image' : 'empty',
            });
            cursorMs += dur;
        });

        if (scene.voice_url) {
            voiceWindows.push({
                sceneId: scene.id,
                url: scene.voice_url,
                startMs: sceneStartMs,
                durationMs: Math.max(2000, cursorMs - sceneStartMs),
            });
        }
    }

    return {
        clips,
        voiceWindows,
        totalDurationMs: cursorMs,
    };
}

export function resolveAspectDimensions(aspect: string): { width: number; height: number; bitrate: number } {
    switch (aspect) {
        case '9:16':
            return { width: 720, height: 1280, bitrate: 4_000_000 };
        case '1:1':
            return { width: 1080, height: 1080, bitrate: 5_000_000 };
        case '4:5':
            return { width: 864, height: 1080, bitrate: 4_000_000 };
        case '4:3':
            return { width: 960, height: 720, bitrate: 3_500_000 };
        default:
            return { width: 1280, height: 720, bitrate: 4_000_000 };
    }
}
