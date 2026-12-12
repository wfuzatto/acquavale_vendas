(() => {
    'use strict';
    const config = window.AQV_DELIVERY;
    if (!config) return;
    const cards = [...document.querySelectorAll('[data-delivery-ticket]')];
    const summary = document.getElementById('delivery-summary');
    const title = document.getElementById('delivery-title');
    const print = document.getElementById('delivery-print');
    const started = Date.now();
    let snapshot = null;
    let checkedAt = 0;
    let timer;
    let running = false;

    function clear(card, message) {
        card.classList.remove('access-ready');
        card.querySelector('[data-delivery-qr]').hidden = true;
        card.querySelector('[data-delivery-qr]').replaceChildren();
        delete card.dataset.renderedQr;
        card.querySelector('[data-delivery-state]').textContent = 'Em preparação';
        card.querySelector('[data-delivery-message]').textContent = message;
    }

    function render(data) {
        let ready = 0;
        for (const card of cards) {
            const ticket = data?.tickets?.find(t => t.ticket_code === card.dataset.deliveryTicket);
            const qr = data?.paid && ticket?.ready ? ticket.qr : null;
            const expires = Date.parse(qr?.valid_until || '');
            if (!qr || !Number.isFinite(expires) || expires <= Date.now() || Date.now() - checkedAt > 30000) {
                clear(card, data ? 'Aguardando a liberação do acesso. Não é necessário comprar novamente.' : 'Consultando a liberação do ingresso…');
                continue;
            }
            const box = card.querySelector('[data-delivery-qr]');
            const key = JSON.stringify(qr);
            if (card.dataset.renderedQr !== key) {
                box.replaceChildren();
                try {
                    if (qr.format === 'png_base64' || qr.format === 'jpeg_base64') {
                        const img = document.createElement('img');
                        img.alt = 'QR Code de acesso confirmado';
                        img.src = 'data:image/' + (qr.format === 'png_base64' ? 'png' : 'jpeg') + ';base64,' + qr.value;
                        img.addEventListener('error', () => {
                            clear(card, 'Não foi possível carregar o QR. Tentaremos novamente.');
                            print.disabled = true;
                        });
                        img.addEventListener('load', () => render(snapshot));
                        box.append(img);
                    } else if (qr.format === 'payload' && typeof window.QRCode === 'function') {
                        new window.QRCode(box, {text: qr.value, width: 190, height: 190, correctLevel: window.QRCode.CorrectLevel.M});
                    } else {
                        throw new Error('QR renderer unavailable');
                    }
                    card.dataset.renderedQr = key;
                } catch (_) {
                    clear(card, 'Não foi possível exibir o QR. Atualize a página ou aguarde uma nova tentativa.');
                    continue;
                }
            }
            const image = box.querySelector('img');
            if (image && (!image.complete || !image.naturalWidth)) {
                box.hidden = true;
                card.classList.remove('access-ready');
                card.querySelector('[data-delivery-message]').textContent = 'Carregando QR confirmado…';
                continue;
            }
            box.hidden = false;
            card.classList.add('access-ready');
            card.querySelector('[data-delivery-state]').textContent = 'QR liberado';
            card.querySelector('[data-delivery-message]').textContent = 'Use este QR somente no período de validade do ingresso.';
            ready++;
        }
        print.disabled = ready === 0;
        title.textContent = ready === cards.length && ready > 0 ? 'QR Codes liberados' : 'Preparando seus ingressos';
        summary.textContent = ready === cards.length && ready > 0
            ? 'Acesso confirmado. Seus QR Codes estão disponíveis abaixo.'
            : `${ready} de ${cards.length} ingresso(s) liberado(s). ` + (Date.now() - started > 60000
                ? 'A liberação está demorando mais que o esperado. Você pode voltar a este link; não é necessário comprar novamente.'
                : 'Aguardando a confirmação do acesso. Esta página atualiza automaticamente.');
    }

    async function poll() {
        if (running) return;
        clearTimeout(timer);
        running = true;
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 10000);
        try {
            const response = await fetch(config.endpoint, {
                method: 'POST', cache: 'no-store', credentials: 'same-origin', signal: controller.signal,
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({order_code: config.order_code, _csrf: config.csrf})
            });
            const data = await response.json();
            if (!response.ok || !data.ok || data.order_code !== config.order_code || !Array.isArray(data.tickets)) throw new Error('Unavailable');
            checkedAt = Date.now();
            snapshot = data;
            render(data);
        } catch (_) {
            snapshot = null;
            render(null);
            summary.textContent = 'Não foi possível confirmar o acesso agora. Tentaremos novamente; mantenha o link deste pedido.';
        } finally {
            clearTimeout(timeout);
            running = false;
            timer = setTimeout(poll, snapshot?.ready || Date.now() - started > 60000 ? 10000 : 3000);
        }
    }

    print.addEventListener('click', () => { render(snapshot); if (!print.disabled) window.print(); });
    window.addEventListener('beforeprint', () => render(snapshot));
    // Expired or stale credentials disappear even if requests stop or the tab sleeps.
    setInterval(() => { if (snapshot) render(snapshot); }, 1000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) { render(snapshot); poll(); } });
    checkedAt = Date.now();
    snapshot = config.initial;
    render(snapshot);
    poll();
})();
