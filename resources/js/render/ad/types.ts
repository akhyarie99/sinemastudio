export type AdCategory = 'unboxing' | 'fashion' | 'food' | 'app' | 'catalog';

export type AdLayout =
    | 'logo_intro'
    | 'app_phone_mockup'
    | 'product_hero'
    | 'detail_callout'
    | 'unboxing_reveal'
    | 'multi_product_showcase'
    | 'testimonial_badge'
    | 'tagline_endcard';

export type AdSfxKind = 'none' | 'tap' | 'type' | 'whoosh' | 'radar' | 'chime' | 'bass_drop';

export type AdLineMode = 'circle_logo' | 'draw_route' | 'spotlight_ring' | 'pointer' | 'underline';

export type AdMusicMood = 'tech_pluck' | 'fashion_piano' | 'food_groove' | 'unboxing_pulse' | 'none';

export interface AdSecondaryMedia {
    uuid: string;
    url: string;
    is_video: boolean;
}

export interface AdBeat {
    id: string;
    start_sec: number;
    end_sec: number;
    layout: AdLayout;
    callout_title: string;
    callout_subtitle: string;
    price_badge: string;
    old_price: string;
    action_label: string;
    tap_x: number;
    tap_y: number;
    zoom_scale: number;
    sfx: AdSfxKind;
    accent_line_mode: AdLineMode;
    image_prompt: string;
    media_asset_uuid: string | null;
    media_is_video: boolean;
    media_url?: string | null;
    secondary_media_uuids: string[];
    secondary_media_urls?: AdSecondaryMedia[];
}

export interface AdState {
    category: AdCategory;
    brand_name: string;
    tagline: string;
    cta_text: string;
    product_brief: string;
    stage_bg: string;
    accent_color: string;
    text_color: string;
    logo_asset_uuid: string | null;
    logo_url?: string | null;
    duration_sec: number;
    bpm: number;
    music_mood: AdMusicMood;
    sfx_enabled: boolean;
    motion_blur: boolean;
    beats: AdBeat[];
}

export interface AdMediaCache {
    logo: HTMLImageElement | null;
    images: Map<string, HTMLImageElement>;
    videos: Map<string, HTMLVideoElement>;
}
