import { computeCameraTransform } from '@/render/effects/camera';
import {
    drawOverlayParticles,
    drawVignette,
    drawWatermark,
    getCanvasFilterCss,
} from '@/render/effects/particles';
import {
    DEFAULT_SUBTITLE_STYLE,
    drawSubtitle,
    type SubtitleCanvasStyle,
    type SubtitleChunk,
} from '@/render/subtitles';
import type { TimelineClip } from '@/render/timeline';

export interface MergerRenderSettings {
    aspect: string;
    fitMode: 'cover' | 'fit_blur';
    colorFilter: string;
    vignette: boolean;
    subtitleEnabled: boolean;
    subtitleStyle: SubtitleCanvasStyle;
    subtitleSize: 'small' | 'medium' | 'large';
    subtitlePosition: 'bottom' | 'center' | 'top';
    watermarkType: 'none' | 'text' | 'logo';
    watermarkText: string;
    watermarkPosition: 'top_right' | 'top_left' | 'bottom_right' | 'bottom_left';
    watermarkOpacity: number;
}

export interface LoadedMediaMap {
    images: Map<number, ImageBitmap | HTMLImageElement>;
    videos: Map<number, HTMLVideoElement>;
    logo: ImageBitmap | HTMLImageElement | null;
}

function drawMediaSource(
    ctx: CanvasRenderingContext2D,
    media: CanvasImageSource,
    mediaW: number,
    mediaH: number,
    width: number,
    height: number,
    fitMode: 'cover' | 'fit_blur',
    cameraEffect: string,
    progress: number,
): void {
    const cam = computeCameraTransform(cameraEffect, progress, width, height);

    if (fitMode === 'fit_blur') {
        const bgScale = Math.max(width / mediaW, height / mediaH);
        const bgW = mediaW * bgScale;
        const bgH = mediaH * bgScale;
        ctx.save();
        ctx.filter = 'blur(18px) brightness(0.65)';
        ctx.drawImage(media, (width - bgW) / 2, (height - bgH) / 2, bgW, bgH);
        ctx.restore();
    }

    ctx.save();
    ctx.translate(width / 2 + cam.translateX, height / 2 + cam.translateY);
    ctx.scale(cam.scale, cam.scale);

    const scale =
        fitMode === 'cover' ? Math.max(width / mediaW, height / mediaH) : Math.min(width / mediaW, height / mediaH);
    const drawW = mediaW * scale;
    const drawH = mediaH * scale;
    ctx.drawImage(media, -drawW / 2, -drawH / 2, drawW, drawH);
    ctx.restore();
}

export function drawTimelineFrame(
    ctx: CanvasRenderingContext2D,
    timeMs: number,
    clips: TimelineClip[],
    subChunks: SubtitleChunk[],
    media: LoadedMediaMap,
    settings: MergerRenderSettings,
    width: number,
    height: number,
): void {
    ctx.fillStyle = '#020617';
    ctx.fillRect(0, 0, width, height);

    const clip = clips.find((c) => timeMs >= c.startMs && timeMs < c.endMs) ?? clips[clips.length - 1];
    if (!clip) {
        return;
    }

    const progress = (timeMs - clip.startMs) / Math.max(1, clip.durationMs);
    const filterCss = getCanvasFilterCss(settings.colorFilter);

    ctx.save();
    if (filterCss !== 'none') {
        ctx.filter = filterCss;
    }

    const videoEl = media.videos.get(clip.shotId);
    const imgEl = media.images.get(clip.shotId);

    if (videoEl && videoEl.readyState >= 2) {
        drawMediaSource(
            ctx,
            videoEl,
            videoEl.videoWidth || width,
            videoEl.videoHeight || height,
            width,
            height,
            settings.fitMode,
            clip.cameraEffect,
            progress,
        );
    } else if (imgEl) {
        const mw = imgEl instanceof HTMLImageElement ? imgEl.naturalWidth || width : imgEl.width;
        const mh = imgEl instanceof HTMLImageElement ? imgEl.naturalHeight || height : imgEl.height;
        drawMediaSource(ctx, imgEl, mw, mh, width, height, settings.fitMode, clip.cameraEffect, progress);
    } else {
        ctx.fillStyle = '#0f172a';
        ctx.fillRect(0, 0, width, height);
    }

    ctx.restore();

    drawOverlayParticles(ctx, clip.overlayEffect, timeMs / 1000, width, height);

    if (settings.vignette) {
        drawVignette(ctx, width, height);
    }

    if (settings.subtitleEnabled) {
        const activeChunk = subChunks.find((c) => timeMs >= c.startMs && timeMs < c.endMs) ?? null;
        if (activeChunk) {
            const ratio = (timeMs - activeChunk.startMs) / Math.max(1, activeChunk.endMs - activeChunk.startMs);
            drawSubtitle(
                ctx,
                width,
                height,
                activeChunk,
                settings.subtitleStyle ?? DEFAULT_SUBTITLE_STYLE,
                settings.subtitlePosition,
                settings.subtitleSize,
                ratio,
            );
        }
    }

    drawWatermark(
        ctx,
        width,
        height,
        settings.watermarkType,
        settings.watermarkText,
        media.logo,
        settings.watermarkPosition,
        settings.watermarkOpacity,
    );
}
