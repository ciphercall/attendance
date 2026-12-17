// Shared Google Maps loader, geocoder queue and address cleanup for maps and
// the hover location card. Mirrors App\Services\Geo\AddressNormalizer.
(function () {
    const PLUS_CODE = /^[2-9CFGHJMPQRVWX]{2,}\+[2-9CFGHJMPQRVWX]{2,}[,\s]*/i;
    const PLUS_CODE_ANYWHERE = /\b[2-9CFGHJMPQRVWX]{2,}\+[2-9CFGHJMPQRVWX]{2,}\b[,\s]*/gi;
    const JUNK = new Set([
        'location address', 'unnamed road', 'unnamed', 'no address', 'address not found',
        'unknown', 'unknown road', 'null', 'undefined', 'n/a', 'na', 'none', '-', '—', '–', '...', '…',
    ]);

    const state = {
        key: null,
        mapId: '',
        loading: null,
        authFailed: false,
        geocodeCache: new Map(),
        geocodeQueue: [],
        geocodeActive: 0,
        maxGeocodes: 3,
    };

    function isDark() {
        return document.documentElement.classList.contains('dark');
    }

    function stripPlusCode(value) {
        return String(value ?? '')
            .replace(PLUS_CODE_ANYWHERE, '')
            .replace(/\s+/g, ' ')
            .trim()
            .replace(/^[\s,;:·|–—-]+|[\s,;:·|–—-]+$/g, '');
    }

    function isCoordinateString(value) {
        return /^-?\d{1,3}(\.\d+)?\s*[,;]\s*-?\d{1,3}(\.\d+)?$/.test(value)
            || /^-?\d{1,3}°\s*\d{1,2}['′]\s*[\d.]+["″]?\s*[NSEW]?/i.test(value);
    }

    function isPostalOnly(value) {
        return /^[A-Z]{0,2}-?\d{3,6}$/i.test(value);
    }

    function cleanAddress(value) {
        if (value === null || value === undefined) return null;
        const cleaned = stripPlusCode(value);
        if (!cleaned) return null;
        if (JUNK.has(cleaned.toLowerCase())) return null;
        if (isCoordinateString(cleaned) || isPostalOnly(cleaned)) return null;
        if (!/\p{L}/u.test(cleaned)) return null;
        return cleaned;
    }

    function formatCoords(lat, lng) {
        const one = (value) => {
            const number = Number(value);
            if (!Number.isFinite(number)) return null;
            return String(Number(number.toFixed(6)));
        };
        const latitude = one(lat);
        const longitude = one(lng);
        if (latitude === null || longitude === null) return null;
        if (Number(latitude) === 0 && Number(longitude) === 0) return null;
        return latitude + ', ' + longitude;
    }

    // Google calls this when a map is built with a key whose Cloud project is
    // not authorized (billing disabled, API not enabled, referrer blocked). The
    // script still loads and exposes a usable namespace, so it is the only
    // signal for that case — without it the canvas would stay empty.
    function authFailureHook() {
        if (typeof window.gm_authFailure === 'function') return;
        window.gm_authFailure = () => {
            state.authFailed = true;
            window.dispatchEvent(new CustomEvent('zk-maps-auth-failure'));
        };
    }

    function ready() {
        return !state.authFailed && Boolean(window.google?.maps);
    }

    function load(key, mapId) {
        key = String(key || '').trim();
        state.mapId = String(mapId ?? window.zktecoGoogleMapsMapId ?? '').trim();
        if (ready()) return Promise.resolve();
        if (!key) return Promise.reject(new Error('Google Maps key is not configured.'));
        if (state.key === key && state.loading) return state.loading;

        authFailureHook();
        state.key = key;
        state.loading = new Promise((resolve, reject) => {
            const existing = document.getElementById('zkteco-google-maps-js');
            if (existing) {
                if (ready()) {
                    resolve();
                    return;
                }
                existing.addEventListener('load', () => (ready() ? resolve() : reject(new Error('Google Maps key is not authorized.'))), { once: true });
                existing.addEventListener('error', () => reject(new Error('Google Maps failed to load.')), { once: true });
                return;
            }

            // `loading=async` needs the callback bootstrap: with it `onload` fires
            // before the namespace is usable, and loading without it logs Google's
            // suboptimal-loading warning.
            const callbackName = '__zktecoGoogleMapsReady';
            window[callbackName] = () => (ready() ? resolve() : reject(new Error('Google Maps key is not authorized.')));

            const params = new URLSearchParams({
                key,
                loading: 'async',
                callback: callbackName,
                libraries: 'marker',
            });

            const script = document.createElement('script');
            script.id = 'zkteco-google-maps-js';
            script.src = 'https://maps.googleapis.com/maps/api/js?' + params.toString();
            script.async = true;
            script.defer = true;
            script.onerror = () => reject(new Error('Google Maps failed to load.'));
            document.head.appendChild(script);
        });

        return state.loading;
    }

    function runGeocodeJob() {
        while (state.geocodeActive < state.maxGeocodes && state.geocodeQueue.length) {
            const job = state.geocodeQueue.shift();
            state.geocodeActive += 1;
            job().finally(() => {
                state.geocodeActive -= 1;
                runGeocodeJob();
            });
        }
    }

    function reverseGeocode(lat, lng) {
        const key = String(window.zktecoGoogleMapsKey || '').trim();
        const cacheKey = `${lat},${lng}`;
        if (state.geocodeCache.has(cacheKey)) return state.geocodeCache.get(cacheKey);
        if (!key || state.authFailed) return Promise.resolve(null);

        const pending = new Promise((resolve) => {
            state.geocodeQueue.push(() => load(key)
                .then(() => new Promise((resolveAddress) => {
                    if (state.authFailed) return resolveAddress(null);
                    const geocoder = new window.google.maps.Geocoder();
                    geocoder.geocode({ location: { lat: Number(lat), lng: Number(lng) } }, (results, status) => {
                        if (status !== 'OK' || !Array.isArray(results)) return resolveAddress(null);
                        const streetLead = results.find((result) => {
                            const formatted = String(result.formatted_address || '').trim();
                            return formatted && !PLUS_CODE.test(formatted);
                        });
                        resolveAddress(cleanAddress((streetLead || results[0] || {}).formatted_address || ''));
                    });
                }))
                .catch(() => null)
                .then(resolve));
        });

        state.geocodeCache.set(cacheKey, pending);
        runGeocodeJob();
        return pending;
    }

    function darkStyles() {
        return [
            { elementType: 'geometry', stylers: [{ color: '#0b1120' }] },
            { elementType: 'labels.text.fill', stylers: [{ color: '#8b9bb4' }] },
            { elementType: 'labels.text.stroke', stylers: [{ color: '#0b1120' }] },
            { featureType: 'administrative', elementType: 'geometry', stylers: [{ color: '#24314d' }] },
            { featureType: 'poi', elementType: 'geometry', stylers: [{ color: '#101a2c' }] },
            { featureType: 'poi', elementType: 'labels.text.fill', stylers: [{ color: '#6f8098' }] },
            { featureType: 'road', elementType: 'geometry', stylers: [{ color: '#1a2438' }] },
            { featureType: 'road', elementType: 'labels.text.fill', stylers: [{ color: '#8494ad' }] },
            { featureType: 'transit', elementType: 'geometry', stylers: [{ color: '#162034' }] },
            { featureType: 'water', elementType: 'geometry', stylers: [{ color: '#050b16' }] },
            { featureType: 'water', elementType: 'labels.text.fill', stylers: [{ color: '#54657f' }] },
        ];
    }

    function mapStyles() {
        return isDark() ? darkStyles() : [];
    }

    function applyTheme(map) {
        if (!map || !window.google?.maps) return;
        map.setOptions({ styles: mapStyles() });
    }

    // Advanced Markers and styled maps need a Map ID. DEMO_MAP_ID is Google's
    // public testing ID, mirroring the HRM frontend, so pins keep rendering (and
    // the "initialized without a valid Map ID" warning stays quiet) until a real
    // ID is configured.
    function resolvedMapId() {
        return state.mapId || 'DEMO_MAP_ID';
    }

    window.zkMaps = {
        load,
        reverseGeocode,
        cleanAddress,
        stripPlusCode,
        formatCoords,
        mapStyles,
        applyTheme,
        isDark,
        mapId: resolvedMapId,
        authFailed: () => state.authFailed,
        marker: (position, map, options) => {
            const markerLibrary = window.google?.maps?.marker;
            if (state.mapId && markerLibrary?.AdvancedMarkerElement) {
                return new markerLibrary.AdvancedMarkerElement({
                    position,
                    map,
                    ...options,
                });
            }
            // No Map ID, or no marker library: legacy markers still work on a
            // map created without one.
            if (typeof window.google?.maps?.Marker === 'function') {
                return new window.google.maps.Marker({ position, map, ...options });
            }
            return null;
        },
    };
})();
