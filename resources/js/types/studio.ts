export type ApiKeyProviderName = 'gemini' | 'cloudflare';

export interface AuthUser {
    uuid: string;
    name: string;
    email: string;
    phone_wa?: string | null;
    avatar_url: string | null;
    role: 'user' | 'admin';
    credit_balance: number;
    locale: 'id' | 'en';
    key_counts: {
        gemini: number;
        cloudflare: number;
        max: number;
    };
    project_count: number;
    storage_info?: {
        used_mb: number;
        max_gb: number;
        pct: number;
        drive_connected: boolean;
        drive_email: string | null;
        retention_days: number;
        drive_oauth_ready: boolean;
    };
    preferences: {
        dismissed_announcement_version: number;
        hide_quickguide: boolean;
    };
}

export interface ApiKeyItem {
    id: number;
    provider: ApiKeyProviderName;
    slot: number;
    label: string | null;
    secret_hint: string;
    status: 'valid' | 'invalid' | 'cooldown' | 'disabled';
    cooldown_until: string | null;
    fail_count: number;
    last_used_at: string | null;
    last_error: string | null;
}

export interface CreditLedgerItem {
    id: number;
    delta: number;
    balance_after: number;
    reason: string;
    ref_type: string | null;
    ref_id: number | null;
    note: string | null;
    created_at: string;
}

export interface NicheItem {
    id: number;
    slug: string;
    name: string;
    description: string;
    icon: string;
    badge: string | null;
    example_topics: string[];
}

export interface MotionStyleItem {
    id: number;
    slug: string;
    name: string;
    tagline: string;
    description: string;
    renderer: string;
}

export interface CreditPackageItem {
    id: number;
    slug: string;
    name: string;
    credits: number;
    price_idr: number;
    badge: string | null;
    perks: string[];
}

export interface FaqItem {
    id: number;
    topic: string;
    question: string;
    answer_md: string;
}

export interface AnnouncementItem {
    version: number;
    title: string;
    body_md: string;
    cta: { label?: string; action?: string } | null;
    published_at: string | null;
}

export interface QuotaGuideRow {
    tier: string;
    estimate: string;
    recommendation: string;
}

export interface VoiceItem {
    id: number;
    slug: string;
    display_name: string;
    persona: string;
    category: string;
    gender: 'male' | 'female';
    provider_voice: string;
    style_prompt: string;
}

export interface VisualStyleItem {
    id: number;
    slug: string;
    name: string;
    icon: string | null;
    description: string;
    prompt_suffix: string;
    thumbnail_suffix: string;
}

export interface LanguageItem {
    id: number;
    code: string;
    name: string;
    native_name: string;
    tts_lang_code: string;
}

export interface AiModelItem {
    id: number;
    slug: string;
    kind: 'text' | 'tts' | 'image' | 'video';
    provider: string;
    provider_model: string;
    label: string;
    note: string | null;
    credit_cost: number;
    duration_sec: number | null;
    is_default: boolean;
}

export interface AngleItem {
    title: string;
    perspective: string;
    hook: string;
}

export interface ShotItem {
    id: number;
    position: number;
    title: string;
    image_prompt: string;
    image_prompt_en: string | null;
    video_prompt: string | null;
    image_status: string;
    video_status: string;
    camera_effect: string;
    overlay_effect: string;
    image_url: string | null;
    video_url: string | null;
    last_error: string | null;
}

export interface SceneItem {
    id: number;
    position: number;
    title: string;
    narration: string;
    emotion_note: string | null;
    voice_status: string;
    voice_duration_ms: number | null;
    voice_url: string | null;
    last_error: string | null;
    shots: ShotItem[];
}

export interface BatchItem {
    uuid: string;
    status: 'queued' | 'running' | 'paused' | 'done' | 'cancelled';
    gap_seconds: number;
    total: number;
    done: number;
    failed: number;
}

export interface SubtitleStyleItem {
    id: number;
    slug: string;
    name: string;
    badge: string | null;
    description: string;
    canvas: {
        font: string;
        weight: string;
        fill: string;
        stroke?: string | null;
        box?: { color: string; border?: string; accentLeft?: string; radius: number; padding: number } | null;
        shadow?: string | null;
        uppercase?: boolean;
        highlightWord?: string | null;
    };
}

export interface CatalogOptionItem {
    id: number;
    slug: string;
    name: string;
}

export interface BgmTrackItem {
    id: number;
    slug: string;
    name: string;
    mood: string;
    niche_slugs: string[];
    file_path: string;
    duration_sec: number;
}

export interface TopupOrderItem {
    uuid: string;
    credits: number;
    amount_idr: number;
    status: string;
    gateway?: string;
    gateway_ref?: string | null;
    payment_method?: string | null;
    payment_url: string | null;
    note?: string | null;
    created_at: string;
    package?: { name: string };
}

export interface CatalogResponse {
    niches: NicheItem[];
    motion_styles: MotionStyleItem[];
    visual_styles: VisualStyleItem[];
    voices: VoiceItem[];
    subtitle_styles: SubtitleStyleItem[];
    camera_effects: CatalogOptionItem[];
    overlay_effects: CatalogOptionItem[];
    color_filters: CatalogOptionItem[];
    bgm_tracks: BgmTrackItem[];
    languages: LanguageItem[];
    ai_models: AiModelItem[];
    credit_packages: CreditPackageItem[];
    faqs: FaqItem[];
    announcements: AnnouncementItem[];
    site_settings: {
        support_whatsapp_url?: { url?: string; label?: string } | null;
        tutorial_url?: { url?: string; video_url?: string } | null;
        api_quota_guide?: {
            gemini?: QuotaGuideRow[];
            cloudflare?: QuotaGuideRow[];
        } | null;
        custom_topup_rate_idr?: number;
    };
}
