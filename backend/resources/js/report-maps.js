window.reportMaps = window.reportMaps || {};
window.reportMaps.instances = window.reportMaps.instances || {};

function reportMapsEscapeHtml(value) {
    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

function reportMapsShowInMap(el, text) {
    if (!el) return;
    const color = getComputedStyle(document.documentElement).getPropertyValue('--ink-3').trim() || '#64748b';
    el.textContent = text;
    el.style.display = 'flex';
    el.style.alignItems = 'center';
    el.style.justifyContent = 'center';
    el.style.padding = '1.25rem';
    el.style.color = color;
    el.style.fontSize = '0.875rem';
    el.style.lineHeight = '1.45';
    el.style.textAlign = 'center';
    el.style.boxSizing = 'border-box';
}

function reportMapsClearInMap(el) {
    if (!el) return;
    el.textContent = '';
    el.style.display = '';
    el.style.alignItems = '';
    el.style.justifyContent = '';
    el.style.padding = '';
    el.style.color = '';
    el.style.fontSize = '';
    el.style.lineHeight = '';
    el.style.textAlign = '';
    el.style.boxSizing = '';
}

function reportMapsDestroy(elementId) {
    const id = elementId || 'geoTrackingMap';
    const el = document.getElementById(id);
    const instance = window.reportMaps.instances[id];

    if (instance?.info) {
        instance.info.close();
    }

    window.reportMaps.instances[id] = null;

    if (id === 'geoTrackingMap') {
        window.reportMaps.geoMap = null;
        window.reportMaps.geoInfo = null;
    }

    if (el) {
        reportMapsClearInMap(el);
        el.innerHTML = '';
    }
}

function reportMapsResize(map) {
    setTimeout(() => {
        if (window.google?.maps?.event && map) {
            window.google.maps.event.trigger(map, 'resize');
        }
    }, 60);
}

function reportMapsMapOptions() {
    const mapId = String(window.zktecoGoogleMapsMapId || '').trim();
    return {
        gestureHandling: 'cooperative',
        mapTypeControl: false,
        streetViewControl: false,
        fullscreenControl: true,
        zoomControl: true,
        scaleControl: true,
        styles: window.zkMaps?.mapStyles?.() || [],
        ...(mapId ? { mapId } : {}),
    };
}

/**
 * Dot pin shared by the geo and trail maps. AdvancedMarkerElement replaces the
 * deprecated google.maps.Marker, but it takes DOM content instead of an icon
 * symbol, and legacy markers are not usable on a map created with a Map ID.
 */
function reportMapsDot({ map, position, title, color, scale = 6, label = '', strokeColor = '#ffffff', strokeWeight = 1.5 }) {
    const advanced = window.google?.maps?.marker?.AdvancedMarkerElement;

    if (advanced && window.zkMaps?.mapId?.()) {
        const dot = document.createElement('div');
        const size = Math.max(scale * 2, 10);
        dot.textContent = label;
        dot.style.cssText = [
            `width:${size}px`,
            `height:${size}px`,
            'border-radius:50%',
            `background:${color}`,
            `border:${strokeWeight}px solid ${strokeColor}`,
            'box-sizing:border-box',
            'display:flex',
            'align-items:center',
            'justify-content:center',
            'color:#fff',
            'font-size:9px',
            'font-weight:600',
            'line-height:1',
        ].join(';');
        return new advanced({ map, position, title, content: dot });
    }

    return new window.google.maps.Marker({
        map,
        position,
        title,
        ...(label ? { label } : {}),
        icon: {
            path: window.google.maps.SymbolPath.CIRCLE,
            scale,
            fillColor: color,
            fillOpacity: 0.95,
            strokeColor,
            strokeWeight,
        },
    });
}

function reportMapsAttachHover(marker, info, map, html) {
    let hideTimer = null;

    const show = () => {
        if (hideTimer) {
            clearTimeout(hideTimer);
            hideTimer = null;
        }
        info.setContent(html);
        info.open({ map, anchor: marker });
    };

    marker.addListener('mouseover', show);
    marker.addListener('mouseout', () => {
        hideTimer = setTimeout(() => info.close(), 180);
    });
    marker.addListener('click', show);
}

function reportMapsInfoHtml(point, accuracy) {
    const address = window.zkMaps?.cleanAddress(point.address) || '';
    const parts = [
        `<strong>${reportMapsEscapeHtml(point.label || 'Visit')}</strong>`,
        reportMapsEscapeHtml(point.captured_at || ''),
    ];
    if (point.seq) parts.push(`#${reportMapsEscapeHtml(point.seq)}`);
    parts.push(`Accuracy: ${reportMapsEscapeHtml(accuracy)}`);
    if (address) parts.push(reportMapsEscapeHtml(address));

    return `<div style="min-width:170px;font-size:12px;line-height:1.5">${parts.join('<br>')}</div>`;
}

window.reportMaps.initGeo = function (points, options) {
    const opts = options && typeof options === 'object' ? options : {};
    const elementId = String(opts.elementId || 'geoTrackingMap');
    const fillColor = String(opts.fillColor || '#6366f1');
    const strokeColor = String(opts.strokeColor || '#4f46e5');
    const lineColor = String(opts.lineColor || '#06b6d4');
    const el = document.getElementById(elementId);
    const key = String(window.zktecoGoogleMapsKey || '').trim();

    if (!el) return;

    if (!key) {
        reportMapsShowInMap(
            el,
            'Google Maps key is not configured. Open /zkteco-maps-key.php as Super Admin, save the key, then refresh this page.'
        );
        return;
    }

    window.zkMaps.load(key, String(window.zktecoGoogleMapsMapId || '').trim())
        .then(() => {
            if (!document.getElementById(elementId)) return;

            reportMapsDestroy(elementId);

            const host = document.getElementById(elementId);
            if (!host) return;

            const dhaka = { lat: 23.8103, lng: 90.4125 };
            const map = new window.google.maps.Map(host, {
                ...reportMapsMapOptions(),
                center: dhaka,
                zoom: 7,
            });
            const info = new window.google.maps.InfoWindow();
            window.reportMaps.instances[elementId] = { map, info, markers: [] };

            if (elementId === 'geoTrackingMap') {
                window.reportMaps.geoMap = map;
                window.reportMaps.geoInfo = info;
            }

            const list = (Array.isArray(points) ? points : []).filter((point) => {
                const lat = Number(point.lat);
                const lng = Number(point.lng);
                return Number.isFinite(lat) && Number.isFinite(lng) && !(lat === 0 && lng === 0);
            });

            if (list.length === 0) {
                map.setCenter(dhaka);
                map.setZoom(7);
                reportMapsResize(map);
                return;
            }

            const bounds = new window.google.maps.LatLngBounds();
            const path = [];

            list.forEach((point) => {
                const position = { lat: Number(point.lat), lng: Number(point.lng) };
                path.push(position);
                bounds.extend(position);

                const marker = reportMapsDot({
                    map,
                    position,
                    title: String(point.label || 'Visit'),
                    color: fillColor,
                    scale: 6,
                    strokeColor,
                    strokeWeight: 1.5,
                });

                window.reportMaps.instances[elementId].markers.push(marker);

                const accuracy = point.accuracy_m != null ? `${point.accuracy_m} m` : '—';
                reportMapsAttachHover(marker, info, map, reportMapsInfoHtml(point, accuracy));
            });

            if (path.length > 1) {
                new window.google.maps.Polyline({
                    map,
                    path,
                    strokeColor: lineColor,
                    strokeWeight: 2,
                    strokeOpacity: 0.55,
                });
            }

            if (path.length === 1) {
                map.setCenter(path[0]);
                map.setZoom(15);
            } else if (path.length > 1) {
                map.fitBounds(bounds, 48);
            }

            reportMapsResize(map);
        })
        .catch(() => {
            reportMapsShowInMap(
                el,
                'Google Maps could not be loaded. Check the Maps JavaScript API key, its billing status and HTTP referrer restrictions, then refresh this page.'
            );
        });
};

/**
 * Chronological location-history trail. Points carry `group` (employee id),
 * `seq` (per-employee sequence), `label`, `captured_at`, `accuracy_m`,
 * `address`. One polyline per group, numbered markers, green start / red end.
 */
window.reportMaps.initTrail = function (points, options) {
    const opts = options && typeof options === 'object' ? options : {};
    const elementId = String(opts.elementId || 'locationHistoryMap');
    const el = document.getElementById(elementId);
    const key = String(window.zktecoGoogleMapsKey || '').trim();

    if (!el) return;

    if (!key) {
        reportMapsShowInMap(
            el,
            'Google Maps key is not configured. Open /zkteco-maps-key.php as Super Admin, save the key, then refresh this page.'
        );
        return;
    }

    window.zkMaps.load(key, String(window.zktecoGoogleMapsMapId || '').trim())
        .then(() => {
            if (!document.getElementById(elementId)) return;

            reportMapsDestroy(elementId);

            const host = document.getElementById(elementId);
            if (!host) return;

            const dhaka = { lat: 23.8103, lng: 90.4125 };
            const map = new window.google.maps.Map(host, {
                ...reportMapsMapOptions(),
                center: dhaka,
                zoom: 7,
            });
            const info = new window.google.maps.InfoWindow();
            window.reportMaps.instances[elementId] = { map, info, markers: [], groups: [] };

            const list = (Array.isArray(points) ? points : [])
                .filter((point) => Number.isFinite(Number(point.lat)) && Number.isFinite(Number(point.lng)));

            if (list.length === 0) {
                map.setCenter(dhaka);
                map.setZoom(7);
                reportMapsResize(map);
                return;
            }

            const palette = [
                '#6366f1', '#10b981', '#f59e0b', '#f43f5e', '#8b5cf6',
                '#ec4899', '#06b6d4', '#84cc16', '#f97316', '#0ea5e9',
            ];
            const groups = new Map();

            list.forEach((point) => {
                const group = String(point.group ?? 'all');
                if (!groups.has(group)) groups.set(group, []);
                groups.get(group).push(point);
            });

            const bounds = new window.google.maps.LatLngBounds();
            let colorIndex = 0;

            groups.forEach((groupPoints, groupKey) => {
                const color = palette[colorIndex % palette.length];
                colorIndex += 1;
                const path = [];

                window.reportMaps.instances[elementId].groups.push({
                    key: groupKey,
                    label: String(groupPoints[0]?.label || groupKey),
                    color,
                    count: groupPoints.length,
                });

                groupPoints.forEach((point, index) => {
                    const position = { lat: Number(point.lat), lng: Number(point.lng) };
                    path.push(position);
                    bounds.extend(position);

                    const isFirst = index === 0;
                    const isLast = index === groupPoints.length - 1;
                    const marker = reportMapsDot({
                        map,
                        position,
                        title: `${point.label || 'Ping'} · ${point.captured_at || ''}`,
                        color: isFirst ? '#16a34a' : isLast ? '#dc2626' : color,
                        scale: isFirst || isLast ? 8 : 5,
                        label: isFirst ? 'S' : isLast ? 'E' : String(point.seq || index + 1),
                    });

                    window.reportMaps.instances[elementId].markers.push(marker);

                    const accuracy = point.accuracy_m != null ? `${point.accuracy_m} m` : '—';
                    reportMapsAttachHover(marker, info, map, reportMapsInfoHtml(
                        { ...point, seq: point.seq || index + 1 },
                        accuracy
                    ));
                });

                if (path.length > 1) {
                    new window.google.maps.Polyline({
                        map,
                        path,
                        strokeColor: color,
                        strokeWeight: 2.5,
                        strokeOpacity: 0.7,
                    });
                }
            });

            if (list.length === 1) {
                map.setCenter({ lat: Number(list[0].lat), lng: Number(list[0].lng) });
                map.setZoom(15);
            } else {
                map.fitBounds(bounds, 48);
            }

            reportMapsResize(map);
        })
        .catch(() => {
            reportMapsShowInMap(
                el,
                'Google Maps could not be loaded. Check the Maps JavaScript API key, its billing status and HTTP referrer restrictions, then refresh this page.'
            );
        });
};

window.reportMaps.fit = function (elementId) {
    const instance = window.reportMaps.instances[elementId];
    if (!instance?.map || !instance.markers?.length) return;

    const bounds = new window.google.maps.LatLngBounds();
    instance.markers.forEach((marker) => bounds.extend(marker.getPosition()));

    if (instance.markers.length === 1) {
        instance.map.setCenter(bounds.getCenter());
        instance.map.setZoom(15);
    } else {
        instance.map.fitBounds(bounds, 48);
    }
};

window.reportMaps.toggleFullscreen = function (elementId) {
    const el = document.getElementById(elementId);
    if (!el) return;

    if (document.fullscreenElement) {
        document.exitFullscreen?.();
        return;
    }

    el.requestFullscreen?.();
};

window.reportMaps.refreshTheme = function () {
    Object.values(window.reportMaps.instances || {}).forEach((instance) => {
        if (instance?.map) window.zkMaps?.applyTheme(instance.map);
    });
};

window.addEventListener('theme-changed', () => {
    window.reportMaps.refreshTheme();
});
