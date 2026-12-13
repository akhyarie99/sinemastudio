export interface SubtitleChunk {
    text: string;
    lines: string[];
    startMs: number;
    endMs: number;
}

export interface SubtitleCanvasStyle {
    font: string;
    weight: string;
    fill: string;
    stroke?: string | null;
    box?: {
        color: string;
        border?: string;
        accentLeft?: string;
        radius: number;
        padding: number;
    } | null;
    shadow?: string | null;
    uppercase?: boolean;
    highlightWord?: string | null;
}

export const DEFAULT_SUBTITLE_STYLE: SubtitleCanvasStyle = {
    font: 'Plus Jakarta Sans',
    weight: '800',
    fill: '#FFFFFF',
    stroke: '#0F172A',
    highlightWord: '#FACC15',
    box: null,
    shadow: 'rgba(0,0,0,0.92)',
};

function splitMixedScriptLine(line: string): string[] {
    const hasArabic = /[\u0600-\u06FF]/.test(line);
    const hasLatin = /[A-Za-z\u00C0-\u024F]/.test(line);
    if (!hasArabic || !hasLatin) {
        return [line];
    }

    const parts = line
        .split(/((?:[«"(]\s*)?[\u0600-\u06FF](?:[\u0600-\u06FF\u064B-\u065F\u0670،؛؟ـ]+|\s+(?=[\u0600-\u06FF]))*(?:\s*[.!؟،؛»")]+)?)/)
        .map((p) => p.trim())
        .filter(Boolean);

    return parts.length > 0 ? parts : [line];
}

export function splitIntoSubtitleChunks(
    narration: string,
    totalDurationMs: number,
    startOffsetMs = 0,
    maxCharsPerLine = 42,
    maxLines = 2,
): SubtitleChunk[] {
    const rawLines = narration
        .replace(/\r\n?/g, '\n')
        .split(/\n+/)
        .map((l) => l.replace(/\s+/g, ' ').trim())
        .filter(Boolean);

    if (rawLines.length === 0 || totalDurationMs <= 0) {
        return [];
    }

    const sentences: string[] = [];
    for (const rawLine of rawLines) {
        for (const segment of splitMixedScriptLine(rawLine)) {
            const subSentences = segment
                .split(/(?<=[.!?…])\s+/)
                .map((s) => s.trim())
                .filter(Boolean);
            sentences.push(...subSentences);
        }
    }

    const rawChunks: string[][] = [];
    const maxChunkChars = maxCharsPerLine * maxLines;

    for (const sentence of sentences) {
        if (sentence.length <= maxChunkChars) {
            rawChunks.push(wrapLines(sentence, maxCharsPerLine, maxLines));
            continue;
        }

        const words = sentence.split(' ');
        let bucket = '';
        for (const word of words) {
            const candidate = bucket ? `${bucket} ${word}` : word;
            if (candidate.length > maxChunkChars && bucket) {
                rawChunks.push(wrapLines(bucket, maxCharsPerLine, maxLines));
                bucket = word;
            } else {
                bucket = candidate;
            }
        }
        if (bucket) {
            rawChunks.push(wrapLines(bucket, maxCharsPerLine, maxLines));
        }
    }

    const chunkEffort = (text: string): number => {
        const commas = (text.match(/[,;:]/g) ?? []).length;
        const ends = (text.match(/[.!?…]/g) ?? []).length;
        return Math.max(1, text.length + commas * 5 + ends * 12);
    };

    const totalEffort = rawChunks.reduce((acc, lines) => acc + chunkEffort(lines.join(' ')), 0) || 1;
    let cursor = startOffsetMs;

    return rawChunks.map((lines, index) => {
        const joined = lines.join(' ');
        const isLast = index === rawChunks.length - 1;
        const effort = chunkEffort(joined);
        const dur = isLast
            ? Math.max(250, startOffsetMs + totalDurationMs - cursor)
            : Math.max(280, Math.round((totalDurationMs * effort) / totalEffort));

        const chunk: SubtitleChunk = {
            text: joined,
            lines,
            startMs: cursor,
            endMs: cursor + dur,
        };
        cursor += dur;
        return chunk;
    });
}

function wrapLines(text: string, maxCharsPerLine: number, maxLines: number): string[] {
    const words = text.split(' ');
    const lines: string[] = [];
    let current = '';

    for (const word of words) {
        const next = current ? `${current} ${word}` : word;
        if (next.length > maxCharsPerLine && current) {
            lines.push(current);
            current = word;
            if (lines.length === maxLines - 1) {
                continue;
            }
        } else {
            current = next;
        }
    }

    if (current) {
        lines.push(current);
    }

    return lines.slice(0, maxLines);
}

