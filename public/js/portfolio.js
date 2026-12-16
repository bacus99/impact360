/*
 * Impact360 - Application Health board renderer.
 * Reads the server-provided config from #uxc-pf-root[data-config], then renders
 * the severity breakdown, the Group by / Group order / Segment controls, a search
 * box, and the grouped + severity-segmented tiles. All text goes through
 * textContent (never innerHTML). Read-only; no network calls.
 */
(function () {
    'use strict';

    var root = document.getElementById('uxc-pf-root');
    if (!root) { return; }

    var cfg;
    try { cfg = JSON.parse(root.getAttribute('data-config') || '{}'); } catch (e) { return; }
    var apps = Array.isArray(cfg.apps) ? cfg.apps : [];
    var T = cfg.i18n || {};

    var LEVELS = ['crit', 'warn', 'ok', 'unknown'];
    var ICONS  = { crit: 'ti-flame', warn: 'ti-alert-triangle', ok: 'ti-check', unknown: 'ti-help-circle' };
    var CAP    = 8;   // healthy / no-data tiles shown per segment before "+N"

    // Data quality (can the record be trusted?) is a second signal next to health, never blended with it.
    var QLEVELS = ['red', 'orange', 'green', 'none'];
    var hasQ    = cfg.quality === true;
    function qlvl(a) { return (a.ql === 'red' || a.ql === 'orange' || a.ql === 'green') ? a.ql : 'none'; }

    var state = { groupBy: 'env', order: 'asc', segment: 'severity', q: '', qual: 'all' };
    var expanded = {};   // 'group|level' → true

    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) { n.className = cls; }
        if (text !== undefined && text !== null) { n.textContent = text; }
        return n;
    }
    function lvl(a) { return LEVELS.indexOf(a.level) >= 0 ? a.level : 'unknown'; }
    function fmt(s, a, b) { return String(s).replace('%1$d', a).replace('%2$d', b).replace('%d', a); }

    // ── Severity breakdown ──────────────────────────────────────────────────
    function renderBreakdown() {
        var box = document.getElementById('uxc-pf-breakdown');
        if (!box) { return; }
        box.textContent = '';
        var counts = { crit: 0, warn: 0, ok: 0, unknown: 0 };
        apps.forEach(function (a) { counts[lvl(a)]++; });
        var total = apps.length || 1;
        LEVELS.forEach(function (l) {
            var chip = el('span', 'uxc-pf-chip uxc-pf-' + l);
            chip.appendChild(el('i', 'ti ' + ICONS[l]));
            chip.appendChild(el('span', '', T[l] + ' '));
            chip.appendChild(el('strong', '', counts[l] + ' (' + (Math.round(1000 * counts[l] / total) / 10) + '%)'));
            box.appendChild(chip);
        });
        if (hasQ) {
            var qc = { red: 0, orange: 0, green: 0, none: 0 };
            apps.forEach(function (a) { qc[qlvl(a)]++; });
            box.appendChild(el('span', 'uxc-pf-sep'));
            box.appendChild(el('span', 'uxc-pf-muted', T.quality));
            QLEVELS.forEach(function (l) {
                var chip = el('span', 'uxc-pf-chip uxc-pf-q-' + l);
                chip.title = T.qTipHint || '';
                chip.appendChild(el('span', '', (l === 'none' ? T.qnone : T[l]) + ' '));
                chip.appendChild(el('strong', '', qc[l] + ' (' + (Math.round(1000 * qc[l] / total) / 10) + '%)'));
                box.appendChild(chip);
            });
        }
    }

    // ── Controls ────────────────────────────────────────────────────────────
    function select(label, opts, key) {
        var wrap = el('label', 'uxc-pf-ctl');
        wrap.appendChild(el('span', 'uxc-pf-muted', label));
        var s = el('select', 'form-select form-select-sm');
        opts.forEach(function (o) {
            var op = el('option', '', o[1]);
            op.value = o[0];
            if (state[key] === o[0]) { op.selected = true; }
            s.appendChild(op);
        });
        s.addEventListener('change', function () { state[key] = s.value; expanded = {}; renderBoard(); });
        wrap.appendChild(s);
        return wrap;
    }

    function renderControls(host) {
        host.textContent = '';
        host.appendChild(select(T.groupBy, [['env', T.env], ['type', T.type], ['entity', T.entity], ['none', T.none]], 'groupBy'));
        host.appendChild(select(T.groupOrder, [['asc', T.asc], ['desc', T.desc]], 'order'));
        host.appendChild(select(T.segmentBy, [['severity', T.severity], ['none', T.none]], 'segment'));
        if (hasQ) {
            host.appendChild(select(T.quality, [['all', T.qAll], ['red', T.red], ['orange', T.orange], ['green', T.green], ['none', T.qnone]], 'qual'));
        }
        var q = el('input', 'form-control form-control-sm uxc-pf-search');
        q.type = 'search';
        q.placeholder = T.search || '';
        q.value = state.q;
        q.addEventListener('input', function () { state.q = q.value; renderBoard(true); });
        host.appendChild(q);
    }

    // ── Tiles ───────────────────────────────────────────────────────────────
    function tile(a) {
        var l = lvl(a);
        var t = el('a', 'uxc-pf-tile uxc-pf-' + l);
        t.href = String(cfg.url || '#').replace('__ID__', encodeURIComponent(a.id));
        t.appendChild(el('span', 'uxc-pf-tile-name', a.name));
        var tip = a.name + ' — ' + T[l];
        if (a.total > 0) { tip += '\n' + fmt(T.degraded, a.degraded, a.total) + '\n' + (T.degradedTip || ''); }
        if (a.deps_degraded > 0) {
            tip += '\n' + (a.deps_degraded === 1 ? T.depOne : fmt(T.depMany, a.deps_degraded));
        }
        if (hasQ) {
            var ql = qlvl(a);
            var scored = a.q !== null && a.q !== undefined;
            tip += '\n' + T.quality + ': ' + (scored ? a.q + '% (' + T[ql] + ')' : T.qnone);
            if (a.qt) { tip += '\n' + a.qt; }
            if (scored) { t.appendChild(el('span', 'uxc-pf-qb uxc-pf-q-' + ql, String(a.q))); }
        }
        t.title = tip;
        if (a.deps_degraded > 0) {
            t.appendChild(el('i', 'ti ti-link uxc-pf-tile-dep'));
        }
        return t;
    }

    function segment(key, l, list) {
        var row = el('div', 'uxc-pf-seg');
        var badge = el('span', 'uxc-pf-badge uxc-pf-' + l, '');
        if (l) {
            badge.appendChild(el('i', 'ti ' + ICONS[l]));
            badge.title = T[l];
        }
        row.appendChild(badge);
        var tiles = el('div', 'uxc-pf-tiles');
        var capped = (l === 'ok' || l === 'unknown' || !l) && list.length > CAP && !expanded[key];
        (capped ? list.slice(0, CAP - 1) : list).forEach(function (a) { tiles.appendChild(tile(a)); });
        if (capped) {
            var more = el('button', 'uxc-pf-more', '+' + (list.length - (CAP - 1)));
            more.type = 'button';
            more.addEventListener('click', function () { expanded[key] = true; renderBoard(true); });
            tiles.appendChild(more);
        } else if (expanded[key]) {
            var less = el('button', 'uxc-pf-more', '−');
            less.type = 'button';
            less.title = T.less || '';
            less.addEventListener('click', function () { expanded[key] = false; renderBoard(true); });
            tiles.appendChild(less);
        }
        row.appendChild(tiles);
        return row;
    }

    // ── Board ───────────────────────────────────────────────────────────────
    var controls = el('div', 'uxc-pf-controls');
    var board = el('div', 'uxc-pf-board');
    root.appendChild(controls);
    root.appendChild(board);
    var firstControls = true;

    function renderBoard(keepControls) {
        if (!keepControls || firstControls) { renderControls(controls); firstControls = false; }
        board.textContent = '';

        var needle = state.q.trim().toLowerCase();
        var list = apps.filter(function (a) {
            return (!needle || a.name.toLowerCase().indexOf(needle) >= 0)
                && (!hasQ || state.qual === 'all' || qlvl(a) === state.qual);
        });
        if (list.length === 0) {
            board.appendChild(el('div', 'uxc-pf-empty', T.noMatch));
            return;
        }

        // Group
        var groups = {};
        list.forEach(function (a) {
            var g = state.groupBy === 'none' ? '' : (a[state.groupBy] || '');
            (groups[g] = groups[g] || []).push(a);
        });
        var names = Object.keys(groups).sort(function (x, y) {
            if (x === '' && y !== '') { return 1; }     // "Not set" always last
            if (y === '' && x !== '') { return -1; }
            var c = x.localeCompare(y, undefined, { numeric: true, sensitivity: 'base' });
            return state.order === 'desc' ? -c : c;
        });

        names.forEach(function (g) {
            var items = groups[g];
            var sec = el('section', 'uxc-pf-group');
            if (state.groupBy !== 'none') {
                sec.appendChild(el('h3', 'uxc-pf-group-title', (g === '' ? T.notSet : g) + ' (' + items.length + ')'));
            }
            items.sort(function (a, b) { return a.name.localeCompare(b.name, undefined, { sensitivity: 'base' }); });

            if (state.segment === 'severity') {
                LEVELS.forEach(function (l) {
                    var part = items.filter(function (a) { return lvl(a) === l; });
                    if (part.length) { sec.appendChild(segment(g + '|' + l, l, part)); }
                });
            } else {
                // Unsegmented: worst-first in one flowing run of tiles.
                items.sort(function (a, b) { return LEVELS.indexOf(lvl(a)) - LEVELS.indexOf(lvl(b)); });
                sec.appendChild(segment(g + '|*', '', items));
            }
            board.appendChild(sec);
        });
    }

    renderBreakdown();
    renderBoard();
})();
