import { safeFilename } from '@/lib/download';

export function isFlowExtensionDetected(): boolean {
    if (typeof document === 'undefined') {
        return false;
    }
    return Boolean(document.documentElement?.dataset?.sinemaFlowExt);
}

export function sendPacketToFlowExtension(packet: Record<string, unknown>): boolean {
    if (typeof window === 'undefined') {
        return false;
    }
    window.postMessage({ source: 'sinema-studio', type: 'FLOW_QUEUE_PACKET', packet }, '*');
    return isFlowExtensionDetected();
}

export function downloadFlowPacketFile(packet: Record<string, unknown>, baseName: string): void {
    const blob = new Blob([JSON.stringify(packet, null, 2)], { type: 'application/json' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `${safeFilename(baseName, 'flow_packet')}_flow.json`;
    a.click();
    setTimeout(() => URL.revokeObjectURL(url), 5000);
}
