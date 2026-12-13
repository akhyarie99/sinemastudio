export type PodcastSpeakerRole = 'host' | 'guest';

export type PodcastVisualMode = '2d_avatar' | 'storyboard';

export type PodcastCameraAngle =
    | 'wide_two_shot'
    | 'mcu_host'
    | 'mcu_guest'
    | 'ots_host'
    | 'ots_guest'
    | 'broll_cinematic';

export type PodcastBackdropTheme = 'warm_studio' | 'dark_neon' | 'islamic_majlis' | 'cozy_cafe' | 'news_desk';

export type PodcastAvatarId =
    | 'pria_kasual'
    | 'pria_peci'
    | 'wanita_hijab'
    | 'wanita_kasual'
    | 'chibi_host'
    | 'robot_ai';

export type PodcastStyleId = 'ngobrol_santai' | 'tanya_jawab' | 'debat_seru' | 'kajian_islami' | 'storytelling_duo';

export interface PodcastTurn {
    speaker: PodcastSpeakerRole;
    emotion: string;
    camera_angle?: PodcastCameraAngle;
    image_prompt?: string;
    flow_prompt?: string;
    image_asset_uuid?: string | null;
    video_asset_uuid?: string | null;
    image_url?: string | null;
    video_url?: string | null;
    text: string;
    start_ms: number;
    end_ms: number;
}

export interface PodcastState {
    visual_mode?: PodcastVisualMode;
    podcast_style: PodcastStyleId;
    backdrop_theme: PodcastBackdropTheme;
    host_name: string;
    guest_name: string;
    host_dna?: string;
    guest_dna?: string;
    studio_dna?: string;
    host_ref_asset_uuid?: string | null;
    guest_ref_asset_uuid?: string | null;
    studio_ref_asset_uuid?: string | null;
    host_ref_url?: string | null;
    guest_ref_url?: string | null;
    studio_ref_url?: string | null;
    host_voice_id: number;
    guest_voice_id: number;
    host_avatar: PodcastAvatarId;
    guest_avatar: PodcastAvatarId;
    host_color: string;
    guest_color: string;
    show_subtitle: boolean;
    subtitle_box: boolean;
    show_speaker_badge: boolean;
    tone: string;
    turns: PodcastTurn[];
}

export interface PodcastThemeSpec {
    id: PodcastBackdropTheme;
    label: string;
    bgTop: string;
    bgBottom: string;
    accent: string;
    deskTop: string;
    deskFront: string;
}

export const PODCAST_CAMERA_ANGLES: Array<{ id: PodcastCameraAngle; label: string }> = [
    { id: 'wide_two_shot', label: 'Wide Two-Shot (Berdua)' },
    { id: 'mcu_host', label: 'Close-Up Host' },
    { id: 'mcu_guest', label: 'Close-Up Tamu' },
    { id: 'ots_host', label: 'Over-Shoulder ke Host' },
    { id: 'ots_guest', label: 'Over-Shoulder ke Tamu' },
    { id: 'broll_cinematic', label: 'B-Roll / Ilustrasi Sinematik' },
];

export const PODCAST_THEMES: PodcastThemeSpec[] = [
    {
        id: 'warm_studio',
        label: 'Warm Studio (Kayu & Lampu Hangat)',
        bgTop: '#1E1B2E',
        bgBottom: '#2B1F2E',
        accent: '#F59E0B',
        deskTop: '#5C3A21',
        deskFront: '#3B2314',
    },
    {
        id: 'dark_neon',
        label: 'Dark Neon Studio',
        bgTop: '#0B1026',
        bgBottom: '#1B1136',
        accent: '#22D3EE',
        deskTop: '#1E293B',
        deskFront: '#0F172A',
    },
    {
        id: 'islamic_majlis',
        label: 'Majlis & Kajian Islami',
        bgTop: '#0B2420',
        bgBottom: '#13312A',
        accent: '#FBBF24',
        deskTop: '#4A3420',
        deskFront: '#2E1F12',
    },
    {
        id: 'cozy_cafe',
        label: 'Kafe Santai',
        bgTop: '#261C16',
        bgBottom: '#3A2A20',
        accent: '#FB923C',
        deskTop: '#6D4C3D',
        deskFront: '#463026',
    },
    {
        id: 'news_desk',
        label: 'Broadcast / Newsroom Desk',
        bgTop: '#0F172A',
        bgBottom: '#1E3A5F',
        accent: '#38BDF8',
        deskTop: '#334155',
        deskFront: '#1E293B',
    },
];

export const PODCAST_AVATARS: Array<{ id: PodcastAvatarId; label: string }> = [
    { id: 'pria_kasual', label: 'Pria Kasual (Headphone)' },
    { id: 'pria_peci', label: 'Pria Peci / Koko' },
    { id: 'wanita_hijab', label: 'Wanita Hijab Pastel' },
    { id: 'wanita_kasual', label: 'Wanita Modern (Headphone)' },
    { id: 'chibi_host', label: 'Chibi Ekspresif' },
    { id: 'robot_ai', label: 'Maskot Robot AI' },
];
