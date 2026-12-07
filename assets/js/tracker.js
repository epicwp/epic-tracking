(function () {
    'use strict';

    var SESSION_COOKIE = 'epictr_session';
    var SESSION_TIMEOUT_MS = 30 * 60 * 1000;
    var UTM_KEYS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'];

    function generateUUID() {
        return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
            var r = (Math.random() * 16) | 0;
            var v = c === 'x' ? r : (r & 0x3) | 0x8;
            return v.toString(16);
        });
    }

    function parseUtm(search) {
        var utm = {};
        var params = null;
        try {
            params = new URLSearchParams(search || '');
        } catch (e) {
            params = null;
        }
        UTM_KEYS.forEach(function (key) {
            utm[key] = params ? (params.get(key) || '').trim().substring(0, 255) : '';
        });
        return utm;
    }

    function hasUtm(utm) {
        return UTM_KEYS.some(function (key) {
            return !!utm[key];
        });
    }

    function utmDiffers(a, b) {
        return UTM_KEYS.some(function (key) {
            return (a[key] || '') !== (b[key] || '');
        });
    }

    function decideSession(state, utm, nowMs, newId) {
        var expired = !state || nowMs - state.t > SESSION_TIMEOUT_MS;
        if (expired || (hasUtm(utm) && utmDiffers(utm, state.u || {}))) {
            return { id: newId(), t: nowMs, u: utm, isNew: true };
        }
        return { id: state.id, t: nowMs, u: state.u, isNew: false };
    }

    function serializeState(state) {
        return encodeURIComponent(JSON.stringify({ id: state.id, t: state.t, u: state.u }));
    }

    function parseState(cookieValue) {
        try {
            var state = JSON.parse(decodeURIComponent(cookieValue));
            if (!state || !state.id || typeof state.t !== 'number' || isNaN(state.t)) return null;
            return { id: state.id, t: state.t, u: state.u || {} };
        } catch (e) {
            return null;
        }
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = {
            parseUtm: parseUtm,
            hasUtm: hasUtm,
            decideSession: decideSession,
            serializeState: serializeState,
            parseState: parseState
        };
    }

    if (typeof epictrConfig === 'undefined') return;

    var COOKIE_NAME = 'epictr_visitor_id';
    var COOKIE_DAYS = 365;

    function getVisitorId() {
        var match = document.cookie.match(new RegExp('(^| )' + COOKIE_NAME + '=([^;]+)'));
        if (match) return match[2];

        var id = generateUUID();
        var expires = new Date(Date.now() + COOKIE_DAYS * 864e5).toUTCString();
        document.cookie = COOKIE_NAME + '=' + id + '; expires=' + expires + '; path=/; SameSite=Lax';
        return id;
    }

    function sendBeacon(action, data) {
        var formData = new FormData();
        formData.append('action', action);
        for (var key in data) {
            formData.append(key, data[key]);
        }

        if (navigator.sendBeacon) {
            navigator.sendBeacon(epictrConfig.ajaxUrl, formData);
        } else {
            var xhr = new XMLHttpRequest();
            xhr.open('POST', epictrConfig.ajaxUrl, true);
            xhr.send(formData);
        }
    }

    function readSession() {
        var match = document.cookie.match(new RegExp('(^| )' + SESSION_COOKIE + '=([^;]+)'));
        return match ? parseState(match[2]) : null;
    }

    function writeSession(state) {
        document.cookie = SESSION_COOKIE + '=' + serializeState(state) + '; path=/; SameSite=Lax';
    }

    // Read -> decide -> write. Returns the session, or null when the cookie
    // did not persist (cookies blocked), so hits are stored without a session.
    function touchSession(utm) {
        var session = decideSession(readSession(), utm, Date.now(), generateUUID);
        writeSession(session);
        var stored = readSession();
        return stored && stored.id === session.id ? session : null;
    }

    // --- Init ---
    var visitorId = getVisitorId();
    var session = touchSession(parseUtm(window.location.search));

    // Track page visit
    var visitData = {
        visitor_id: visitorId,
        page_url: epictrConfig.pageUrl,
        referrer: document.referrer || '',
    };
    if (session) {
        visitData.session_id = session.id;
        UTM_KEYS.forEach(function (key) {
            visitData[key] = session.u[key] || '';
        });
    }
    sendBeacon('epictr_track_visit', visitData);

    // Bind configured events
    if (epictrConfig.events && epictrConfig.events.length > 0) {
        // Set data-epictr-id on matched elements
        epictrConfig.events.forEach(function (evt) {
            var el = document.querySelector(evt.selector);
            if (el) {
                el.setAttribute('data-epictr-id', evt.id);
            }
        });

        // Single delegated click listener
        document.addEventListener('click', function (e) {
            var target = e.target.closest('[data-epictr-id]');
            if (!target) return;

            var current = touchSession(parseUtm(''));
            var eventData = {
                event_id: target.getAttribute('data-epictr-id'),
                visitor_id: visitorId,
                page_url: epictrConfig.pageUrl,
            };
            if (current) eventData.session_id = current.id;

            sendBeacon('epictr_track_event', eventData);
        });
    }
})();
