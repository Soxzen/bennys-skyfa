/* =============================================================================
   Site Benny's — Réglages
   - listes triables (glisser-déposer à la souris ou au doigt, flèches au clavier)
   - formulaire de grade : bascule prime fixe / variable
   - panneau latéral : Échap pour fermer
   - permissions : compteur de changements, « Copier depuis… »
   Tout fonctionne aussi sans JavaScript, sauf le glisser-déposer.
   ============================================================================= */
(function () {
    'use strict';

    // -------------------------------------------------------------------------
    // Listes triables
    // -------------------------------------------------------------------------
    function sortableRows(tbody) {
        return Array.prototype.slice.call(tbody.querySelectorAll(':scope > tr[data-id]'));
    }

    function markReordered(tbody) {
        var form = document.querySelector('[data-reorder-form]');
        if (!form) { return; }
        var ids = sortableRows(tbody).map(function (tr) { return tr.getAttribute('data-id'); });
        form.querySelector('input[name="order"]').value = ids.join(',');
        form.hidden = false;
        renumber(tbody);
    }

    function renumber(tbody) {
        sortableRows(tbody).forEach(function (tr, i) {
            var rank = tr.querySelector('.rank');
            if (rank) { rank.textContent = String(i + 1); }
        });
    }

    function initSortable(tbody) {
        var dragging = null;
        var pointerId = null;

        tbody.addEventListener('pointerdown', function (ev) {
            var handle = ev.target.closest('.drag-handle');
            if (!handle || handle.classList.contains('is-locked')) { return; }
            var row = handle.closest('tr[data-id]');
            if (!row || row.hasAttribute('data-locked')) { return; }
            ev.preventDefault();
            dragging = row;
            pointerId = ev.pointerId;
            row.classList.add('is-dragging');
            document.body.classList.add('is-sorting');
            try { handle.setPointerCapture(ev.pointerId); } catch (e) { /* ignoré */ }
        });

        tbody.addEventListener('pointermove', function (ev) {
            if (!dragging || ev.pointerId !== pointerId) { return; }
            ev.preventDefault();
            var rows = sortableRows(tbody).filter(function (r) { return r !== dragging; });
            var before = null;
            for (var i = 0; i < rows.length; i++) {
                var box = rows[i].getBoundingClientRect();
                if (ev.clientY < box.top + box.height / 2) { before = rows[i]; break; }
            }
            if (before) {
                if (dragging.nextElementSibling !== before) { tbody.insertBefore(dragging, before); }
            } else if (tbody.lastElementChild !== dragging) {
                tbody.appendChild(dragging);
            }
        });

        function stop(ev) {
            if (!dragging || (ev && ev.pointerId !== pointerId)) { return; }
            dragging.classList.remove('is-dragging');
            document.body.classList.remove('is-sorting');
            dragging = null;
            pointerId = null;
            markReordered(tbody);
        }
        tbody.addEventListener('pointerup', stop);
        tbody.addEventListener('pointercancel', stop);

        tbody.addEventListener('click', function (ev) {
            var btn = ev.target.closest('[data-move]');
            if (!btn) { return; }
            var row = btn.closest('tr[data-id]');
            if (btn.getAttribute('data-move') === 'up') {
                var prev = row.previousElementSibling;
                if (prev) { tbody.insertBefore(row, prev); }
            } else {
                var next = row.nextElementSibling;
                if (next) { tbody.insertBefore(next, row); }
            }
            btn.focus();
            markReordered(tbody);
        });
    }

    document.querySelectorAll('tbody[data-sortable]').forEach(initSortable);

    // -------------------------------------------------------------------------
    // Formulaire de grade : prime fixe / variable
    // -------------------------------------------------------------------------
    document.querySelectorAll('[data-pay-mode]').forEach(function (fs) {
        function sync() {
            var checked = fs.querySelector('input[name="pay_mode"]:checked');
            fs.setAttribute('data-mode', checked ? checked.value : 'variable');
        }
        fs.addEventListener('change', sync);
        sync();
    });

    // -------------------------------------------------------------------------
    // Panneau latéral : Échap ferme
    // -------------------------------------------------------------------------
    var layer = document.querySelector('.drawer-layer');
    if (layer) {
        document.body.classList.add('has-drawer');
        document.addEventListener('keydown', function (ev) {
            if (ev.key === 'Escape') { window.location.href = layer.getAttribute('data-close-url'); }
        });
    }

    // -------------------------------------------------------------------------
    // Sélecteurs qui s'envoient seuls
    // -------------------------------------------------------------------------
    document.querySelectorAll('select[data-autosubmit]').forEach(function (sel) {
        sel.addEventListener('change', function () { sel.form.submit(); });
    });

    // -------------------------------------------------------------------------
    // Permissions
    // -------------------------------------------------------------------------
    var permForm = document.querySelector('[data-perm-form]');
    if (permForm) {
        var RANK = { none: 0, self: 1, pole: 2, all: 3 };
        var presets = {};
        try { presets = JSON.parse(permForm.getAttribute('data-presets') || '{}'); } catch (e) { presets = {}; }
        var rows = Array.prototype.slice.call(permForm.querySelectorAll('[data-perm-row]'));
        var counter = permForm.querySelector('[data-change-count]');
        var bar = permForm.querySelector('[data-save-bar]');
        var submitting = false;

        function rowValue(row) {
            var r = row.querySelector('input[type="radio"]:checked');
            return r ? r.value : 'none';
        }

        function refresh() {
            var changed = 0;
            rows.forEach(function (row) {
                var isChanged = rowValue(row) !== row.getAttribute('data-initial');
                row.classList.toggle('is-changed', isChanged);
                if (isChanged) { changed++; }
            });
            if (counter) {
                counter.textContent = changed === 0 ? 'Aucun changement'
                    : changed + ' changement' + (changed > 1 ? 's' : '') + ' non enregistré' + (changed > 1 ? 's' : '');
            }
            if (bar) { bar.classList.toggle('has-changes', changed > 0); }
            return changed;
        }

        /** Coche la portée voulue, ou la plus large autorisée en dessous. */
        function setRow(row, wanted) {
            var radios = Array.prototype.slice.call(row.querySelectorAll('input[type="radio"]'));
            var best = null;
            radios.forEach(function (r) {
                if (r.disabled) { return; }
                if (RANK[r.value] <= RANK[wanted] && (!best || RANK[r.value] > RANK[best.value])) { best = r; }
            });
            if (best) { best.checked = true; }
        }

        permForm.addEventListener('change', function (ev) {
            if (ev.target.matches('[data-preset-select]')) {
                var map = presets[ev.target.value];
                if (map) {
                    rows.forEach(function (row) {
                        var input = row.querySelector('input[type="radio"]');
                        var key = input.name.replace(/^perm\[/, '').replace(/\]$/, '');
                        setRow(row, map[key] || 'none');
                    });
                }
                ev.target.value = '';
            }
            refresh();
        });

        permForm.addEventListener('submit', function () { submitting = true; });
        window.addEventListener('beforeunload', function (ev) {
            if (!submitting && refresh() > 0) { ev.preventDefault(); ev.returnValue = ''; }
        });
        refresh();
    }
})();
