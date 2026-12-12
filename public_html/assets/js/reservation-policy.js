(() => {
    'use strict';
    function validate(guests, capacity, products, cart, assignments, perGuestDays = Number.POSITIVE_INFINITY) {
        const identities = new Set();
        const identityDays = new Set();
        const identityDayTotals = {};
        const days = {};
        const actual = {};
        const expected = {};
        let consumed = 0;
        for (const [id, quantity] of Object.entries(cart)) {
            const p = products[id];
            if (p && (p.product_type === 'ticket' || p.requires_visitor)) expected[id] = quantity;
        }
        for (const item of assignments) {
            const product = products[item.product_id];
            if (!product || !expected[item.product_id]) return 'Os ingressos cadastrados não correspondem ao carrinho.';
            actual[item.product_id] = (actual[item.product_id] || 0) + 1;
            const document = String(item.document_number || '').replace(/[^a-z0-9]/gi, '').toUpperCase();
            if (!document) return 'Informe o documento de cada hóspede.';
            const identity = item.document_type + ':' + document;
            identities.add(identity);
            if (identities.size > guests) return 'A reserva permite ' + guests + ' hóspede(s). Vincule os demais ingressos aos hóspedes já cadastrados.';
            const date = new Date(item.entry_date + 'T00:00:00Z');
            if (!Number.isFinite(date.getTime()) || date.toISOString().slice(0, 10) !== item.entry_date) return 'Informe uma data válida em cada ingresso.';
            const duration = Math.max(1, Number(product.duration_days || 1));
            identityDayTotals[identity] = (identityDayTotals[identity] || 0) + duration;
            if (identityDayTotals[identity] > perGuestDays) return 'A soma das diárias dos ingressos deste hóspede ultrapassa o limite individual da reserva.';
            consumed += duration;
            if (consumed > capacity) return 'A soma dos dias dos ingressos ultrapassa o saldo da reserva.';
            for (let offset = 0; offset < duration; offset++) {
                const day = new Date(date.getTime() + offset * 86400000).toISOString().slice(0, 10);
                const key = identity + ':' + day;
                if (identityDays.has(key)) return 'O mesmo hóspede tem ingressos sobrepostos em ' + day.split('-').reverse().join('/') + '. Escolha outra data.';
                identityDays.add(key);
                days[day] = (days[day] || 0) + 1;
                if (days[day] > guests) return 'Há mais ingressos na mesma data do que hóspedes na reserva.';
            }
        }
        if (Object.keys(expected).some(id => expected[id] !== actual[id])) return 'Confira a quantidade de ingressos vinculados aos hóspedes.';
        return null;
    }
    const policy = {validate};
    if (typeof module !== 'undefined' && module.exports) module.exports = policy;
    else window.AQV_RESERVATION_POLICY = policy;
})();
