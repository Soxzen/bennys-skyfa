/* =============================================================================
   Site Benny's — Page Équipe
   - filtres : les listes (pôle, grade, créneau) s'envoient seules ;
   - tableau : un clic n'importe où sur la ligne ouvre la fiche ;
   - fiche : boutons « Copier » (UUID, RIB, téléphone), Échap ferme le panneau,
     section ciblée par l'ancre remise en vue ;
   - départ : la case « salaire de la semaine » suit la valeur par défaut du
     motif (toujours décochée pour une mort RP) ;
   - créneaux : « même créneau tous les jours ».
   Tout fonctionne aussi sans JavaScript.
   ============================================================================= */
(function () {
    'use strict';

    // -------------------------------------------------------------------------
    // Filtres
    // -------------------------------------------------------------------------
    document.querySelectorAll('select[data-autosubmit-any]').forEach(function (sel) {
        sel.addEventListener('change', function () { sel.form.submit(); });
    });

    // -------------------------------------------------------------------------
    // Tableau : toute la ligne ouvre la fiche
    // -------------------------------------------------------------------------
    document.querySelectorAll('.team-table tr[data-href]').forEach(function (row) {
        var open = function (ev) {
            // Un vrai lien / bouton dans la ligne garde son comportement.
            if (ev.target.closest('a, button, input, select, textarea, label')) { return; }
            // On ne gêne pas une sélection de texte (ex. copier un téléphone).
            var sel = window.getSelection ? String(window.getSelection()) : '';
            if (sel !== '') { return; }
            var href = row.getAttribute('data-href');
            if (ev.ctrlKey || ev.metaKey || ev.shiftKey || ev.button === 1) {
                window.open(href, '_blank');
            } else {
                window.location.href = href;
            }
        };
        row.addEventListener('click', function (ev) { if (ev.button === 0) { open(ev); } });
        row.addEventListener('auxclick', function (ev) { if (ev.button === 1) { ev.preventDefault(); open(ev); } });
    });

    // -------------------------------------------------------------------------
    // Copier
    // -------------------------------------------------------------------------
    var copyText = function (text) {
        if (navigator.clipboard && window.isSecureContext) {
            return navigator.clipboard.writeText(text);
        }
        return new Promise(function (resolve, reject) {
            var area = document.createElement('textarea');
            area.value = text;
            area.setAttribute('readonly', '');
            area.style.position = 'fixed';
            area.style.opacity = '0';
            document.body.appendChild(area);
            area.select();
            try { document.execCommand('copy') ? resolve() : reject(); } catch (e) { reject(e); }
            document.body.removeChild(area);
        });
    };
    document.querySelectorAll('[data-copy]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var label = btn.textContent;
            copyText(btn.getAttribute('data-copy')).then(function () {
                btn.textContent = 'Copié ✓';
            }, function () {
                btn.textContent = 'Échec';
            }).then(function () {
                setTimeout(function () { btn.textContent = label; }, 1500);
            });
        });
    });

    // -------------------------------------------------------------------------
    // Panneau latéral : Échap ferme, l'ancre défile dans le panneau
    // -------------------------------------------------------------------------
    var layer = document.querySelector('.drawer-layer');
    if (layer) {
        document.body.classList.add('has-drawer');
        document.addEventListener('keydown', function (ev) {
            if (ev.key !== 'Escape') { return; }
            var open = document.querySelector('details[open] > summary:focus');
            if (open) { return; }
            window.location.href = layer.getAttribute('data-close-url');
        });
        var body = layer.querySelector('.drawer-body');
        var scrollToHash = function () {
            if (!body || !window.location.hash) { return; }
            var target = body.querySelector(window.location.hash.replace(/[^#\w-]/g, ''));
            if (!target) { return; }
            var nav = body.querySelector('.team-anchors');
            var offset = (nav ? nav.offsetHeight : 0) + 8;
            body.scrollTop += target.getBoundingClientRect().top - body.getBoundingClientRect().top - offset;
        };
        scrollToHash();
        window.addEventListener('hashchange', scrollToHash);
        // Une erreur de formulaire : on montre le premier champ en erreur.
        var firstError = layer.querySelector('.has-error input, .has-error select, .has-error textarea');
        if (firstError) { firstError.focus({ preventScroll: false }); }
    }

    // -------------------------------------------------------------------------
    // Départ : salaire de la semaine selon le motif
    // -------------------------------------------------------------------------
    document.querySelectorAll('[data-departure-form]').forEach(function (form) {
        var box = form.querySelector('[data-pay-box]');
        if (!box) { return; }
        form.querySelectorAll('input[name="departure_reason"]').forEach(function (radio) {
            radio.addEventListener('change', function () {
                if (!radio.checked) { return; }
                if (radio.value === 'dead') {
                    box.checked = false;
                    box.disabled = true;
                } else {
                    box.disabled = false;
                    box.checked = form.getAttribute('data-pay-' + radio.value) === '1';
                }
            });
        });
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
})();
