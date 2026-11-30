/* =============================================================================
   Site Benny's — Compta
   - boutons « Copier » des champs du formulaire d'impôts ;
   - panneau latéral : Échap ferme ;
   - fiche contrat : la couverture n'existe que pour une entreprise.
   Tout fonctionne aussi sans JavaScript (sauf la copie).
   ============================================================================= */
(function () {
    'use strict';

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
                btn.classList.add('is-copied');
            }, function () {
                btn.textContent = 'Échec';
            }).then(function () {
                setTimeout(function () { btn.textContent = label; btn.classList.remove('is-copied'); }, 1500);
            });
        });
    });

    var layer = document.querySelector('.drawer-layer');
    if (layer) {
        document.body.classList.add('has-drawer');
        document.addEventListener('keydown', function (ev) {
            if (ev.key !== 'Escape') { return; }
            if (document.activeElement && /^(INPUT|TEXTAREA|SELECT)$/.test(document.activeElement.tagName)) {
                document.activeElement.blur();
                return;
            }
            window.location.href = layer.getAttribute('data-close-url');
        });
        var firstError = layer.querySelector('.has-error input, .has-error select, .has-error textarea');
        if (firstError) { firstError.focus(); }
        if (window.location.hash) {
            var target = layer.querySelector(window.location.hash.replace(/[^#\w-]/g, ''));
            if (target) { target.scrollIntoView({ block: 'center' }); }
        }
    }

    // Salaires : toute la ligne ouvre le panneau (un vrai lien ou bouton garde son comportement).
    document.querySelectorAll('.salary-table tr[data-href]').forEach(function (row) {
        var open = function (ev) {
            if (ev.target.closest('a, button, input, select, textarea, label')) { return; }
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

    var coverage = document.querySelector('[data-coverage]');
    document.querySelectorAll('[data-party-type]').forEach(function (radio) {
        radio.addEventListener('change', function () {
            if (coverage) { coverage.hidden = radio.value === 'individual' && radio.checked; }
        });
    });
}());
