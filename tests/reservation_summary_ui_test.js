const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

// Run the real wizard against a minimal DOM and synthetic reservation responses.
const source = fs.readFileSync(path.join(__dirname, '../public_html/assets/js/app.js'), 'utf8');
const page = fs.readFileSync(path.join(__dirname, '../public_html/index.php'), 'utf8');
class Element {
    constructor() {
        this.events = {};
        this.value = '';
        this.dataset = {};
        this.attributes = {};
        this.hidden = false;
        this.disabled = false;
        this.children = [];
        this.classList = {add() {}, remove() {}, toggle() {}};
    }
    set textContent(value) { this.text = String(value); }
    get textContent() { return this.text || ''; }
    set innerHTML(value) {
        this.html = String(value);
        this.children = [];
        const tags = this.html.match(/<(?:input|button)\b[^>]*>/g) || [];
        tags.forEach(tag => {
            const child = new Element();
            for (const match of tag.matchAll(/([\w-]+)="([^"]*)"/g)) {
                const [, name, val] = match;
                if (name === 'value') child.value = val;
                else if (name === 'max') child.max = val;
                else if (name === 'aria-pressed') child.attributes[name] = val;
                else if (name.startsWith('data-')) {
                    const key = name.slice(5).replace(/-([a-z])/g, (_, c) => c.toUpperCase());
                    child.dataset[key] = val;
                }
            }
            if (tag.includes('data-ticket-select')) child.dataset.ticketSelect = '';
            child.closest = () => ({classList: this.classList});
            this.children.push(child);
        });
    }
    get innerHTML() { return this.html || ''; }
    addEventListener(name, callback) { this.events[name] = callback; }
    querySelectorAll(selector) {
        if (selector.includes('data-ticket-select'))
            return this.children.filter(x => x.dataset.guestIndex != null && x.dataset.productId != null);
        if (selector.includes('data-addon-product-id')) return this.children.filter(x => x.dataset.addonProductId != null);
        if (selector.includes('data-ticket-qty-action') || selector.includes('data-addon-qty-action'))
            return this.children.filter(x => x.dataset.ticketQtyAction || x.dataset.addonQtyAction);
        return [];
    }
    querySelector(selector) {
        const ticket = selector.match(/data-guest-index="(\d+)".*data-product-id="(\d+)"/);
        if (ticket) return this.children.find(x => x.dataset.guestIndex === ticket[1] && x.dataset.productId === ticket[2]) || null;
        const addon = selector.match(/data-addon-product-id="(\d+)"/);
        if (addon) return this.children.find(x => x.dataset.addonProductId === addon[1]) || null;
        return null;
    }
    closest() { return this; }
    matches() { return false; }
    setAttribute(name, value) { this.attributes[name] = String(value); }
    getAttribute(name) { return this.attributes[name] ?? null; }
}

function start(initial = null, withProducts = false) {
    const elements = new Map();
    const el = id => {
        if (!elements.has(id)) elements.set(id, new Element());
        return elements.get(id);
    };
    let response;
    const products = withProducts ? {
        1: {product_type:'ticket', requires_visitor:true, duration_days:1, price:129.90, name:'Ingresso 1 dia'},
        2: {product_type:'ticket', requires_visitor:true, duration_days:2, price:219.90, name:'Ingresso 2 dias'},
        3: {product_type:'addon', requires_visitor:false, duration_days:1, price:35, name:'Locker'},
        4: {product_type:'ticket', requires_visitor:false, duration_days:1, price:10, name:'Especial'},
        5: {product_type:'ticket', requires_visitor:true, duration_days:3, price:214.90, name:'Ingresso 3 dias'}
    } : {};
    const document = {
        getElementById: el,
        querySelectorAll: selector => selector === '#guest-ticket-allocations [data-ticket-select]'
            || selector === '#guest-ticket-allocations [data-addon-product-id]'
            || selector === '[data-ticket-qty-action], [data-addon-qty-action]'
            ? el('guest-ticket-allocations').querySelectorAll(selector) : [],
        querySelector: () => null,
        addEventListener() {}, body: new Element()
    };
    const context = {
        console, document,
        window: {
            AQV_RESERVATION: initial, AQV_PRODUCTS: products,
            addEventListener() {}, setTimeout() {}, matchMedia: () => ({matches: false})
        },
        fetch: async () => ({ok: true, json: async () => ({ok: true, reservation: response})})
    };
    vm.runInNewContext(source, context);
    const allocation = el('guest-ticket-allocations');
    const ticketCards = () => allocation.querySelectorAll('[data-ticket-select]');
    const findCard = (guest, id) => ticketCards().find(x => x.dataset.guestIndex === String(guest) && x.dataset.productId === String(id));
    const select = (guest, id) => {
        const card = findCard(guest, id);
        assert.ok(card, `missing guest ${guest}, product ${id}`);
        assert.equal(card.disabled, false, 'unavailable options are disabled');
        allocation.events.click({target: card});
    };
    return {el, allocation, findCard, ticketCards, select, async lookup(data) {
        response = data;
        el('reservation-code').value = data.reservation_code;
        await el('reservation-search-button').events.click();
        assert.equal(el('aqv-modal-title').textContent, 'Reserva encontrada');
    }};
}

