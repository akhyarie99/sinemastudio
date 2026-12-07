export type ApiKeyProviderName = 'gemini' | 'cloudflare';

export interface AuthUser {
    uuid: string;
    name: string;
    email: string;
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

export interface CatalogResponse {
    niches: NicheItem[];
    motion_styles: MotionStyleItem[];
    voices: VoiceItem[];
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
    };
}
