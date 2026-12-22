// PCNS notification bell — a dependency-free Alpine component.
//
// The browser never talks to the notification hub: every call goes to this
// project's own session-authenticated `/pcns/*` endpoints (see routes/pcns.php),
// which mint a short-lived user token server-side. Polling is the source of
// truth (every 30 s while the tab is visible); the optional WebSocket is only a
// "refresh now" hint.
//
// Demo mode (PCNS disabled, or an explicit VITE_PCNS_ENABLED=false build)
// renders the server-rendered static list and makes NO inbox calls at all.

const POLL_MS = 30000;
const POLL_MAX_MULTIPLIER = 16;
const SOCKET_WATCHDOG_MS = 90000;
const RECONNECT_BASE_MS = 1500;
const RECONNECT_MAX_MS = 60000;

const envFlag = import.meta.env.VITE_PCNS_ENABLED;
// null = no build-time opinion, follow the server flag.
const buildEnabled = envFlag === 'true' ? true : envFlag === 'false' ? false : null;

function csrfToken() {
    const meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.getAttribute('content') || '' : '';
}

function isJson(response) {
    return (response.headers.get('content-type') || '').includes('application/json');
}

async function pcnsRequest(url, { method = 'GET', body = null } = {}) {
    const headers = {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'X-CSRF-TOKEN': csrfToken(),
    };
    if (body !== null) {
        headers['Content-Type'] = 'application/json';
    }
    const response = await fetch(url, {
        method,
        credentials: 'same-origin',
        headers,
        body: body === null ? undefined : JSON.stringify(body),
    });
    const payload = isJson(response) ? await response.json().catch(() => null) : null;
    if (!response.ok || response.redirected) {
        const status = response.redirected ? 401 : response.status;
        const error = new Error((payload && payload.message) || 'Notification service unavailable.');
        error.status = status;
        throw error;
    }
    return payload;
}

function normalizeItem(row) {
    const localized = (value) => {
        if (value && typeof value === 'object') {
            const en = String(value.en ?? '');
            const bn = String(value.bn ?? '');
            return { en, bn: bn !== '' ? bn : en };
        }
        const text = String(value ?? '');
        return { en: text, bn: text };
    };
    const recordId = String(row && row.record_id !== undefined && row.record_id !== null ? row.record_id : '');
    return {
        id: Number(row && row.id ? row.id : 0),
        title: localized(row ? row.title : ''),
        body: localized(row ? (row.body ?? row.message) : ''),
        priority: ['critical', 'high', 'normal', 'low'].includes(row && row.priority) ? row.priority : 'normal',
        unread: row && typeof row.unread === 'boolean' ? row.unread : !(row && row.read_at),
        time: formatTime(row ? row.created_at : null),
        routeKey: row && typeof row.route_key === 'string' ? row.route_key : null,
        recordId: /^[A-Za-z0-9_-]{1,64}$/.test(recordId) ? recordId : null,
    };
}

function formatTime(value) {
    if (!value) {
        return '';
    }
    const date = new Date(String(value).replace(' ', 'T'));
    if (Number.isNaN(date.getTime())) {
        return '';
    }
    const bangla = (document.documentElement.lang || '').toLowerCase().startsWith('bn');
    return date.toLocaleString(bangla ? 'bn-BD' : 'en-GB', {
        day: 'numeric',
        month: 'short',
        hour: 'numeric',
        minute: '2-digit',
    });
}

function toast(type, message) {
    window.dispatchEvent(new CustomEvent('toast', { detail: { type, message } }));
}

