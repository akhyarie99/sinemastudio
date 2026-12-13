// Bridge script running on Sinema Studio pages to announce extension readiness & forward Flow JSON queue.
(() => {
    document.documentElement.dataset.sinemaFlowExt = '1.2.6';

    window.addEventListener('message', (event) => {
        if (event.source !== window || !event.data || event.data.source !== 'sinema-studio') {
            return;
        }

        if (event.data.type === 'PING_EXTENSION') {
            window.postMessage({ source: 'sinema-flow-companion', type: 'PONG_EXTENSION', version: '1.2.6' }, '*');
            return;
        }

        if (event.data.type === 'FLOW_QUEUE_PACKET' && event.data.packet) {
            chrome.runtime.sendMessage({ type: 'SAVE_FLOW_PACKET', packet: event.data.packet }, (res) => {
                window.postMessage(
                    {
                        source: 'sinema-flow-companion',
                        type: 'PACKET_RECEIVED',
                        ok: Boolean(res && res.ok),
                    },
                    '*',
                );
            });
        }
    });
})();
