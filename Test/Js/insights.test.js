'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');
const {
    nativeCartAction, readVisit
} = require('../../view/frontend/web/js/insights.js');

class Store {
    entries = new Map();
    reads = 0;

    getItem(key) {
        this.reads++;
        return this.entries.get(key);
    }

    setItem(key, value) {
        this.entries.set(key, value);
    }

    removeItem(key) {
        this.entries.delete(key);
    }
}

function fixture(initialConsent) {
    const storage = new Store();
    const requests = [];
    const timers = new Map();
    const watched = new Set();
    const awaitingSample = new Set();
    const location = new URL('https://shop.example/product.html');
    const document = new EventTarget();
    const window = new EventTarget();
    const sources = new URL('https://shop.example/productlabelsinsights/measurement/collect');
    const rect = {left: 0, top: 0, right: 100, bottom: 100, width: 100, height: 100};
    let consent = initialConsent;
    let observer;
    let timerId = 0;
    let now = 0;
    let hit;
    Object.assign(document, {
        hidden: false,
        documentElement: {clientWidth: 200, clientHeight: 200},
        elementFromPoint: () => hit,
        querySelector: () => ({
            dataset: {kramkitLabelInsights: sources.href, kramkitLabelCart: '/checkout/cart/add/'}
        })
    });
    window.kramkitProductLabelsInsightsConsent = () => consent;
    vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../view/frontend/web/js/insights.js'), 'utf8'), {
        URL, Event, window, document, location, performance: {now: () => now}, queueMicrotask,
        crypto: {getRandomValues: bytes => bytes.fill(21)},
        sessionStorage: storage,
        IntersectionObserver: class {
            constructor(callback) {
                observer = callback;
            }
            observe(node) {
                watched.add(node);
                awaitingSample.add(node);
            }
            unobserve(node) {
                watched.delete(node);
                awaitingSample.delete(node);
            }
            disconnect() {
                watched.clear();
                awaitingSample.clear();
            }
        },
        setTimeout(callback, delay) {
            timers.set(++timerId, {callback, at: now + delay});
            return timerId;
        },
        clearTimeout(id) {
            timers.delete(id);
        },
        fetch(endpoint, options) {
            requests.push({endpoint: endpoint.href, events: JSON.parse(options.body)});
            return Promise.resolve({ok: true});
        }
    });

    function event(type, detail, extra = {}) {
        document.dispatchEvent(Object.assign(new Event(type), {detail}, extra));
    }

    function request() {
        const headers = new Headers();
        event('kramkit-labels:request', {headers});
        return headers.get('X-KramKit-Labels-Visit');
    }

    function sample(node, coverage, intersection = node.getBoundingClientRect(), foreground = node) {
        awaitingSample.delete(node);
        hit = foreground;
        observer([{
            target: node, time: now, isIntersecting: coverage > 0,
            intersectionRatio: coverage, intersectionRect: intersection
        }]);
    }

    function advance(ms) {
        now += ms;
        for (const [id, {callback, at}] of Array.from(timers)) {
            if (at <= now && timers.delete(id)) {
                callback();
            }
        }
    }

    function confirm(node, ...geometry) {
        if (awaitingSample.has(node)) {
            sample(node, ...geometry);
        }
    }

    function view(node, coverage) {
        sample(node, coverage);
        advance(350);
        confirm(node, coverage);
    }

    function element() {
        const element = {
            isConnected: true, getClientRects: () => [rect], getBoundingClientRect: () => rect,
            checkVisibility: () => true, closest: () => null, contains: node => element === node,
        };
        return element;
    }

    function placement(arm, header, surface = 'product', card = null, image = null, meta = {}) {
        const marker = element();
        const name = element();
        const badge = element();
        const family = 'offer';
        const ticket = 'x.' + '1'.repeat(64);
        const detail = {
            marker, row: {
                product: 5, surface, insightsTag: header.slice(0, 12), insights: [{
                    family, ticket, arm, validFor: 25, startedAgo: 3600,
                    study: arm === 'observed' ? '' : 'f'.repeat(64), ...meta
                }]
            },
            card, image, targets: {name}, labels: [{family}], validity: 30000, elapsed: 100
        };
        function render() {
            event('kramkit-labels:before-render', detail);
            detail.badges = detail.labels.map(label => ({family: label.family, node: badge}));
            event('kramkit-labels:rendered', detail);
        }
        return {detail, render, name, badge};
    }

    return {
        document, request, event, storage, sources, requests, view, watched, placement, sample, advance, confirm,
        consent(value) {
            consent = value;
            event('kramkit-labels:consent-change');
        }
    };
}

test('no session access or measurement before consent and late grants enter observation only', async () => {
    const page = fixture(false);
    assert.equal(page.request(), null);
    assert.equal(page.storage.reads, 0);
    assert.deepEqual(page.requests, []);
    page.consent(true);
    const header = page.request();
    assert.match(header, /^[a-f0-9]{32}\.observe$/);
    const control = page.placement('control', header);
    control.render();
    assert.equal(control.detail.labels.length, 1);
    assert.equal(page.watched.size, 0);
    assert.equal(page.storage.entries.size, 1);
    page.consent(false);
    assert.equal(page.storage.entries.size, 0);
    assert.equal(page.request(), null);
    assert.deepEqual(page.requests, []);
});