function pcnsBell(config = {}) {
    return {
        open: false,
        demo: false,
        loaded: false,
        live: false,
        busy: false,
        items: [],
        unread: 0,
        error: '',
        base: config.base || '/pcns',
        inboxUrl: config.inboxUrl || '/notifications',
        serverEnabled: Boolean(config.enabled),
        canManage: false,
        socketWanted: false,
        _timer: null,
        _reconnect: null,
        _ws: null,
        _watchdog: null,
        _failures: 0,
        _reconnects: 0,
        _loading: false,
        _stopped: false,
        _channel: null,

        init() {
            this._onVisibility = () => {
                if (document.hidden) {
                    this.clearTimer();
                } else {
                    this.refresh();
                }
            };
            this._onOnline = () => this.refresh();

            const forcedOff = buildEnabled === false;
            const forcedOn = buildEnabled === true;
            this.demo = forcedOff || (!forcedOn && !this.serverEnabled);
            if (this.demo) {
                this.loaded = true;
                return;
            }

            document.addEventListener('visibilitychange', this._onVisibility);
            window.addEventListener('online', this._onOnline);
            this.$watch('open', (value) => {
                if (value) {
                    this.refresh();
                }
            });
            this.bootstrap();
        },

        destroy() {
            this._stopped = true;
            this.clearTimer();
            clearTimeout(this._reconnect);
            clearTimeout(this._watchdog);
            document.removeEventListener('visibilitychange', this._onVisibility);
            window.removeEventListener('online', this._onOnline);
            if (this._ws) {
                try {
                    this._ws.close();
                } catch (error) {
                    // ignore
                }
            }
        },

        async bootstrap() {
            let context;
            try {
                context = await pcnsRequest(`${this.base}/context`);
            } catch (error) {
                this.error = error.status === 403 ? 'No notification access.' : '';
                return;
            }
            if (!context || context.enabled === false) {
                // Server says PCNS is off (or the migration has not run): fall
                // back to the static demo list, exactly like a disabled build.
                this.demo = true;
                this.loaded = true;
                return;
            }
            this.canManage = Boolean(context.manage);
            this.socketWanted = Boolean(context.socket);
            await this.refresh();
            if (this.socketWanted) {
                this.connectSocket();
            }
        },

        clearTimer() {
            if (this._timer) {
                clearTimeout(this._timer);
                this._timer = null;
            }
        },

        schedule() {
            this.clearTimer();
            if (this._stopped || this.demo || document.hidden) {
                return;
            }
            const multiplier = Math.min(POLL_MAX_MULTIPLIER, 2 ** this._failures);
            this._timer = setTimeout(() => this.refresh(), POLL_MS * multiplier);
        },

        async refresh() {
            if (this.demo || this._stopped || this._loading) {
                return;
            }
            if (document.hidden) {
                this.clearTimer();
                return;
            }
            this._loading = true;
            try {
                const [page, count] = await Promise.all([
                    pcnsRequest(`${this.base}/inbox?limit=5`),
                    pcnsRequest(`${this.base}/inbox/unread-count`),
                ]);
                const rows = (page && Array.isArray(page.data) ? page.data : []).map(normalizeItem);
                this.items = rows;
                this.unread = Number((count && count.data && count.data.unread) || 0);
                this.loaded = true;
                this.error = '';
                this._failures = 0;
            } catch (error) {
                this.error = error.status === 403 ? 'No notification access.' : 'Notifications unavailable.';
                this._failures = Math.min(this._failures + 1, 4);
            } finally {
                this._loading = false;
                this.schedule();
            }
        },

        lang() {
            return (document.documentElement.lang || '').toLowerCase().startsWith('bn') ? 'bn' : 'en';
        },

        text(value) {
            if (!value) {
                return '';
            }
            const lang = this.lang();
            return value[lang] || value.en || '';
        },

        priorityLabel(priority) {
            const labels = {
                critical: { en: 'Critical', bn: 'জরুরি' },
                high: { en: 'High', bn: 'উচ্চ' },
                normal: { en: 'Normal', bn: 'সাধারণ' },
                low: { en: 'Low', bn: 'কম' },
            };
            const entry = labels[priority] || { en: priority, bn: priority };
            return entry[this.lang()] || entry.en;
        },

        async markRead(item) {
            if (this.demo || !item || item.id <= 0) {
                return;
            }
            try {
                await pcnsRequest(`${this.base}/inbox/${item.id}/read`, { method: 'PATCH' });
            } catch (error) {
                toast('danger', 'Could not update notifications. Please try again.');
            }
            this.refresh();
        },

        async markAll() {
            if (this.demo || this.busy) {
                return;
            }
            this.busy = true;
            try {
                await pcnsRequest(`${this.base}/inbox/read-all`, { method: 'POST', body: {} });
            } catch (error) {
                toast('danger', 'Could not update notifications. Please try again.');
            } finally {
                this.busy = false;
            }
            this.refresh();
        },

        async openItem(item) {
            if (this.demo || !item) {
                return;
            }
            if (item.unread) {
                try {
                    await pcnsRequest(`${this.base}/inbox/${item.id}/read`, { method: 'PATCH' });
                } catch (error) {
                    // Best effort: the deep link matters more than the read flag.
                }
            }
            if (!item.routeKey || !item.recordId) {
                this.refresh();
                return;
            }
            try {
                const query = new URLSearchParams({ route_key: item.routeKey, record_id: item.recordId });
                const resolved = await pcnsRequest(`${this.base}/inbox/resolve?${query.toString()}`);
                const path = resolved && typeof resolved.path === 'string' ? resolved.path : '';
                if (path.startsWith('/') && !path.startsWith('//')) {
                    window.location.assign(path);
                    return;
                }
                toast('danger', 'This notification link is not available.');
            } catch (error) {
                toast(
                    'danger',
                    error.status === 403
                        ? 'You no longer have access to this notification.'
                        : 'This notification link is not available.',
                );
            }
            this.refresh();
        },

        /* --- optional live hint: dependency-free Pusher protocol client --- */

        async connectSocket() {
            if (this._stopped || this.demo) {
                return;
            }
            try {
                const cfg = await pcnsRequest(`${this.base}/socket-token`);
                if (!cfg || !cfg.url || !cfg.key || !cfg.channel || !cfg.token || !cfg.user_id) {
                    throw new Error('PCNS socket credentials are incomplete');
                }
                const url = String(cfg.url);
                if (!/^wss:\/\//.test(url) && !/^ws:\/\/(localhost|127\.0\.0\.1):\d+$/.test(url)) {
                    throw new Error('PCNS socket URL is not allowed');
                }
                const ws = new WebSocket(
                    url.replace(/\/$/, '') +
                        '/app/' +
                        encodeURIComponent(cfg.key) +
                        '?protocol=7&client=pcns&version=1.0',
                );
                this._ws = ws;
                this._channel = cfg.channel;

                const arm = () => {
                    clearTimeout(this._watchdog);
                    this._watchdog = setTimeout(() => ws.close(), SOCKET_WATCHDOG_MS);
                };
                arm();

                ws.onclose = () => {
                    if (this._ws === ws) {
                        this._ws = null;
                        this.live = false;
                    }
                    if (!this._stopped && !this.demo) {
                        this.scheduleReconnect();
                    }
                };
                ws.onerror = () => ws.close();
                ws.onmessage = async (event) => {
                    if (this._stopped || ws !== this._ws) {
                        return;
                    }
                    arm();
                    try {
                        const message = JSON.parse(event.data);
                        if (message.event === 'pusher:connection_established') {
                            const established = JSON.parse(message.data);
                            const res = await pcnsRequest(`${this.base}/socket-authorize`, {
                                method: 'POST',
                                body: { socket_id: established.socket_id, token: cfg.token },
                            });
                            const auth = res && (res.auth || (res.data && res.data.auth));
                            if (ws.readyState === 1 && auth) {
                                ws.send(JSON.stringify({
                                    event: 'pusher:subscribe',
                                    data: { channel: cfg.channel, auth },
                                }));
                            }
                        } else if (message.event === 'pusher:ping') {
                            ws.send(JSON.stringify({ event: 'pusher:pong', data: {} }));
                        } else if (message.event === 'pusher:error') {
                            ws.close();
                        } else if (message.channel === cfg.channel) {
                            if (message.event === 'pusher_internal:subscription_succeeded') {
                                this._reconnects = 0;
                                this.live = true;
                                this.refresh();
                            }
                            if (message.event === 'inbox.changed') {
                                this.refresh();
                            }
                        }
                    } catch (error) {
                        ws.close();
                    }
                };
            } catch (error) {
                this.scheduleReconnect();
            }
        },

        scheduleReconnect() {
            if (this._stopped || this.demo) {
                return;
            }
            clearTimeout(this._reconnect);
            const delay = Math.min(RECONNECT_MAX_MS, RECONNECT_BASE_MS * 2 ** this._reconnects);
            this._reconnects = Math.min(this._reconnects + 1, 8);
            this._reconnect = setTimeout(() => this.connectSocket(), delay);
        },
    };
}

window.pcnsBell = pcnsBell;

// Also register as an Alpine data component when Alpine is around, so
// `x-data="pcnsBell"` works as well as `x-data="pcnsBell({...})"`.
document.addEventListener('alpine:init', () => {
    if (window.Alpine && typeof window.Alpine.data === 'function') {
        window.Alpine.data('pcnsBell', () => pcnsBell(window.pcnsBellConfig || {}));
    }
});

export { pcnsBell };
