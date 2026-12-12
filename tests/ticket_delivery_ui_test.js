// Runs the actual delivery script with a small DOM and controlled responses.
// No browser, network, credentials or production orders are used.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(require('node:path').join(__dirname, '../public_html/assets/js/ticket-delivery.js'), 'utf8');

class Element {
    constructor() {
        this.dataset = {}; this.children = []; this.hidden = false; this.disabled = false;
        this.textContent = ''; this.events = {};
        this.classes = new Set();
        this.classList = {add: c => this.classes.add(c), remove: c => this.classes.delete(c)};
    }
    querySelector(selector) { return this.parts?.[selector] || (selector === 'img' ? this.children.find(c => c.tag === 'img') : null); }
    replaceChildren() { this.children = []; }
    append(child) { this.children.push(child); }
    addEventListener(name, fn) { this.events[name] = fn; }
}

(async () => {
    let clock = Date.parse('2030-10-25T12:00:00-03:00');
    class TestDate extends Date { static now() { return clock; } }
    const cards = ['AQV-ONE', 'AQV-TWO'].map(code => {
        const card = new Element();
        card.dataset.deliveryTicket = code;
        card.parts = Object.fromEntries(['qr','state','message'].map(key => ['[data-delivery-' + key + ']', new Element()]));
        return card;
    });
    const elements = Object.fromEntries(['delivery-summary','delivery-title','delivery-print'].map(id => [id, new Element()]));
    const pending = {ok: true, order_code: 'PED-TEST', paid: true, ready: false,
        tickets: cards.map(c => ({ticket_code: c.dataset.deliveryTicket, ready: false, qr: null}))};
    let response = pending;
    let failNetwork = false;
    const encoded = [];
    const events = {};
    const intervals = [];
    let prints = 0;
    const context = {
        Date: TestDate, AbortController, console,
        setTimeout: () => 1, clearTimeout: () => {}, setInterval: fn => intervals.push(fn),
        fetch: async () => { if (failNetwork) throw new Error('offline'); return {ok:true,json:async () => response}; },
        document: {
            hidden: false, querySelectorAll: () => cards, getElementById: id => elements[id],
            addEventListener: (name, fn) => events[name] = fn,
            createElement: tag => { const el = new Element(); el.tag = tag; return el; }
        },
        window: {
            AQV_DELIVERY: {initial: pending, order_code:'PED-TEST', csrf:'test', endpoint:'/fixture'},
            QRCode: Object.assign(function(box, opts) { encoded.push(opts.text); }, {CorrectLevel:{M:0}}),
            print: () => prints++, addEventListener: (name, fn) => events[name] = fn
        }
    };
    const settle = () => new Promise(resolve => setImmediate(resolve));
    const refresh = async () => { events.visibilitychange(); await settle(); };
    vm.runInNewContext(source, context);
    await settle();
    assert.equal(encoded.length, 0, 'payment alone must not encode internal ticket codes');
    assert.equal(elements['delivery-print'].disabled, true);
    const qr = {format:'payload',value:'HIK-REAL-DATA',valid_from:'2030-10-25T00:00:00-03:00',valid_until:'2030-10-26T00:00:00-03:00'};
    response = {...pending, tickets:[{ticket_code:'AQV-ONE',ready:true,qr},pending.tickets[1]]};
    await refresh();
    assert.deepEqual(encoded, ['HIK-REAL-DATA']);
    assert.equal(cards[0].querySelector('[data-delivery-qr]').hidden, false);
    assert.equal(cards[1].querySelector('[data-delivery-qr]').hidden, true);
    elements['delivery-print'].events.click();
    assert.equal(prints, 1, 'partial delivery can print only released tickets');
    failNetwork = true;
    await refresh();
    assert.equal(cards[0].querySelector('[data-delivery-qr]').hidden, true, 'network failure hides credential');
    assert.equal(elements['delivery-print'].disabled, true);
    failNetwork = false;
    await refresh();
    clock = Date.parse(qr.valid_until);
    intervals.forEach(fn => fn());
    assert.equal(cards[0].querySelector('[data-delivery-qr]').hidden, true, 'expires without network request');
    elements['delivery-print'].events.click();
    assert.equal(prints, 1, 'expired QR cannot be printed by app');
    clock = Date.parse('2030-10-25T12:00:00-03:00');
    response = {...pending, tickets:[{ticket_code:'AQV-ONE',ready:true,qr:{...qr,format:'png_base64',value:'TEST_IMAGE'}},pending.tickets[1]]};
    await refresh();
    const img = cards[0].querySelector('[data-delivery-qr]').querySelector('img');
    assert.equal(img.src, 'data:image/png;base64,TEST_IMAGE', 'base64 is used as image, not encoded as QR text');
    assert.equal(cards[0].querySelector('[data-delivery-qr]').hidden, true, 'wait for image load');
    img.complete = true; img.naturalWidth = 190; img.events.load();
    assert.equal(cards[0].querySelector('[data-delivery-qr]').hidden, false);
    response = {...pending,paid:false};
    await refresh();
    assert.equal(cards[0].querySelector('[data-delivery-qr]').hidden, true, 'refund hides credential');
    console.log('PASS: delivery UI pending, confirmed, partial, print, network failure, expiry, image and refund.');
})().catch(error => { console.error(error); process.exitCode = 1; });
