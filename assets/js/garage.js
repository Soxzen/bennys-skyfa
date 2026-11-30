/* =============================================================================
   Site Benny's — Page Garage (tableau de dispatch + pointeuse)
   - état lu dans #garage-state, puis rafraîchi toutes les quelques secondes
     (garage/api.php) ; les chronos tournent à la seconde côté navigateur ;
   - pastilles : clic / toucher = menu d'actions ; glisser-déposer à la souris,
     ou appui long puis glisser au doigt ;
   - glisser vers « Hors service » demande confirmation (et un motif pour
     le service de quelqu'un d'autre) ;
   - petites actions : message « Action faite · Annuler ».
   Aucun innerHTML avec des données : tout est construit avec textContent.
   ============================================================================= */
(function () {
    'use strict';

    var root = document.querySelector('[data-garage]');
    if (!root) { return; }

    var API = root.getAttribute('data-api');
    var CSRF = root.getAttribute('data-csrf');
    var POINTAGES = root.getAttribute('data-pointages');

    var ZONE_COLORS = { workshop: '#2FBF71', intervention: '#3B82F6', high_rank: '#9B6BEA', stand: '#F5A524', other: '#8A8A93' };
    var FALLBACK_AVATAR = 'https://cdn.discordapp.com/embed/avatars/0.png';

    var state = null;
    var offset = 0;           // heure serveur − heure navigateur (secondes)
    var hold = 0;             // > 0 : ne pas redessiner (menu ouvert, glisser en cours)
    var pendingRender = false;
    var showOffList = false;
    var editingRadio = false;
    var pollTimer = null;
    var offline = false;
    var busy = false;
    var expiryTriggered = false;

    var $ = function (sel) { return root.querySelector(sel); };
    var meBox = $('[data-me]');
    var statsBox = $('[data-stats]');
    var zonesBox = $('[data-zones]');
    var standsBox = $('[data-stands]');
    var offBox = $('[data-off]');
    var expectedBox = $('[data-expected]');
    var menu = $('[data-menu]');
    var toastBox = $('[data-toast]');

    // -------------------------------------------------------------------------
    // Outils
    // -------------------------------------------------------------------------
    function el(tag, attrs, children) {
        var node = document.createElement(tag);
        if (attrs) {
            Object.keys(attrs).forEach(function (k) {
                var v = attrs[k];
                if (v === null || v === undefined || v === false) { return; }
                if (k === 'text') { node.textContent = v; }
                else if (k === 'class') { node.className = v; }
                else if (k === 'style') { node.setAttribute('style', v); }
                else if (k.indexOf('on') === 0) { node.addEventListener(k.slice(2), v); }
                else { node.setAttribute(k, v === true ? '' : String(v)); }
            });
        }
        (children || []).forEach(function (c) {
            if (c === null || c === undefined || c === false) { return; }
            node.appendChild(typeof c === 'string' ? document.createTextNode(c) : c);
        });
        return node;
    }

    function nowS() { return Date.now() / 1000 + offset; }
    function pad(n) { return (n < 10 ? '0' : '') + n; }

    function fmtClock(sec) {
        sec = Math.max(0, Math.floor(sec));
        return Math.floor(sec / 3600) + ':' + pad(Math.floor(sec % 3600 / 60)) + ':' + pad(sec % 60);
    }
    function fmtShort(sec) {
        sec = Math.max(0, Math.floor(sec));
        return pad(Math.floor(sec / 60)) + ':' + pad(sec % 60);
    }
    function fmtMinutes(sec) {
        var m = Math.max(0, Math.floor(sec / 60));
        var h = Math.floor(m / 60);
        m = m % 60;
        if (h === 0) { return m + ' min'; }
        return m === 0 ? h + ' h' : h + ' h ' + pad(m);
    }

    function person(cid) { return state.people[cid] || null; }
    function worked(p) { return (p.pause || nowS()) - p.started - p.paused; }
    function zoneById(id) {
        for (var i = 0; i < state.zones.length; i++) { if (state.zones[i].id === id) { return state.zones[i]; } }
        return null;
    }
    function myPerson() { return state.me ? person(state.me.cid) : null; }

    function avatar(p, size) {
        var wrap = el('span', { class: 'g-av', style: 'width:' + size + 'px;height:' + size + 'px;--ring:' + (p.color || '#6b7280') });
        var img = el('img', { src: p.avatar || FALLBACK_AVATAR, alt: '', width: size, height: size, loading: 'lazy', referrerpolicy: 'no-referrer' });
        img.addEventListener('error', function () {
            img.remove();
            wrap.appendChild(el('span', { class: 'g-ini', text: p.ini }));
        });
        wrap.appendChild(img);
        return wrap;
    }

    // -------------------------------------------------------------------------
    // Dessin
    // -------------------------------------------------------------------------
    function setState(s) {
        state = s;
        offset = s.now - Date.now() / 1000;
        expiryTriggered = false;
        if (hold > 0) { pendingRender = true; } else { render(); }
        schedulePoll();
    }

    function release() {
        hold = Math.max(0, hold - 1);
        if (hold === 0 && pendingRender) { pendingRender = false; render(); }
    }

    function render() {
        renderMe();
        renderStats();
        renderZones();
        renderOff();
        renderExpected();
        renderCoverFoot();
        tick();
    }

    function renderMe() {
        meBox.textContent = '';
        var me = state.me;
        if (!me) {
            meBox.appendChild(el('div', { class: 'g-me-info' }, [
                el('span', { class: 'g-me-label', text: 'Pointeuse' }),
                el('span', { class: 'g-me-sub', text: 'Ton compte n\'a pas de personnage embauché : pas de pointage.' })
            ]));
            return;
        }
        var mine = myPerson();
        var zone = mine ? zoneById(mine.zone) : null;
        var label, dot;
        if (me.status === 'on') { label = 'Mon service' + (zone ? ' · ' + zone.name : ''); dot = 'on'; }
        else if (me.status === 'pause') { label = 'En pause'; dot = 'pause'; }
        else { label = 'Hors service'; dot = 'off'; }

        meBox.appendChild(el('div', { class: 'g-me-info' }, [
            el('span', { class: 'g-me-label' }, [el('span', { class: 'g-dot g-dot-' + dot }), label]),
            el('span', { class: 'g-me-clock', 'data-me-clock': true, text: me.status === 'off' ? '0:00:00' : '' }),
            el('span', { class: 'g-me-sub', 'data-me-sub': true })
        ]));

        if (!me.clock) {
            meBox.appendChild(el('span', { class: 'g-me-sub', text: 'Ton grade ne te permet pas de pointer.' }));
            return;
        }
        var actions = el('div', { class: 'g-me-actions' });
        if (me.status === 'off') {
            actions.appendChild(el('button', { type: 'button', class: 'g-btn g-btn-go', onclick: function () { post('clock_in'); }, text: 'Prendre le service' }));
        } else {
            if (me.status === 'pause') {
                actions.appendChild(el('button', { type: 'button', class: 'g-btn g-btn-go', onclick: function () { post('resume'); }, text: 'Reprendre' }));
            } else {
                actions.appendChild(el('button', { type: 'button', class: 'g-btn', onclick: function () { post('pause'); }, text: 'Pause' }));
            }
            actions.appendChild(el('button', { type: 'button', class: 'g-btn g-btn-stop', onclick: function () { post('clock_out'); }, text: 'Fin de service' }));
        }
        meBox.appendChild(actions);
    }

    function statTile(value, label, extra) {
        return el('div', { class: 'g-stat' + (extra ? ' ' + extra : '') }, [
            el('span', { class: 'g-stat-value', text: String(value) }),
            el('span', { class: 'g-stat-label', text: label })
        ]);
    }

    function renderStats() {
        statsBox.textContent = '';
        if (offline) {
            statsBox.appendChild(el('div', { class: 'g-offline', text: 'Connexion perdue · nouvel essai…' }));
        }
        statsBox.appendChild(statTile(state.stats.on, 'en service'));
        statsBox.appendChild(statTile(state.stats.intervention, 'en intervention'));
        statsBox.appendChild(statTile(state.stats.pause, 'en pause', state.stats.pause > 0 ? 'g-stat-pause' : ''));

        var radio = state.radio;
        if (editingRadio && radio.edit) {
            var input = el('input', { type: 'text', maxlength: 20, value: radio.value, 'aria-label': 'Fréquence radio', class: 'g-radio-input' });
            var form = el('form', { class: 'g-stat g-stat-radio g-radio-form', onsubmit: function (ev) {
                ev.preventDefault();
                editingRadio = false;
                release();
                post('radio', { value: input.value });
            } }, [
                input,
                el('div', { class: 'g-radio-actions' }, [
                    el('button', { type: 'submit', class: 'g-btn g-btn-small', text: 'OK' }),
                    el('button', { type: 'button', class: 'g-btn g-btn-small', text: 'Annuler', onclick: function () { editingRadio = false; release(); renderStats(); } })
                ])
            ]);
            input.addEventListener('keydown', function (ev) { if (ev.key === 'Escape') { editingRadio = false; release(); renderStats(); } });
            statsBox.appendChild(form);
            setTimeout(function () { input.focus(); input.select(); }, 0);
            return;
        }
        var tile = statTile(radio.value || '—', 'radio', 'g-stat-radio');
        if (radio.edit) {
            var btn = el('button', { type: 'button', class: 'g-stat g-stat-radio g-stat-btn', title: 'Modifier la fréquence radio', 'aria-label': 'Fréquence radio ' + (radio.value || 'non renseignée') + ', modifier', onclick: function () { editingRadio = true; hold++; renderStats(); } });
            while (tile.firstChild) { btn.appendChild(tile.firstChild); }
            tile = btn;
        }
        statsBox.appendChild(tile);
    }

    function pill(p, small) {
        var cls = 'g-pill' + (small ? ' g-pill-small' : '') + (p.pause ? ' is-paused' : '') + (p.mine ? ' is-mine' : '');
        var b = el('button', { type: 'button', class: cls, style: '--ring:' + (p.color || '#6b7280'), 'data-cid': p.cid, 'data-draggable': p.move ? '1' : null,
            'aria-label': p.name + ', ' + p.grade + (p.pause ? ', en pause' : '') + (p.move || p.end || p.correct ? ' : actions' : '') }, [
            avatar(p, small ? 24 : 30),
            el('span', { class: 'g-pill-name', text: p.name })
        ]);
        if (!small) {
            b.appendChild(el('span', { class: 'g-pill-pause', 'data-pause-cid': p.cid }));
            b.appendChild(el('span', { class: 'g-pill-time', 'data-chrono-cid': p.cid }));
        }
        return b;
    }

    function renderZones() {
        zonesBox.textContent = '';
        standsBox.textContent = '';
        state.zones.forEach(function (z) {
            var people = z.people.map(person).filter(Boolean);
            if (z.type === 'stand') {
                var photo = el('div', { class: 'g-stand-photo' });
                if (z.image) {
                    photo.appendChild(el('img', { src: z.image, alt: 'Photo du stand ' + z.name, loading: 'lazy', referrerpolicy: 'no-referrer' }));
                } else {
                    photo.appendChild(el('span', { class: 'g-stand-nophoto', text: 'Photo du stand' }));
                }
                var list = el('div', { class: 'g-stand-people' });
                people.forEach(function (p) { list.appendChild(pill(p, true)); });
                standsBox.appendChild(el('section', { class: 'g-stand', 'data-drop': z.id, 'aria-label': 'Stand ' + z.name }, [
                    photo,
                    el('div', { class: 'g-stand-body' }, [
                        el('div', { class: 'g-stand-head' }, [
                            el('h2', { class: 'g-title g-title-sm', text: z.name }),
                            el('span', { class: 'g-stand-state ' + (people.length ? 'is-open' : ''), text: people.length ? 'Ouvert' : 'Fermé' })
                        ]),
                        list
                    ])
                ]));
                return;
            }
            var body = el('div', { class: 'g-zone-list' });
            people.forEach(function (p) { body.appendChild(pill(p, false)); });
            if (!people.length) { body.appendChild(el('p', { class: 'g-empty', text: 'Personne' })); }
            zonesBox.appendChild(el('section', { class: 'g-zone', 'data-drop': z.id, 'aria-label': z.name }, [
                el('div', { class: 'g-zone-head' }, [
                    el('span', { class: 'g-zone-mark', style: 'background:' + (ZONE_COLORS[z.type] || ZONE_COLORS.other) }),
                    el('h2', { class: 'g-title', text: z.name }),
                    el('span', { class: 'g-zone-count', text: String(people.length) })
                ]),
                body
            ]));
        });
        if (!state.zones.length) {
            zonesBox.appendChild(el('p', { class: 'g-empty', text: 'Aucune zone : crée-les dans Réglages → Garage et pointeuse.' }));
        }
    }

    function renderOff() {
        offBox.textContent = '';
        offBox.setAttribute('data-drop', 'off');
        var off = state.off;
        var head = el('div', { class: 'g-off-head' }, [
            el('span', { class: 'g-off-title', text: 'Hors service' }),
            el('span', { class: 'g-zone-count', text: String(off.length) })
        ]);
        if (!showOffList) {
            var row = el('div', { class: 'g-off-avatars' });
            var max = 16;
            off.slice(0, max).forEach(function (p) {
                var a = avatar(p, 30);
                a.setAttribute('title', p.name);
                if (p.correct) {
                    row.appendChild(el('button', { type: 'button', class: 'g-off-av', 'data-off-cid': p.cid, 'aria-label': p.name + ' : pointages' }, [a]));
                } else {
                    a.setAttribute('role', 'img');
                    a.setAttribute('aria-label', p.name);
                    row.appendChild(a);
                }
            });
            if (off.length > max) { row.appendChild(el('span', { class: 'g-off-more', text: '+' + (off.length - max) })); }
            head.appendChild(row);
        }
        if (off.length) {
            head.appendChild(el('button', { type: 'button', class: 'g-btn g-btn-ghost g-off-toggle', 'aria-expanded': showOffList ? 'true' : 'false',
                text: showOffList ? 'Replier' : 'Afficher la liste', onclick: function () { showOffList = !showOffList; renderOff(); } }));
        }
        offBox.appendChild(head);
        if (showOffList) {
            var list = el('ul', { class: 'g-off-list' });
            off.forEach(function (p) {
                var content = [avatar(p, 28), el('span', { class: 'g-pill-name', text: p.name }), el('span', { class: 'g-off-grade', text: p.grade })];
                list.appendChild(el('li', null, [p.correct
                    ? el('button', { type: 'button', class: 'g-off-item', 'data-off-cid': p.cid }, content)
                    : el('span', { class: 'g-off-item' }, content)]));
            });
            offBox.appendChild(list);
        }
        if (!off.length) { offBox.appendChild(el('p', { class: 'g-empty', text: 'Tout le monde est en service.' })); }
    }

    function renderExpected() {
        expectedBox.textContent = '';
        if (!state.expected.length) {
            expectedBox.appendChild(el('p', { class: 'g-empty', text: 'Personne en attente sur le créneau en cours.' }));
            return;
        }
        var offById = {};
        state.off.forEach(function (p) { offById[p.cid] = p; });
        var list = el('ul', { class: 'g-expected' });
        state.expected.forEach(function (x) {
            var p = offById[x.cid];
            if (!p) { return; }
            var content = [
                avatar(p, 28),
                el('span', { class: 'g-exp-text' }, [
                    el('span', { class: 'g-pill-name', text: p.name }),
                    el('span', { class: 'g-off-grade', text: x.slot + (x.doneMinutes > 0 ? ' · déjà ' + fmtMinutes(x.doneMinutes * 60) : '') })
                ])
            ];
            list.appendChild(el('li', null, [p.correct
                ? el('button', { type: 'button', class: 'g-off-item', 'data-off-cid': p.cid }, content)
                : el('span', { class: 'g-off-item' }, content)]));
        });
        expectedBox.appendChild(list);
    }

    // Chronos à la seconde, sans tout redessiner.
    function tick() {
        if (!state) { return; }
        root.querySelectorAll('[data-chrono-cid]').forEach(function (node) {
            var p = person(node.getAttribute('data-chrono-cid'));
            if (p) { node.textContent = fmtClock(worked(p)); }
        });
        var needPoll = false;
        root.querySelectorAll('[data-pause-cid]').forEach(function (node) {
            var p = person(node.getAttribute('data-pause-cid'));
            if (!p || !p.pause) { node.textContent = ''; return; }
            var left = state.pauseTimeout - (nowS() - p.pause);
            if (left <= 0) { needPoll = true; }
            node.textContent = 'Pause ' + fmtShort(nowS() - p.pause);
        });
        var me = state.me;
        var clock = root.querySelector('[data-me-clock]');
        var sub = root.querySelector('[data-me-sub]');
        if (me && clock && sub) {
            var mine = myPerson();
            var week = me.weekSeconds;
            if (mine) {
                clock.textContent = fmtClock(worked(mine));
                if (!mine.pause) { week += Math.max(0, nowS() - state.now); }
                else {
                    var left = state.pauseTimeout - (nowS() - mine.pause);
                    if (left <= 0) { needPoll = true; }
                    sub.textContent = 'Fin automatique du service dans ' + fmtShort(left) + ' · cette semaine : ' + fmtMinutes(week);
                    return maybeExpire(needPoll);
                }
            }
            sub.textContent = 'Cette semaine : ' + fmtMinutes(week);
        }
        maybeExpire(needPoll);
    }

    function maybeExpire(needPoll) {
        if (needPoll && !expiryTriggered) { expiryTriggered = true; poll(); }
    }

    // -------------------------------------------------------------------------
    // Serveur
    // -------------------------------------------------------------------------
    function schedulePoll() {
        clearTimeout(pollTimer);
        pollTimer = setTimeout(poll, (state && state.poll ? state.poll : 5) * 1000);
    }

    function handleFailure(data) {
        if (data && data.reload) { setTimeout(function () { window.location.reload(); }, 1500); }
    }

    function poll() {
        clearTimeout(pollTimer);
        if (document.hidden) { pollTimer = setTimeout(poll, 15000); return; }
        fetch(API + '?action=state', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (offline) { offline = false; }
                if (data.ok) { setState(data.state); }
                else { toast(data.error, null, true); handleFailure(data); schedulePoll(); }
            })
            .catch(function () {
                offline = true;
                if (hold === 0) { renderStats(); }
                pollTimer = setTimeout(poll, 10000);
            });
    }

    function post(action, data) {
        if (busy) { return Promise.resolve(null); }
        busy = true;
        root.classList.add('is-busy');
        var body = new URLSearchParams();
        body.append('_csrf', CSRF);
        body.append('action', action);
        Object.keys(data || {}).forEach(function (k) { body.append(k, data[k]); });
        return fetch(API, { method: 'POST', credentials: 'same-origin', body: body, headers: { Accept: 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (res.state) { setState(res.state); }
                if (res.ok) { toast(res.message, res.undo); }
                else { toast(res.error, null, true); handleFailure(res); }
                return res;
            })
            .catch(function () { toast('Le serveur ne répond pas. Réessaie.', null, true); return null; })
            .then(function (res) { busy = false; root.classList.remove('is-busy'); return res; });
    }

    // -------------------------------------------------------------------------
    // Message « Action faite · Annuler »
    // -------------------------------------------------------------------------
    var toastTimer = null;
    function toast(message, undo, isError) {
        if (!message) { return; }
        clearTimeout(toastTimer);
        toastBox.hidden = false;
        toastBox.classList.toggle('is-error', !!isError);
        toastBox.querySelector('[data-toast-text]').textContent = message;
        var btn = toastBox.querySelector('[data-toast-undo]');
        btn.hidden = !undo;
        btn.onclick = undo ? function () {
            toastBox.hidden = true;
            var payload = Object.assign({}, undo);
            var act = payload.action;
            delete payload.action;
            post(act, payload);
        } : null;
        toastTimer = setTimeout(function () { toastBox.hidden = true; }, undo ? 8000 : 4500);
    }

    // -------------------------------------------------------------------------
    // Confirmation (fin de service)
    // -------------------------------------------------------------------------
    var dialog = $('[data-confirm]');
    function confirmEnd(p) {
        return new Promise(function (resolve) {
            var mine = p.mine;
            dialog.querySelector('[data-confirm-title]').textContent = mine ? 'Terminer ton service ?' : 'Terminer le service de ' + p.name + ' ?';
            dialog.querySelector('[data-confirm-text]').textContent = mine
                ? 'Ta pastille repasse hors service.'
                : 'Son service s\'arrête maintenant. C\'est une correction : elle est tracée dans le journal.';
            var reasonBox = dialog.querySelector('[data-confirm-reason]');
            var reason = reasonBox.querySelector('textarea');
            var error = dialog.querySelector('[data-confirm-error]');
            reasonBox.hidden = mine;
            reason.value = '';
            error.hidden = true;
            dialog.querySelector('[data-confirm-ok]').textContent = 'Terminer le service';
            var form = dialog.querySelector('form');
            function onSubmit(ev) {
                var ok = ev.submitter && ev.submitter.value === 'ok';
                if (ok && !mine && reason.value.trim().length < 3) {
                    ev.preventDefault();
                    error.textContent = 'Le motif est obligatoire.';
                    error.hidden = false;
                    reason.focus();
                }
            }
            function onClose() {
                form.removeEventListener('submit', onSubmit);
                dialog.removeEventListener('close', onClose);
                resolve(dialog.returnValue === 'ok' ? { reason: reason.value.trim() } : null);
            }
            form.addEventListener('submit', onSubmit);
            dialog.addEventListener('close', onClose);
            dialog.returnValue = '';
            dialog.showModal();
            if (!mine) { reason.focus(); }
        });
    }

    function endService(p) {
        hold++;
        confirmEnd(p).then(function (res) {
            release();
            if (!res) { return; }
            if (p.mine) { post('clock_out'); }
            else { post('end_for', { character_id: p.cid, reason: res.reason }); }
        });
    }

    // -------------------------------------------------------------------------
    // Menu d'une pastille
    // -------------------------------------------------------------------------
    var menuFor = null;
    var menuReturnFocus = null;

    function closeMenu() {
        if (menu.hidden) { return; }
        menu.hidden = true;
        menu.textContent = '';
        menuFor = null;
        document.removeEventListener('pointerdown', outsideMenu, true);
        if (menuReturnFocus && document.contains(menuReturnFocus)) { menuReturnFocus.focus(); }
        release();
    }

    function outsideMenu(ev) {
        if (!menu.contains(ev.target)) { closeMenu(); }
    }

    function openMenu(p, anchor, onDuty) {
        if (!menu.hidden) { closeMenu(); }
        hold++;
        menuFor = p.cid;
        menuReturnFocus = anchor;
        menu.textContent = '';
        menu.appendChild(el('div', { class: 'g-menu-head' }, [avatar(p, 34), el('div', null, [
            el('strong', { text: p.name }), el('span', { class: 'g-off-grade', text: p.grade })
        ])]));
        var any = false;
        if (onDuty && p.move) {
            var current = p.zone;
            var moves = el('div', { class: 'g-menu-zones', role: 'group', 'aria-label': 'Déplacer vers' });
            state.zones.forEach(function (z) {
                if (z.id === current) { return; }
                moves.appendChild(el('button', { type: 'button', class: 'g-btn g-btn-small', text: z.name, onclick: function () {
                    closeMenu();
                    post('move', { character_id: p.cid, zone_id: z.id });
                } }));
            });
            if (moves.childNodes.length) {
                menu.appendChild(el('p', { class: 'g-menu-label', text: 'Déplacer vers' }));
                menu.appendChild(moves);
                any = true;
            }
        }
        if (onDuty && p.end) {
            menu.appendChild(el('button', { type: 'button', class: 'g-btn g-btn-stop g-menu-wide', text: p.mine ? 'Terminer mon service' : 'Terminer le service…', onclick: function () {
                closeMenu();
                endService(p);
            } }));
            any = true;
        }
        if (p.correct) {
            menu.appendChild(el('a', { class: 'g-btn g-btn-ghost g-menu-wide', href: POINTAGES + p.cid, text: 'Pointages et corrections' }));
            any = true;
        }
        if (!any) { menu.appendChild(el('p', { class: 'g-hint', text: 'Aucune action possible sur cette pastille.' })); }
        menu.appendChild(el('button', { type: 'button', class: 'g-menu-close', 'aria-label': 'Fermer', text: '×', onclick: closeMenu }));

        menu.hidden = false;
        // Position : sous la pastille (en feuille du bas sur téléphone, via CSS).
        var r = anchor.getBoundingClientRect();
        var w = menu.offsetWidth;
        var left = Math.min(Math.max(8, r.left), window.innerWidth - w - 8);
        var top = r.bottom + 6;
        if (top + menu.offsetHeight > window.innerHeight - 8) { top = Math.max(8, r.top - menu.offsetHeight - 6); }
        menu.style.left = left + 'px';
        menu.style.top = top + 'px';
        var first = menu.querySelector('button, a');
        if (first) { first.focus(); }
        setTimeout(function () { document.addEventListener('pointerdown', outsideMenu, true); }, 0);
    }

    document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape' && !menu.hidden) { ev.stopPropagation(); closeMenu(); }
    }, true);

    // -------------------------------------------------------------------------
    // Glisser-déposer (souris : tout de suite ; doigt : appui long)
    // -------------------------------------------------------------------------
    var drag = null;          // { p, node, ghost, x0, y0, started, timer, type, target }
    var suppressClick = false;

    function dropTargetAt(x, y) {
        var node = document.elementFromPoint(x, y);
        return node ? node.closest('[data-drop]') : null;
    }

    function beginDrag() {
        if (!drag || drag.started) { return; }
        drag.started = true;
        hold++;
        closeMenu();
        var r = drag.node.getBoundingClientRect();
        drag.dx = drag.x0 - r.left;
        drag.dy = drag.y0 - r.top;
        drag.ghost = drag.node.cloneNode(true);
        drag.ghost.classList.add('g-ghost');
        drag.ghost.style.width = r.width + 'px';
        document.body.appendChild(drag.ghost);
        drag.node.classList.add('is-dragging');
        root.classList.add('is-dragging');
        moveGhost(drag.x0, drag.y0);
        if (navigator.vibrate && drag.type === 'touch') { try { navigator.vibrate(15); } catch (e) { /* ignoré */ } }
    }

    function moveGhost(x, y) {
        drag.ghost.style.transform = 'translate(' + (x - drag.dx) + 'px,' + (y - drag.dy) + 'px)';
        var t = dropTargetAt(x, y);
        if (t !== drag.target) {
            if (drag.target) { drag.target.classList.remove('is-over'); }
            drag.target = t;
            if (t) { t.classList.add('is-over'); }
        }
    }

    function finishDrag(cancelled) {
        if (!drag) { return; }
        clearTimeout(drag.timer);
        var d = drag;
        drag = null;
        if (!d.started) { return; }
        suppressClick = true;
        setTimeout(function () { suppressClick = false; }, 50);
        if (d.ghost) { d.ghost.remove(); }
        if (d.target) { d.target.classList.remove('is-over'); }
        d.node.classList.remove('is-dragging');
        root.classList.remove('is-dragging');
        var target = cancelled ? null : d.target;
        if (target) {
            var where = target.getAttribute('data-drop');
            if (where === 'off') {
                if (d.p.end) { release(); endService(d.p); return; }
                toast('Tu ne peux pas terminer le service de ' + d.p.name + '.', null, true);
            } else if (Number(where) !== d.p.zone) {
                release();
                post('move', { character_id: d.p.cid, zone_id: Number(where) });
                return;
            }
        }
        release();
    }

    root.addEventListener('pointerdown', function (ev) {
        if (ev.button !== 0 || drag) { return; }
        var node = ev.target.closest('.g-pill[data-draggable]');
        if (!node) { return; }
        var p = person(node.getAttribute('data-cid'));
        if (!p) { return; }
        drag = { p: p, node: node, x0: ev.clientX, y0: ev.clientY, started: false, type: ev.pointerType, target: null, id: ev.pointerId };
        if (ev.pointerType === 'touch') {
            drag.timer = setTimeout(beginDrag, 350);
        }
    });

    window.addEventListener('pointermove', function (ev) {
        if (!drag || ev.pointerId !== drag.id) { return; }
        var moved = Math.abs(ev.clientX - drag.x0) + Math.abs(ev.clientY - drag.y0);
        if (!drag.started) {
            if (drag.type === 'touch') {
                if (moved > 10) { clearTimeout(drag.timer); drag = null; } // l'utilisateur fait défiler la page
                return;
            }
            if (moved < 6) { return; }
            beginDrag();
        }
        ev.preventDefault();
        moveGhost(ev.clientX, ev.clientY);
    });

    // Pendant un glisser au doigt, empêcher le défilement de la page.
    window.addEventListener('touchmove', function (ev) {
        if (drag && drag.started) { ev.preventDefault(); }
    }, { passive: false });

    window.addEventListener('pointerup', function (ev) {
        if (drag && ev.pointerId === drag.id) { finishDrag(false); }
    });
    window.addEventListener('pointercancel', function (ev) {
        if (drag && ev.pointerId === drag.id) { finishDrag(true); }
    });
    root.addEventListener('contextmenu', function (ev) {
        if (drag && drag.started) { ev.preventDefault(); }
    });

    // Clic / toucher : menu d'actions.
    root.addEventListener('click', function (ev) {
        if (suppressClick) { ev.preventDefault(); return; }
        var node = ev.target.closest('.g-pill[data-cid]');
        if (node) {
            var p = person(node.getAttribute('data-cid'));
            if (p) {
                if (menuFor === p.cid && !menu.hidden) { closeMenu(); } else { openMenu(p, node, true); }
            }
            return;
        }
        var offNode = ev.target.closest('[data-off-cid]');
        if (offNode) {
            var cid = Number(offNode.getAttribute('data-off-cid'));
            var q = state.off.filter(function (x) { return x.cid === cid; })[0];
            if (q) { openMenu(q, offNode, false); }
        }
    });

    // -------------------------------------------------------------------------
    // Vérifier une couverture
    // -------------------------------------------------------------------------
    var coverInput = root.querySelector('[data-cover-input]');
    var coverResults = root.querySelector('[data-cover-results]');
    var coverFoot = root.querySelector('[data-cover-foot]');
    var STATUS = { covered: ['Couvert', 'is-ok'], not_covered: ['Non couvert', 'is-ko'], expired: ['Expiré', 'is-ko'] };

    function renderCoverFoot() {
        if (!coverFoot || !state.coverage) { return; }
        var c = state.coverage;
        coverFoot.textContent = c.company + ' contrat' + (c.company > 1 ? 's' : '') + ' actif' + (c.company > 1 ? 's' : '')
            + ' · ' + c.individual + ' VIP actif' + (c.individual > 1 ? 's' : '');
    }

    var coverTimer = null;
    var coverSeq = 0;
    function searchCoverage() {
        var q = coverInput.value;
        var seq = ++coverSeq;
        fetch(API + '?action=coverage&q=' + encodeURIComponent(q), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (seq !== coverSeq || !data.ok) { return; }
                coverResults.textContent = '';
                if (data.query !== '' && !data.results.length) {
                    coverResults.appendChild(el('div', { class: 'g-cover g-cover-none' }, [
                        el('strong', { text: 'Non couvert' }),
                        el('span', { text: 'Aucun contrat ni VIP à ce nom.' })
                    ]));
                    return;
                }
                if (data.query === '' && !data.results.length) {
                    coverResults.appendChild(el('p', { class: 'g-empty', text: 'Aucun contrat actif pour l\'instant. Les fiches contrat se créent dans la Compta.' }));
                    return;
                }
                data.results.forEach(function (r) {
                    var s = STATUS[r.status] || STATUS.not_covered;
                    coverResults.appendChild(el('div', { class: 'g-cover' }, [
                        el('div', { class: 'g-cover-head' }, [
                            el('strong', { text: r.name }),
                            el('span', { class: 'g-kind', text: r.kind }),
                            el('span', { class: 'g-cover-status ' + s[1], text: s[0] })
                        ]),
                        el('span', { class: 'g-cover-detail', text: r.detail })
                    ]));
                });
            })
            .catch(function () { /* nouvel essai à la prochaine frappe */ });
    }
    if (coverInput) {
        coverInput.addEventListener('input', function () {
            clearTimeout(coverTimer);
            coverTimer = setTimeout(searchCoverage, 250);
        });
    }

    // -------------------------------------------------------------------------
    // Démarrage
    // -------------------------------------------------------------------------
    try {
        setState(JSON.parse(document.getElementById('garage-state').textContent));
    } catch (e) {
        return;
    }
    if (coverInput) { searchCoverage(); }

    setInterval(tick, 1000);
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) { poll(); }
    });
})();