test('synchronous holdout removes only the badge and counts the shared opportunity', async () => {
    const page = fixture(true);
    const header = page.request();
    assert.match(header, /^[a-f0-9]{32}\.study-v2$/);
    const control = page.placement('control', header);
    control.render();
    assert.equal(control.detail.labels.length, 0);
    assert.equal(control.detail.validity, 23900);
    assert.equal(page.watched.has(control.name), true);
    assert.equal(page.watched.has(control.badge), false);

    page.view(control.name, 0.3);
    assert.deepEqual(page.requests, []);
    page.view(control.name, 0.75);
    await Promise.resolve();
    assert.deepEqual(page.requests.map(request => request.events[0].type), ['eligible']);
    const repeated = page.placement('control', header);
    repeated.render();
    assert.equal(page.watched.size, 0);
    page.consent(false);
    const stale = page.placement('control', header);
    stale.render();
    assert.equal(stale.detail.labels.length, 1);
});

test('holdout skips a previously opened page entering a new study window', () => {
    const page = fixture(true);
    const header = page.request();
    const oldPage = page.placement('control', header, 'product', null, null, {startedAgo: 0});
    oldPage.render();
    assert.equal(oldPage.detail.labels.length, 1);
    assert.equal(page.watched.size, 0);
    assert.deepEqual(page.requests, []);
});

test('holdout deduplication is independent for distinct validated definitions', async () => {
    const page = fixture(true);
    const header = page.request();
    const first = page.placement('treatment', header);
    first.render();
    page.view(first.name, 0.8);
    await Promise.resolve();
    const second = page.placement('treatment', header, 'product', null, null, {study: 'e'.repeat(64)});
    second.render();
    page.view(second.name, 0.8);
    await Promise.resolve();
    assert.deepEqual(page.requests.flatMap(request => request.events.map(event => event.type)), [
        'eligible', 'eligible'
    ]);
});

test('treatment counts the badge only after the shared opportunity and attaches an eligible native cart ticket', async () => {
    const page = fixture(true);
    const header = page.request();
    const treatment = page.placement('treatment', header);
    treatment.render();
    assert.equal(treatment.detail.labels.length, 1);
    page.view(treatment.badge, 0.8);
    await Promise.resolve();
    assert.deepEqual(page.requests, []);
    page.view(treatment.name, 0.8);
    await Promise.resolve();
    assert.deepEqual(page.requests.flatMap(request => request.events.map(event => event.type)), [
        'eligible', 'impression'
    ]);

    const formData = new FormData();
    formData.set('product', '5');
    const form = {
        id: 'product_addtocart_form', method: 'post', action: 'https://shop.example/checkout/cart/add/uenc/test/',
        elements: []
    };
    const event = new Event('formdata');
    Object.defineProperties(event, {target: {value: form}, formData: {value: formData}});
    page.document.dispatchEvent(event);
    assert.match(formData.get('kramkit_labels_attribution'), /^x\./);

    const denied = new FormData();
    denied.set('product', '5');
    const outside = new Event('formdata');
    Object.defineProperties(outside, {
        target: {value: {...form, action: 'https://elsewhere.example/checkout/cart/add/'}},
        formData: {value: denied}
    });
    page.document.dispatchEvent(outside);
    assert.equal(denied.has('kramkit_labels_attribution'), false);
});

test('a visible listing badge produces one impression and a native product-open count', async () => {
    const page = fixture(true);
    const header = page.request();
    const link = {closest: () => link};
    const observed = page.placement('observed', header, 'list', null, link);
    observed.render();
    page.view(observed.badge, 0.8);
    await Promise.resolve();
    function click() {
        const event = new Event('click');
        Object.defineProperties(event, {target: {value: link}, isTrusted: {value: true}});
        page.document.dispatchEvent(event);
    }
    click();
    click();
    await Promise.resolve();
    assert.deepEqual(page.requests.flatMap(request => request.events.map(event => event.type)), [
        'impression', 'open'
    ]);
});

test('a fully visible badge can move during the dwell without an observer threshold change', async () => {
    const page = fixture(true);
    const observed = page.placement('observed', page.request(), 'list');
    observed.render();
    const original = observed.badge.getBoundingClientRect();
    page.sample(observed.badge, 1);
    observed.badge.getBoundingClientRect = () => ({...original, top: 100, bottom: 200});

    page.advance(349);
    page.confirm(observed.badge, 1);
    await Promise.resolve();
    assert.deepEqual(page.requests, []);

    page.advance(1);
    page.confirm(observed.badge, 1);
    await Promise.resolve();
    assert.deepEqual(page.requests.flatMap(request => request.events.map(event => event.type)), ['impression']);
});

test('a fresh dwell sample still checks clipping and foreground coverage', async () => {
    const page = fixture(true);
    const observed = page.placement('observed', page.request(), 'list');
    observed.render();
    const badge = observed.badge;
    const box = badge.getBoundingClientRect();
    page.sample(badge, 1);
    page.advance(350);
    page.confirm(badge, 0.4, {...box, right: 40, width: 40});
    await Promise.resolve();
    assert.deepEqual(page.requests, []);

    page.sample(badge, 1);
    page.advance(350);
    page.confirm(badge, 1, box, {});
    await Promise.resolve();
    assert.deepEqual(page.requests, []);
});

test('visit identifiers survive reload in the consenting tab and expire after four hours', () => {
    const storage = new Store();
    let byte = 0;
    const generator = data => data.fill(++byte);
    const first = readVisit(storage, generator, 1000);
    const same = readVisit(storage, generator, 2000);
    const later = readVisit(storage, generator, first.expires);
    assert.equal(first.id, same.id);
    assert.notEqual(first.id, later.id);
});

test('cart actions must be on the native route and the same origin', () => {
    const native = 'https://shop.example/store/checkout/cart/add/';
    assert.equal(nativeCartAction('/store/checkout/cart/add/uenc/abc/', native), true);
    assert.equal(nativeCartAction('https://other.example/store/checkout/cart/add/', native), false);
    assert.equal(nativeCartAction('/store/checkout/cart/additional/', native), false);
});
