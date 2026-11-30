/* =============================================================================
   Site Benny's — Tableau des heures et créneaux
   - mise à jour en direct de la grille de la semaine en cours (pas pendant
     qu'un panneau est ouvert, ni quand l'onglet est caché) ;
   - choix de la semaine par date ;
   - « même créneau tous les jours » ;
   - sélecteurs qui s'envoient seuls ; Échap ferme le panneau.
   Tout fonctionne aussi sans JavaScript, sauf le direct.
   ============================================================================= */
(function () {
    'use strict';

    // -------------------------------------------------------------------------
    // Grille en direct
    // -------------------------------------------------------------------------
    var page = document.querySelector('[data-hours-live]');
    var box = document.querySelector('[data-hours-grid]');
    if (page && box) {
        var url = page.getAttribute('data-hours-live');
        var every = Math.max(10, parseInt(page.getAttribute('data-refresh'), 10) || 30) * 1000;
        var stamp = document.querySelector('[data-hours-updated]');
        var base = stamp ? stamp.textContent : '';
        var busy = false;

        var refresh = function () {
            if (busy || document.hidden || document.querySelector('.drawer-layer')) { return; }
            busy = true;
            fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
                .then(function (r) {
                    if (r.redirected || !r.ok) { throw new Error('session'); }
                    return r.text();
                })
                .then(function (html) {
                    var wrap = box.querySelector('.hours-wrap');
                    var scroll = wrap ? wrap.scrollLeft : 0;
                    box.innerHTML = html;
                    var next = box.querySelector('.hours-wrap');
                    if (next) { next.scrollLeft = scroll; }
                    if (stamp) {
                        var d = new Date();
                        stamp.textContent = base + ' · mis à jour à ' + String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0');
                    }
                })
                .catch(function () { /* on réessaiera au prochain tour */ })
                .then(function () { busy = false; });
        };
        setInterval(refresh, every);
        document.addEventListener('visibilitychange', function () { if (!document.hidden) { refresh(); } });
    }

    // -------------------------------------------------------------------------
    // Choisir une semaine par date
    // -------------------------------------------------------------------------
    document.querySelectorAll('[data-autosubmit-date]').forEach(function (input) {
        input.addEventListener('change', function () { if (input.value) { input.form.submit(); } });
    });

    // -------------------------------------------------------------------------
    // « Même créneau tous les jours »
    // -------------------------------------------------------------------------
    document.querySelectorAll('[data-slot-all]').forEach(function (all) {
        var group = all.getAttribute('data-slot-all');
        all.addEventListener('change', function () {
            if (!all.value) { return; }
            document.querySelectorAll('[data-slot-day="' + group + '"]').forEach(function (s) { s.value = all.value; });
        });
    });

    // -------------------------------------------------------------------------
    // Sélecteurs qui s'envoient seuls
    // -------------------------------------------------------------------------
    document.querySelectorAll('select[data-autosubmit]').forEach(function (sel) {
        sel.addEventListener('change', function () { if (sel.value) { sel.form.submit(); } });
    });

    // -------------------------------------------------------------------------
    // Panneau latéral : Échap ferme
    // -------------------------------------------------------------------------
    var layer = document.querySelector('.drawer-layer');
    if (layer && !layer.hasAttribute('data-esc-bound')) {
        layer.setAttribute('data-esc-bound', '1');
        document.body.classList.add('has-drawer');
        document.addEventListener('keydown', function (ev) {
            if (ev.key === 'Escape') { window.location.href = layer.getAttribute('data-close-url'); }
        });
    }
})();
