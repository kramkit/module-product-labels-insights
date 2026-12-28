(function () {
    'use strict';

    const storageKey = 'kramkit-product-label-insights-v1';
    const visitLifetime = 4 * 60 * 60 * 1000;
    const outcomeLifetime = 10 * 60 * 1000;
    const dwellMs = 350;
    const maxPagePlacements = 500;
    const ticketPattern = /^[A-Za-z0-9_-]+\.[0-9a-f]{64}$/;
    const familyPattern = /^[a-z][a-z0-9_-]{0,47}$/;
    const studyPattern = /^[a-f0-9]{64}$/;
    const attribution = 'kramkit_labels_attribution';

    function nativeCartAction(action, native) {
        try {
            const destination = new URL(action, native);
            const prefix = new URL(native);
            const path = prefix.pathname.replace(/\/+$/, '');
            return path !== '' && destination.origin === prefix.origin && !destination.username && !destination.password
                && (destination.pathname === path || destination.pathname.startsWith(path + '/'));
        } catch {
            return false;
        }
    }

    function readVisit(storage, random, now) {
        const current = JSON.parse(storage.getItem(storageKey) || 'null');
        if (current && /^[a-f0-9]{32}$/.test(current.id) && Number.isFinite(current.expires)
            && current.expires > now && current.expires <= now + visitLifetime) {
            return current;
        }
        const id = Array.from(random(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('');
        const visit = {id, expires: now + visitLifetime};
        storage.setItem(storageKey, JSON.stringify(visit));
        return visit;
    }

    function whenVisible(intersection, box) {
        const left = Math.max(intersection.left, box.left, 0);
        const right = Math.min(intersection.right, box.right, document.documentElement.clientWidth);
        const top = Math.max(intersection.top, box.top, 0);
        const bottom = Math.min(intersection.bottom, box.bottom, document.documentElement.clientHeight);
        return [left, top, right - left, bottom - top];
    }

    function layoutVisible(node) {
        if (!node?.isConnected || !node.getClientRects().length) {
            return false;
        }
        if (typeof node.checkVisibility === 'function') {
            return node.checkVisibility({opacityProperty: true, visibilityProperty: true, contentVisibilityAuto: true});
        }
        for (let element = node; element; element = element.parentElement) {
            const style = getComputedStyle(element);
            if (style.visibility !== 'visible' || Number(style.opacity) === 0) {
                return false;
            }
        }
        return true;
    }

    function viewportVisible(node, intersection) {
        if (document.hidden || !layoutVisible(node)) {
            return false;
        }
        const box = node.getBoundingClientRect();
        const [left, top, width, height] = whenVisible(intersection, box);
        if (width <= 0 || height <= 0 || width * height < box.width * box.height * 0.5) {
            return false;
        }

        // Decorative photo overlays let pointer events through to the product link underneath them.
        const overlayLink = node.closest('.kpl-slot--overlay')?.parentElement;
        return [0.25, 0.5, 0.75].filter(fraction => {
            const hit = document.elementFromPoint(left + width * fraction, top + height * 0.5);
            return hit && (node.contains(hit) || (overlayLink && overlayLink.contains(hit)));
        }).length >= 2;
    }

    function start(loader) {
        const endpoint = new URL(loader.dataset.kramkitLabelInsights, location.href);
        const cart = new URL(loader.dataset.kramkitLabelCart, location.href);
        if (endpoint.origin !== location.origin || cart.origin !== location.origin
            || !globalThis.crypto?.getRandomValues || !globalThis.IntersectionObserver
            || typeof document.elementFromPoint !== 'function') {
            return;
        }

        const active = new Map();
        const plans = new WeakMap();
        const watchers = new Map();
        const queued = [];
        let visit;
        let studyAllowed = null;
        let flushScheduled = false;

        function refreshLabels() {
            queueMicrotask(() => document.dispatchEvent(new Event('kramkit-labels:refresh')));
        }

        function clearMeasurements() {
            for (const watch of watchers.values()) {
                clearTimeout(watch.timer);
            }
            observer.disconnect();
            watchers.clear();
            queued.length = 0;
            active.clear();
        }

        function revoke() {
            if (!visit) {
                return;
            }
            visit = undefined;
            studyAllowed = false;
            clearMeasurements();
            try {
                sessionStorage.removeItem(storageKey);
            } catch {
                // Storage may have become unavailable since consent was granted.
            }
            refreshLabels();
        }

        function pauseStudy() {
            if (studyAllowed) {
                studyAllowed = false;
                clearMeasurements();
                refreshLabels();
            }
        }

        function granted() {
            try {
                return typeof window.kramkitProductLabelsInsightsConsent === 'function'
                    && window.kramkitProductLabelsInsightsConsent() === true;
            } catch {
                return false;
            }
        }

        function currentVisit() {
            if (document.hidden) {
                return null;
            }
            if (!granted()) {
                revoke();
                return null;
            }
            if (visit && visit.expires <= Date.now()) {
                revoke();
                return null;
            }
            return visit || null;
        }

        function flush() {
            flushScheduled = false;
            if (!currentVisit()) {
                queued.length = 0;
                return;
            }
            while (queued.length) {
                const events = queued.splice(0, 16);
                fetch(endpoint, {
                    method: 'POST',
                    credentials: 'same-origin',
                    cache: 'no-store',
                    redirect: 'error',
                    keepalive: true,
                    headers: {'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
                    body: JSON.stringify(events)
                }).then(response => {
                    if (!response.ok) {
                        pauseStudy();
                    }
                }).catch(pauseStudy);
            }
        }

        function enqueue(item, type) {
            if (!item.events.has(type) && currentVisit()) {
                item.events.add(type);
                queued.push({ticket: item.ticket, type});
                if (!flushScheduled) {
                    flushScheduled = true;
                    queueMicrotask(flush);
                }
            }
        }

        function qualify(item, kind, placement) {
            if (kind === 'badge') {
                item.visible = true;
                if (item.arm === 'observed') {
                    item.eligibleAt ??= Date.now();
                    item.locations.set(placement.marker, placement);
                }
            } else {
                item.eligibleAt ??= Date.now();
                item.locations.set(placement.marker, placement);
                enqueue(item, 'eligible');
            }
            if (item.visible && item.eligibleAt) {
                enqueue(item, 'impression');
            }
        }

        function unwatch(node) {
            const watch = watchers.get(node);
            if (watch) {
                clearTimeout(watch.timer);
                observer.unobserve(node);
                watchers.delete(node);
            }
        }

        function measure(entry, watch) {
            const node = entry.target;
            clearTimeout(watch.timer);
            watch.timer = undefined;
            if (!currentVisit() || !node.isConnected || watch.expires <= performance.now()) {
                unwatch(node);
                return;
            }
            if (!entry.isIntersecting || entry.intersectionRatio < 0.5) {
                watch.qualifiesAt = undefined;
                return;
            }
            if (viewportVisible(node, entry.intersectionRect)) {
                watch.qualifiesAt ??= entry.time + dwellMs;
                if (entry.time >= watch.qualifiesAt) {
                    qualify(watch.item, watch.kind, watch.placement);
                    unwatch(node);
                    return;
                }
            } else {
                watch.qualifiesAt = undefined;
            }
            const delay = watch.qualifiesAt === undefined ? dwellMs : Math.max(0, watch.qualifiesAt - performance.now());
            // Scrolling can move a visible element without crossing an intersection threshold.
            // Start a new observation to sample current clipping and hit targets at the dwell check.
            watch.timer = setTimeout(() => {
                watch.timer = undefined;
                observer.unobserve(node);
                observer.observe(node);
            }, delay);
        }

        const observer = new IntersectionObserver(entries => {
            for (const entry of entries) {
                const watch = watchers.get(entry.target);
                if (watch) {
                    measure(entry, watch);
                }
            }
        }, {threshold: [0, 0.5, 1]});

        function watch(node, item, kind, validity, placement) {
            if (!node?.isConnected || (item.arm === 'observed' ? item.locations.has(placement.marker)
                : (kind === 'badge' ? item.visible : item.eligibleAt))) {
                return;
            }
            const existing = watchers.get(node);
            const expires = performance.now() + validity;
            if (existing?.item === item && existing.kind === kind) {
                existing.expires = expires;
                return;
            }
            unwatch(node);
            if (watchers.size >= maxPagePlacements) {
                return;
            }
            watchers.set(node, {item, kind, expires, placement});
            observer.observe(node);
        }

        document.addEventListener('kramkit-labels:request', event => {
            const allowed = !document.hidden && granted();
            studyAllowed ??= allowed;
            if (!allowed) {
                revoke();
                return;
            }
            if (visit?.expires <= Date.now()) {
                revoke();
            }
            try {
                visit ??= readVisit(sessionStorage, bytes => crypto.getRandomValues(bytes), Date.now());
                const mode = studyAllowed ? 'study-v2' : 'observe';
                event.detail.headers.set('X-KramKit-Labels-Visit', visit.id + '.' + mode);
            } catch {
                revoke();
                studyAllowed = false;
            }
        });

        document.addEventListener('kramkit-labels:before-render', event => {
            const {row, labels, marker, targets, elapsed} = event.detail;
            const session = currentVisit();
            if (!session || row.insightsTag !== session.id.slice(0, 12) || !Array.isArray(row.insights)) {
                return;
            }

            const candidates = [];
            for (const meta of row.insights) {
                if (!familyPattern.test(meta.family) || typeof meta.ticket !== 'string' || meta.ticket.length > 512
                    || !ticketPattern.test(meta.ticket) || !labels.some(label => label.family === meta.family)) {
                    continue;
                }
                if (meta.arm !== 'observed') {
                    if (!studyAllowed || row.surface !== 'product' || !['control', 'treatment'].includes(meta.arm)
                        || typeof meta.study !== 'string' || !studyPattern.test(meta.study)
                        || !layoutVisible(targets.name) || !Number.isFinite(elapsed)
                        || !Number.isFinite(meta.startedAgo) || performance.now() >= meta.startedAgo * 1000) {
                        continue;
                    }
                    // The server used integral UTC seconds. Allow for rounding and the full request time.
                    const remaining = meta.validFor * 1000 - elapsed - 1000;
                    if (!(remaining > dwellMs)) {
                        continue;
                    }
                    event.detail.validity = Math.min(event.detail.validity, remaining);
                    if (meta.arm === 'control') {
                        event.detail.labels = event.detail.labels.filter(label => label.family !== meta.family);
                    }
                }
                candidates.push(meta);
            }
            plans.set(marker, {row, candidates});
        });

        document.addEventListener('kramkit-labels:rendered', event => {
            const {row, marker, card, image, targets, badges, validity} = event.detail;
            const plan = plans.get(marker);
            plans.delete(marker);
            if (plan?.row !== row || !currentVisit()) {
                return;
            }
            for (const [node, watch] of watchers) {
                if (!node.isConnected || watch.expires < performance.now()) {
                    unwatch(node);
                }
            }
            for (const meta of plan.candidates) {
                const key = [row.surface, row.product, meta.family, meta.arm, meta.study].join('/');
                let item = active.get(key);
                if (!item) {
                    if (active.size >= maxPagePlacements) {
                        continue;
                    }
                    item = {
                        surface: row.surface, product: row.product, arm: meta.arm, events: new Set(), locations: new Map()
                    };
                    active.set(key, item);
                }
                item.ticket = meta.ticket;
                item.studyDeadline = meta.arm === 'observed' ? Infinity : performance.now() + validity;
                const placement = {marker, card, image};
                if (meta.arm !== 'observed') {
                    watch(targets.name, item, 'anchor', validity, placement);
                }
                if (meta.arm !== 'control') {
                    watch(badges.find(badge => badge.family === meta.family)?.node, item, 'badge', validity, placement);
                }
            }
        });

        function attributable(item, matches) {
            return item.eligibleAt && item.eligibleAt + outcomeLifetime > Date.now()
                && item.studyDeadline > performance.now()
                && Array.from(item.locations.values()).some(place => place.marker.isConnected && matches(place));
        }

        function productOpen(event) {
            if (!event.isTrusted || !currentVisit() || (event.type === 'auxclick' && event.button !== 1)) {
                return;
            }
            const link = event.target.closest?.('a[href]');
            if (!link) {
                return;
            }
            for (const item of active.values()) {
                if (item.arm === 'observed' && item.surface !== 'product' && attributable(item, place => (
                    place.image === link || (place.card?.contains(link)
                        && link.matches('.product-item-link, .product-item-photo, .product-title a, a.product-title'))
                ))) {
                    enqueue(item, 'open');
                }
            }
        }

        document.addEventListener('click', productOpen, true);
        document.addEventListener('auxclick', productOpen, true);
        document.addEventListener('formdata', event => {
            const form = event.target;
            if (!currentVisit() || !nativeCartAction(form.action, cart.href) || form.method?.toLowerCase() !== 'post'
                || Array.from(form.elements).some(control => (
                    (control.hasAttribute('formaction') && !nativeCartAction(control.formAction, cart.href))
                    || (control.hasAttribute('formmethod') && control.formMethod.toLowerCase() !== 'post')
                ))) {
                return;
            }
            const product = Number(event.formData.get('product'));
            const candidates = Array.from(active.values()).filter(item => (
                item.product === product && attributable(item, place => (
                    item.surface === 'product' ? form.id === 'product_addtocart_form' : place.card?.contains(form)
                ))
            ));
            candidates.sort((a, b) => Number(a.arm === 'observed') - Number(b.arm === 'observed'));
            const tickets = candidates.slice(0, 4).map(item => item.ticket);
            if (tickets.length) {
                event.formData.set(attribution, tickets.join(','));
            }
        }, true);
        document.addEventListener('kramkit-labels:consent-change', () => {
            if (granted()) {
                refreshLabels();
            } else {
                revoke();
            }
        });
        document.addEventListener('visibilitychange', () => {
            if (document.hidden) {
                for (const node of watchers.keys()) {
                    unwatch(node);
                }
            } else {
                currentVisit();
            }
        });
        window.addEventListener('pagehide', clearMeasurements);
    }

    if (typeof module === 'object' && module.exports) {
        module.exports = {nativeCartAction, readVisit};
    } else {
        const loader = document.querySelector('[data-kramkit-label-insights]');
        if (loader) {
            start(loader);
        }
    }
}());
