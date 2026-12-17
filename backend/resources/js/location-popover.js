// Mouse-hover location card, ported from the HRM attendance SPA.
// One delegated listener set drives every [data-location-popup] anchor.
(function () {
    const OPEN_DELAY = 150;
    const CLOSE_DELAY = 200;
    const WIDTH = 320;
    const MAP_HEIGHT = 200;
    const CAPTION_HEIGHT = 52;
    const GAP = 8;

    let card = null;
    let map = null;
    let anchor = null;
    let timer = null;
    let pinned = false;
    let authListener = null;

    function clearTimer() {
        if (timer) {
            clearTimeout(timer);
            timer = null;
        }
    }

    function positionCard(rect, above) {
        const totalHeight = MAP_HEIGHT + CAPTION_HEIGHT;
        let top = above ? rect.top - totalHeight - GAP : rect.bottom + GAP;

        if (!above && top + totalHeight > window.innerHeight - GAP) {
            top = Math.max(GAP, rect.top - totalHeight - GAP);
            above = true;
        }

        let left = rect.left + rect.width / 2 - WIDTH / 2;
        left = Math.max(GAP, Math.min(left, window.innerWidth - WIDTH - GAP));

        card.style.top = `${top}px`;
        card.style.left = `${left}px`;
        card.classList.toggle('is-above', above);
    }

    function close() {
        clearTimer();
        pinned = false;
        if (authListener) {
            window.removeEventListener('zk-maps-auth-failure', authListener);
            authListener = null;
        }
        if (map) {
            try { map = null; } catch (error) { /* noop */ }
        }
        if (card) {
            card.remove();
            card = null;
        }
        anchor = null;
    }

    function scheduleClose() {
        clearTimer();
        timer = setTimeout(() => {
            if (!pinned) close();
        }, CLOSE_DELAY);
    }

    function scheduleOpen(target) {
        clearTimer();
        timer = setTimeout(() => open(target), OPEN_DELAY);
    }

    function open(target) {
        const lat = Number(target.dataset.lat);
        const lng = Number(target.dataset.lng);
        if (!Number.isFinite(lat) || !Number.isFinite(lng) || (lat === 0 && lng === 0)) return;
        if (card && anchor === target) return;

        close();
        anchor = target;

        const address = window.zkMaps?.cleanAddress(target.dataset.address) || null;
        const coords = target.dataset.coords || window.zkMaps?.formatCoords(lat, lng) || null;
        const label = target.dataset.label || 'Location';

        card = document.createElement('div');
        card.className = 'punch-location-map';
        card.setAttribute('role', 'dialog');
        card.setAttribute('aria-label', `Map of ${label}`);
        card.addEventListener('mouseenter', () => { clearTimer(); pinned = true; });
        card.addEventListener('mouseleave', () => { pinned = false; scheduleClose(); });

        const canvas = document.createElement('div');
        canvas.className = 'punch-location-map-canvas';
        card.appendChild(canvas);

        const caption = document.createElement('div');
        caption.className = 'punch-location-map-caption';
        caption.textContent = [address, coords].filter(Boolean).join(' · ') || 'No GPS';
        card.appendChild(caption);

        const link = document.createElement('a');
        link.className = 'punch-location-map-link';
        link.href = `https://www.google.com/maps/search/?api=1&query=${lat},${lng}`;
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        link.textContent = 'Open in Google Maps ↗';
        card.appendChild(link);

        document.body.appendChild(card);
        positionCard(target.getBoundingClientRect(), false);

        const key = String(window.zktecoGoogleMapsKey || '').trim();
        const mapId = String(window.zktecoGoogleMapsMapId || '').trim();
        const showFallback = () => {
            if (!card || !canvas.parentElement) return;
            canvas.replaceWith(fallback([address, coords].filter(Boolean).join(' · ') || 'No GPS', lat, lng));
        };

        // A rejected key resolves the loader and only fails once the map is
        // constructed, which surfaces as this event rather than a rejected promise.
        authListener = showFallback;
        window.addEventListener('zk-maps-auth-failure', authListener, { once: true });

        if (key) {
            window.zkMaps.load(key, mapId)
                .then(() => {
                    if (!card || !document.body.contains(canvas) || window.zkMaps?.authFailed()) return;
                    map = new window.google.maps.Map(canvas, {
                        center: { lat, lng },
                        zoom: 16,
                        scrollwheel: false,
                        mapTypeControl: false,
                        streetViewControl: false,
                        fullscreenControl: false,
                        gestureHandling: 'none',
                        styles: window.zkMaps.mapStyles(),
                        ...(mapId ? { mapId } : {}),
                    });
                    window.zkMaps.marker({ lat, lng }, map, { title: label });
                    window.google.maps.event.trigger(map, 'resize');
                })
                .catch(showFallback);
        } else {
            showFallback();
        }

        window.zkMaps?.reverseGeocode(lat, lng).then((resolved) => {
            if (!card || !resolved) return;
            const text = [resolved, coords].filter(Boolean).join(' · ');
            if (caption.textContent !== text) caption.textContent = text;
        });
    }

    // The card must never collapse into an empty grey box when Google rejects the
    // key: keep the address/coordinates and give the user a way out to Maps.
    function fallback(text, lat, lng) {
        const element = document.createElement('div');
        element.className = 'punch-location-map-fallback';

        const label = document.createElement('span');
        label.textContent = text;
        element.appendChild(label);

        if (Number.isFinite(lat) && Number.isFinite(lng)) {
            const link = document.createElement('a');
            link.className = 'punch-location-map-fallback-link';
            link.href = `https://www.google.com/maps/search/?api=1&query=${lat},${lng}`;
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
            link.textContent = 'Open in Google Maps';
            element.appendChild(link);
        }

        return element;
    }

    document.addEventListener('mouseover', (event) => {
        const target = event.target.closest?.('[data-location-popup]');
        if (target) scheduleOpen(target);
    });

    document.addEventListener('mouseout', (event) => {
        const target = event.target.closest?.('[data-location-popup]');
        if (target && !target.contains(event.relatedTarget)) scheduleClose();
    });

    document.addEventListener('click', (event) => {
        const target = event.target.closest?.('[data-location-popup]');
        if (target) {
            if (card && anchor === target && pinned) {
                close();
            } else {
                pinned = true;
                open(target);
            }
            return;
        }
        if (card && !card.contains(event.target)) close();
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') close();
        if (event.key !== 'Enter' && event.key !== ' ') return;
        const target = event.target.closest?.('[data-location-popup]');
        if (!target) return;
        event.preventDefault();
        pinned = !(card && anchor === target && pinned);
        open(target);
    });

    window.addEventListener('scroll', () => { if (card) close(); }, { passive: true });
    window.addEventListener('resize', () => { if (card) close(); });
})();
