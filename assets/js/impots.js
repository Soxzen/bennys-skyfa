/* Page Impôts : éditeur des règles fiscales.
   - choix d'une somme : préréglage ou composition libre (+ / − / ignoré) ;
   - ajout / retrait / déplacement d'impôts, de paliers et de champs du formulaire ;
   - textes qui suivent le mode de lecture (« jusqu'à » / « à partir de »). */
(function () {
    'use strict';
    var form = document.getElementById('tx-editor');
    if (!form) { return; }
    var counter = Date.now() % 100000;

    function next() { counter += 1; return String(counter); }

    function fromTemplate(id, map) {
        var tpl = document.getElementById(id);
        var html = tpl.innerHTML;
        Object.keys(map).forEach(function (k) { html = html.split(k).join(map[k]); });
        var box = document.createElement('tbody');
        if (id === 'tx-tpl-row') {
            box.innerHTML = html.trim();
        } else {
            box = document.createElement('div');
            box.innerHTML = html.trim();
        }
        return box.firstElementChild;
    }

    // --- Sommes : préréglage ↔ composition libre ---------------------------------
    form.addEventListener('change', function (ev) {
        var t = ev.target;
        if (t.classList.contains('tx-preset')) {
            var comps = t.parentNode.querySelector('.tx-comps');
            if (t.value === 'custom') {
                comps.hidden = false;
            } else {
                comps.hidden = true;
                var presets = JSON.parse(t.getAttribute('data-presets') || '{}');
                var p = presets[t.value] || {};
                comps.querySelectorAll('select').forEach(function (s) {
                    var key = (s.name.match(/\[(\w+)\]$/) || [])[1];
                    s.value = String(p[key] || 0);
                });
            }
        }
        if (t.matches('[data-tx-lookup-mode]')) {
            var card = t.closest('[data-tx-tax]');
            card.querySelector('[data-tx-lookup]').hidden = t.value !== 'other' || !t.checked;
        }
        if (t.classList.contains('tx-reading')) {
            refreshReading(t.closest('[data-tx-tax]'));
        }
        if (t.classList.contains('tx-method')) {
            refreshMethod(t.closest('[data-tx-tax]'));
        }
    });

    // Modifier une case d'une somme préréglée la fait passer en « personnalisée ».
    form.addEventListener('change', function (ev) {
        var s = ev.target;
        if (s.closest('.tx-comps')) {
            var sel = s.closest('.tx-base').querySelector('.tx-preset');
            if (sel.value !== 'custom') { sel.value = 'custom'; }
        }
    }, true);

    function refreshReading(card) {
        var upto = card.querySelector('.tx-reading').value === 'upto';
        card.querySelector('[data-tx-outside-label]').textContent = upto ? 'Au-delà du dernier seuil' : 'Sous le premier seuil';
        card.querySelector('[data-tx-threshold-head]').textContent = upto ? 'Jusqu\'à ($)' : 'À partir de ($)';
        var hint = card.querySelector('[data-tx-brackets-hint]');
        hint.textContent = (upto ? '« jusqu\'à » ce seuil (inclus)' : '« à partir de » ce seuil (inclus)')
            + ' · taux en % · montant fixe ajouté (forfait), facultatif · lignes vides ignorées';
    }

    function refreshMethod(card) {
        var prog = card.querySelector('.tx-method').value === 'progressive';
        card.querySelector('[data-tx-lookup-block]').hidden = prog;
        card.querySelector('[data-tx-step-num]').textContent = prog ? '2' : '3';
    }

    function renumber() {
        form.querySelectorAll('[data-tx-taxes] [data-tx-tax]').forEach(function (card, i) {
            var n = card.querySelector('[data-tx-num]');
            if (n) { n.textContent = card.classList.contains('is-removed') ? '–' : String(i + 1); }
        });
    }

    // --- Boutons ---------------------------------------------------------------------
    form.addEventListener('click', function (ev) {
        var b = ev.target.closest('button');
        if (!b || b.type !== 'button') { return; }

        if (b.hasAttribute('data-tx-add-row')) {
            var card = b.closest('[data-tx-tax]');
            var ti = (card.querySelector('input[name$="[key]"]').name.match(/^taxes\[([^\]]+)\]/) || [])[1];
            var row = fromTemplate('tx-tpl-row', { '__T__': ti, '__B__': next() });
            card.querySelector('[data-tx-brackets]').appendChild(row);
            row.querySelector('input').focus();
        }
        if (b.hasAttribute('data-tx-remove-row')) {
            var tr = b.closest('tr');
            var body = tr.parentNode;
            if (body.querySelectorAll('tr').length > 1) {
                tr.remove();
            } else {
                tr.querySelectorAll('input').forEach(function (i) { i.value = ''; });
            }
        }
        if (b.hasAttribute('data-tx-add-tax')) {
            var c = fromTemplate('tx-tpl-tax', { '__T__': 'n' + next() });
            form.querySelector('[data-tx-taxes]').appendChild(c);
            var empty = form.querySelector('[data-tx-empty]');
            if (empty) { empty.remove(); }
            renumber();
            c.querySelector('input[type=text]').focus();
        }
        if (b.hasAttribute('data-tx-add-kpi')) {
            var k = fromTemplate('tx-tpl-kpi', { '__K__': 'n' + next() });
            form.querySelector('[data-tx-kpis]').appendChild(k);
            k.querySelector('input[type=text]').focus();
        }
        if (b.hasAttribute('data-tx-remove-card')) {
            var box = b.closest('[data-tx-tax], [data-tx-kpi]');
            var removed = box.classList.toggle('is-removed');
            box.querySelector('[data-tx-removed]').value = removed ? '1' : '';
            b.textContent = removed ? 'Remettre' : (box.hasAttribute('data-tx-tax') ? 'Retirer l\'impôt' : 'Retirer');
            renumber();
        }
        if (b.hasAttribute('data-tx-move')) {
            var item = b.closest('[data-tx-tax], [data-tx-kpi]');
            if (b.getAttribute('data-tx-move') === '-1' && item.previousElementSibling) {
                item.parentNode.insertBefore(item, item.previousElementSibling);
            } else if (b.getAttribute('data-tx-move') === '1' && item.nextElementSibling) {
                item.parentNode.insertBefore(item.nextElementSibling, item);
            }
            renumber();
        }
    });

    // Rien de perdu par mégarde : avertir avant de quitter avec des changements non enregistrés.
    var dirty = false;
    form.addEventListener('input', function () { dirty = true; });
    form.addEventListener('change', function () { dirty = true; });
    form.addEventListener('submit', function () { dirty = false; });
    window.addEventListener('beforeunload', function (e) {
        if (dirty) { e.preventDefault(); e.returnValue = ''; }
    });
})();