function check(ui, nights, capacity, guests) {
    assert.equal(ui.el('reservation-result-nights').textContent, String(nights));
    assert.ok(ui.el('reservation-result-allowance').textContent.includes(String(capacity)));
    assert.equal(ui.el('reservation-result').hidden, false);
    const summaries = ui.el('reservation-guest-summaries').innerHTML;
    assert.equal(summaries, '', 'guest totals should not appear beside the reservation lookup');
    assert.ok(ui.el('guest-ticket-allocations').innerHTML.includes('Escolha os ingressos desta pessoa'));
}

(async () => {
    const future = {reservation_code:'RES-TEST', guest_count:3, nights:3, days_remaining:3,
        ticket_capacity:9, available_ticket_days:9, reservation_state:'future'};
    const ui = start();
    await ui.lookup(future);
    check(ui, 3, 9, 3);

    const cart = start(future, true);
    // A guest may have only one selected option; selecting another replaces it.
    cart.select(0, 2);
    cart.select(0, 1);
    cart.select(1, 2);
    cart.select(2, 1);
    assert.equal(cart.findCard(0, 2).getAttribute('aria-pressed'), 'false');
    assert.equal(cart.findCard(0, 1).getAttribute('aria-pressed'), 'true');
    assert.equal(cart.ticketCards().filter(x => x.getAttribute('aria-pressed') === 'true').length, 3);
    assert.equal(cart.el('reservation-cart-budget').textContent.includes('5 de 9'), true);
    assert.equal(cart.el('reservation-guest-summaries').innerHTML, '', 'summary is deferred until the purchase review');
    assert.equal(cart.findCard(0, 2).getAttribute('aria-pressed'), 'true');
    assert.equal(cart.allocation.innerHTML.includes('data-ticket-qty-action'), false);

    const twoNight = {...future, reservation_code:'RES-TWO', guest_count:2, nights:2,
        days_remaining:2, ticket_capacity:4, available_ticket_days:4};
    await cart.lookup(twoNight);
    cart.select(0, 2);
    assert.equal(cart.findCard(0, 1).getAttribute('aria-disabled'), 'false', 'a new selection replaces the current one');
    cart.select(0, 1);
    assert.equal(cart.findCard(0, 2).getAttribute('aria-pressed'), 'false');
    cart.select(0, 2);
    cart.select(1, 2);
    assert.equal(cart.el('reservation-cart-budget').textContent.includes('4 de 4'), true);
    assert.equal(cart.findCard(0, 5).getAttribute('aria-disabled'), 'true');
    cart.select(0, 5);
    assert.ok(cart.el('aqv-modal-body').innerHTML.includes('Reserva com período menor do que o ingresso.'));

    const oneGuest = {...twoNight, reservation_code:'RES-ONE', guest_count:1, ticket_capacity:2, available_ticket_days:2};
    await cart.lookup(oneGuest);
    cart.select(0, 2);
    assert.equal(cart.findCard(0, 2).getAttribute('aria-pressed'), 'true');
    assert.equal(cart.el('reservation-guest-summaries').innerHTML, '');
    const stepFour = page.indexOf('<section class="wizard-stage" data-step="4">');
    assert.ok(stepFour >= 0 && page.indexOf('id="reservation-guest-summaries"') > stepFour,
        'guest summary belongs to the purchase review step');
    console.log('PASS: reservation summary and individual guest ticket allocations.');
})().catch(error => { console.error(error); process.exitCode = 1; });
