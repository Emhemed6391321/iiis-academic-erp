/*
 * Back button and «زرتها مؤخراً» for the dashboard (client request 2026-11-10).
 * Screens are never listed here: every entry points at a button or link already on the page, so a user can only reach what the
 * sidebar and the department page already show them, and opening an entry runs that same button (with its data loading).
 */
(function () {
    var MAX_RECENT = 6;
    var MAX_HISTORY = 30;
    var SECTION_IN_CLICK = /currentSection\s*=\s*'([a-z_]+)'/;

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

    document.addEventListener('alpine:init', function () {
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
                document.addEventListener('click', function (event) {
                    var link = event.target.closest && event.target.closest('aside a[href^="/"], [data-studies-hub-body] a[href^="/"]');
                    if (link) { self.remember({ kind: 'url', key: link.getAttribute('href'), label: labelOf(link) }); }
                }, true);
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
                if (entry.kind === 'url') { window.location.href = entry.key; return; }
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
