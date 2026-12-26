/*
 * Back button and «زرتها مؤخراً» for the dashboard (client request 2026-11-10).
 * Screens are never listed here: every entry points at a button or link already on the page, so a user can only reach what the
 * sidebar and the department page already show them, and opening an entry runs that same button (with its data loading).
 */
(function () {
    var MAX_RECENT = 6;
    var MAX_HISTORY = 30;
    var SECTION_IN_CLICK = /currentSection\s*=\s*'([a-z_]+)'/;
    // service pages that open inside the dashboard frame instead of replacing the dashboard
    var FRAMED = /^\/(marks|results|rounds|releases|appeals|enrollment-changes|enrollment-status|rollover|teachers|books|videos|digital-books|warehouse|tasks)(\/|\?|$)/;

    function app() { return window.Alpine.$data(document.documentElement); }
    function navButtons() { return document.querySelectorAll('aside button, [data-studies-hub-body] button'); }
    function navLinks() { return document.querySelectorAll('aside a[href^="/"], [data-studies-hub-body] a[href^="/"]'); }

    function sectionOf(el) {
        if (el.dataset.acNav) { return el.dataset.acNav; }
        var m = SECTION_IN_CLICK.exec(el.getAttribute('@click') || '');
        return m ? m[1] : null;
    }
    function labelOf(el) {
        var span = el.querySelector('span.truncate');
        return ((span && span.textContent) || el.getAttribute('title') || el.textContent || '').replace(/\s+/g, ' ').trim();
    }
    function findSection(key) {
        var list = navButtons();
        for (var i = 0; i < list.length; i++) {
            if (sectionOf(list[i]) === key && !list[i].disabled) { return list[i]; }
        }
        return null;
    }
    function findLink(href) {
        var list = navLinks();
        for (var i = 0; i < list.length; i++) {
            if (list[i].getAttribute('href') === href) { return list[i]; }
        }
        return null;
    }
    function read(storage, key) {
        try { return JSON.parse(storage.getItem(key) || '[]'); } catch (e) { return []; }
    }
    function write(storage, key, value) {
        try { storage.setItem(key, JSON.stringify(value)); } catch (e) { /* private mode: the buttons simply start empty next time */ }
    }

    function openInFrame(href, label) {
        var frame = window.Alpine.store('frame');
        frame.url = href;
        frame.title = label || '';
        app().currentSection = 'service_frame';
    }

    /** The service page named in the address bar (/?section=service_frame&open=/teachers/list): a direct link or a reload lands on it. */
    function framedPageInAddress() {
        var q = new URLSearchParams(window.location.search);
        if (q.get('section') !== 'service_frame') { return ''; }
        var path = q.get('open') || '';
        if (FRAMED.test(path)) { return path; }
        window.history.replaceState(null, '', '/'); // nothing to show: open the dashboard instead of an empty frame
        window.dashBoot.initialSection = 'dashboard';
        return '';
    }

    document.addEventListener('alpine:init', function () {
        window.Alpine.store('frame', { url: framedPageInAddress(), shown: '', title: '' });
        window.Alpine.store('nav', {
            history: [],
            recent: [],
            storageKey: 'iiis_recent',
            last: null,
            skipNext: false,

            start: function () {
                var box = document.querySelector('[data-nav-recent]');
                if (box && box.dataset.user) { this.storageKey = 'iiis_recent_' + box.dataset.user; }
                this.recent = read(window.localStorage, this.storageKey);
                this.history = read(window.sessionStorage, 'iiis_nav_history');
                var self = this;
                window.Alpine.effect(function () { self.onSection(app().currentSection); });
                window.Alpine.effect(function () {
                    var url = window.Alpine.store('frame').url;
                    if (app().currentSection === 'service_frame' && url) {
                        window.history.replaceState(null, '', '/?section=service_frame&open=' + encodeURIComponent(url));
                    } else if (/[?&]section=service_frame/.test(window.location.search)) {
                        window.history.replaceState(null, '', '/');
                    }
                });
                document.addEventListener('click', function (event) {
                    var link = event.target.closest && event.target.closest('aside a[href^="/"], [data-studies-hub-body] a[href^="/"]');
                    if (!link) { return; }
                    var href = link.getAttribute('href');
                    self.remember({ kind: 'url', key: href, label: labelOf(link) });
                    // a plain click opens the service inside the dashboard; ctrl/middle click still opens a new tab
                    if (FRAMED.test(href) && event.button === 0 && !event.ctrlKey && !event.metaKey && !event.shiftKey) {
                        event.preventDefault();
                        openInFrame(href, labelOf(link));
                    }
                }, true);
                window.addEventListener('message', function (event) {
                    var d = event.data;
                    if (event.origin !== window.location.origin || !d || d.type !== 'iiis-service-page') { return; }
                    var frame = window.Alpine.store('frame');
                    if (d.title) { frame.title = d.title; }
                    // the page is already on display: `shown` keeps the frame from loading it a second time
                    if (d.path && FRAMED.test(d.path)) { frame.shown = d.path; frame.url = d.path; }
                });
            },

            onSection: function (section) {
                if (this.last !== null && this.last !== section) {
                    if (this.skipNext) {
                        this.skipNext = false;
                    } else {
                        this.history = this.history.concat([this.last]).slice(-MAX_HISTORY);
                        write(window.sessionStorage, 'iiis_nav_history', this.history);
                    }
                }
                this.last = section;
                if (section === 'dashboard') { return; }
                var self = this;
                // the department page moves its buttons after the first paint
                setTimeout(function () {
                    var el = findSection(section);
                    if (el) { self.remember({ kind: 'section', key: section, label: labelOf(el) }); }
                }, 0);
            },

            remember: function (entry) {
                if (!entry.label) { return; }
                this.recent = [entry].concat(this.recent.filter(function (r) { return r.key !== entry.key; })).slice(0, MAX_RECENT + 1);
                write(window.localStorage, this.storageKey, this.recent);
            },

            /** Only what this user can still open, and never the screen already on display. */
            visible: function () {
                var current = app().currentSection;
                return this.recent.filter(function (r) {
                    if (r.kind === 'url') { return !!findLink(r.key); }
                    return r.key !== current && !!findSection(r.key);
                }).slice(0, MAX_RECENT);
            },

            open: function (entry) {
                if (entry.kind === 'url') {
                    if (FRAMED.test(entry.key)) { openInFrame(entry.key, entry.label); } else { window.location.href = entry.key; }
                    return;
                }
                var el = findSection(entry.key);
                if (el) { el.click(); }
            },

            back: function () {
                while (this.history.length) {
                    var key = this.history[this.history.length - 1];
                    this.history = this.history.slice(0, -1);
                    write(window.sessionStorage, 'iiis_nav_history', this.history);
                    var el = findSection(key);
                    if (el || key === 'dashboard') {
                        this.skipNext = true;
                        if (el) { el.click(); } else { app().currentSection = key; }
                        return;
                    }
                }
            }
        });
    });

    document.addEventListener('alpine:initialized', function () {
        window.Alpine.store('nav').start();
    });
})();