export function drawSubtitle(
    ctx: CanvasRenderingContext2D,
    width: number,
    height: number,
    chunk: SubtitleChunk | null,
    style: SubtitleCanvasStyle,
    position: 'bottom' | 'center' | 'top' = 'bottom',
    size: 'small' | 'medium' | 'large' = 'medium',
    progressRatio = 0,
): void {
    if (!chunk || chunk.lines.length === 0) {
        return;
    }

    const scaleBase = Math.min(width, height) / 720;
    const sizeMultiplier = size === 'small' ? 0.85 : size === 'large' ? 1.25 : 1.0;
    const fontSize = Math.round(28 * scaleBase * sizeMultiplier);
    const lineHeight = Math.round(fontSize * 1.32);

    const lines = style.uppercase ? chunk.lines.map((l) => l.toUpperCase()) : chunk.lines;

    ctx.save();
    ctx.font = `${style.weight} ${fontSize}px ${style.font}, system-ui, sans-serif`;
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';

    const maxLineWidth = Math.max(...lines.map((l) => ctx.measureText(l).width));
    const pad = style.box ? Math.round(style.box.padding * scaleBase) : 8;
    const boxWidth = maxLineWidth + pad * 2.4;
    const boxHeight = lines.length * lineHeight + pad * 1.4;

    const centerX = width / 2;
    let centerY = height - height * 0.14;
    if (position === 'top') {
        centerY = height * 0.14;
    } else if (position === 'center') {
        centerY = height * 0.5;
    }

    if (style.box) {
        const bx = centerX - boxWidth / 2;
        const by = centerY - boxHeight / 2;
        const r = Math.min(style.box.radius, boxHeight / 2);

        ctx.beginPath();
        ctx.roundRect(bx, by, boxWidth, boxHeight, r);
        ctx.fillStyle = style.box.color;
        ctx.fill();

        if (style.box.border) {
            ctx.strokeStyle = style.box.border;
            ctx.lineWidth = Math.max(1.5, 2 * scaleBase);
            ctx.stroke();
        }

        if (style.box.accentLeft) {
            ctx.fillStyle = style.box.accentLeft;
            ctx.fillRect(bx, by + 2, 5 * scaleBase, boxHeight - 4);
        }
    }

    if (style.shadow) {
        ctx.shadowColor = style.shadow;
        ctx.shadowBlur = 8 * scaleBase;
        ctx.shadowOffsetY = 2 * scaleBase;
    }

    const startY = centerY - ((lines.length - 1) * lineHeight) / 2;
    const allWords = lines.join(' ').split(' ');
    const activeWordIndex = style.highlightWord
        ? Math.min(allWords.length - 1, Math.floor(progressRatio * allWords.length))
        : -1;

    let wordOffset = 0;
    lines.forEach((line, idx) => {
        const y = startY + idx * lineHeight;
        const lineWords = line.split(' ');
        const isRtl = /[\u0600-\u06FF]/.test(line);
        if ('direction' in ctx) {
            ctx.direction = isRtl ? 'rtl' : 'ltr';
        }

        if (style.highlightWord && activeWordIndex >= wordOffset && activeWordIndex < wordOffset + lineWords.length) {
            const totalW = ctx.measureText(line).width;
            let xCursor = isRtl ? centerX + totalW / 2 : centerX - totalW / 2;
            ctx.textAlign = isRtl ? 'right' : 'left';

            lineWords.forEach((word, wIdx) => {
                const text = wIdx < lineWords.length - 1 ? `${word} ` : word;
                const isActive = wordOffset + wIdx === activeWordIndex;
                ctx.fillStyle = isActive && style.highlightWord ? style.highlightWord : style.fill;
                if (style.stroke) {
                    ctx.strokeStyle = style.stroke;
                    ctx.lineWidth = Math.max(3, fontSize * 0.16);
                    ctx.lineJoin = 'round';
                    ctx.strokeText(text, xCursor, y);
                }
                ctx.fillText(text, xCursor, y);
                const adv = ctx.measureText(text).width;
                xCursor += isRtl ? -adv : adv;
            });
            ctx.textAlign = 'center';
        } else {
            if (style.stroke) {
                ctx.strokeStyle = style.stroke;
                ctx.lineWidth = Math.max(3, fontSize * 0.16);
                ctx.lineJoin = 'round';
                ctx.strokeText(line, centerX, y);
            }
            ctx.fillStyle = style.fill;
            ctx.fillText(line, centerX, y);
        }

        wordOffset += lineWords.length;
    });

    ctx.restore();
}
