<?php
/**
 * Réglages → Import Notion (permission team.import).
 *
 *   1. Envoyer le CSV exporté depuis Notion (table des employés).
 *   2. Vérifier l'aperçu : colonnes reconnues, grades associés, lignes retenues.
 *   3. Importer. L'import s'annule depuis le journal (fiches à la corbeille).
 *
 * Les employés importés n'ont pas encore de compte Discord : à leur première
 * connexion, ils déposent leur dossier et un gradé le rattache à leur fiche
 * (page Équipe, au moment de valider l'inscription).
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';
require BASE_PATH . '/app/settings_views.php';

$account = Auth::requireAccess();
Permissions::require('team.import');

$self = url('reglages/import-notion.php');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check()) {
        flash('error', 'Le formulaire a expiré. Recommence.');
        redirect($self);
    }
    try {
        $do = (string) ($_POST['do'] ?? 'preview');
        if ($do === 'upload') {
            $n = NotionImport::upload($_FILES['csv'] ?? []);
            flash('success', 'Fichier lu : ' . $n . ' ligne' . ($n > 1 ? 's' : '') . '. Vérifie l\'aperçu avant d\'importer.');
        } elseif ($do === 'discard') {
            NotionImport::forgetFile();
            flash('success', 'Fichier abandonné : rien n\'a été importé.');
        } else {
            $file = NotionImport::pending() ?? throw new DomainException('Le fichier n\'est plus en mémoire : envoie-le de nouveau.');
            // Les choix (colonnes, grades, lignes cochées) sont gardés pour l'affichage suivant.
            $_SESSION[NotionImport::SESSION_KEY]['post'] = [
                'map' => (array) ($_POST['map'] ?? []),
                'grade' => (array) ($_POST['grade'] ?? []),
                'row' => (array) ($_POST['row'] ?? []),
            ];
            if ($do === 'import') {
                $post = $_SESSION[NotionImport::SESSION_KEY]['post'];
                $map = NotionImport::mappingFromPost($post, $file['headers']);
                $grades = Signup::assignableGrades($account);
                $gradeMap = NotionImport::gradeMap(NotionImport::gradeValues($file['rows'], $map), $grades, $post);
                $preview = NotionImport::preview($file['rows'], $map, $gradeMap);
                flash('success', NotionImport::import($account, $preview, NotionImport::selected($preview, $post)));
            }
        }
    } catch (DomainException $e) {
        flash('error', $e->getMessage());
    }
    redirect($self);
}

$file = NotionImport::pending();
$grades = Signup::assignableGrades($account);

settings_page_start($account, 'Import Notion', 'import');
?>
<div class="section-head">
    <div>
        <h1>Import Notion</h1>
        <p class="hint">Reprend la table des employés de Notion (grade, arrivée, nom, numéro, naissance, UUID, RIB, permis, visite médicale). Les anciennes semaines de compta ne sont pas reprises : la compta démarre avec un solde de départ, depuis la page Compta.</p>
    </div>
</div>

<?php if ($file === null): ?>
    <?php
    $unlinked = NotionImport::unlinked();
    $history = NotionImport::history();
    ?>
    <section class="card">
        <h2>1. Envoyer l'export CSV</h2>
        <ol class="undo-notes">
            <li>Dans Notion, ouvre la table des employés, menu <strong>⋯</strong> en haut à droite → <strong>Exporter</strong>.</li>
            <li>Format <strong>Markdown &amp; CSV</strong>, « Inclure le contenu » : <strong>Aucun</strong> (seul le tableau compte). Notion télécharge un <code>.zip</code>.</li>
            <li>Ouvre le <code>.zip</code> et envoie ici le fichier <code>.csv</code> (s'il y en a deux, prends celui qui ne finit <strong>pas</strong> par <code>_all</code>).</li>
        </ol>
        <form class="form" method="post" action="<?= e($self) ?>" enctype="multipart/form-data">
            <?= csrf_field() ?>
            <input type="hidden" name="do" value="upload">
            <input type="hidden" name="MAX_FILE_SIZE" value="<?= NotionImport::MAX_BYTES ?>">
            <label>Fichier CSV
                <input type="file" name="csv" accept=".csv,text/csv" required>
            </label>
            <p class="hint">Rien n'est importé à cette étape : tu verras d'abord un aperçu ligne par ligne.</p>
            <div class="actions"><button class="btn btn-primary" type="submit">Lire le fichier</button></div>
        </form>
    </section>

    <section class="card">
        <h2>Employés importés en attente de rattachement <?php if ($unlinked): ?><span class="count"><?= count($unlinked) ?></span><?php endif; ?></h2>
        <?php if ($unlinked === []): ?>
            <p class="hint">Aucun : tous les employés importés sont reliés à leur compte Discord (ou aucun import n'a été fait).</p>
        <?php else: ?>
            <p class="hint">Ces employés apparaissent dans l'effectif mais ne peuvent pas encore se connecter. Demande-leur de se connecter au site avec Discord et de remplir leur dossier <strong>avec le même UUID</strong> : à la validation, le site propose de rattacher le dossier à leur fiche (grade et date d'arrivée gardés).</p>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Nom</th><th>Grade</th><th>Arrivée</th><th>UUID</th><th>Téléphone</th></tr></thead>
                    <tbody>
                        <?php foreach ($unlinked as $u): ?>
                            <tr>
                                <td><a href="<?= e(url('equipe/?fiche=' . (int) $u['id'])) ?>"><?= e(trim($u['first_name'] . ' ' . $u['last_name'])) ?></a></td>
                                <td><?= $u['grade_name'] ? grade_chip($u['grade_name'], $u['grade_color']) : '—' ?></td>
                                <td><?= e(fmt_date($u['hired_at'])) ?></td>
                                <td><?= e($u['game_uuid'] ?? '—') ?></td>
                                <td><?= e($u['phone'] ?? '—') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <?php if ($history !== []): ?>
        <section class="card">
            <h2>Imports déjà faits</h2>
            <ul class="undo-notes">
                <?php foreach ($history as $h): ?>
                    <li>
                        <?= e(fmt_datetime($h['created_at'])) ?> — <?= e($h['summary']) ?><?= $h['author_name'] ? ' · par ' . e($h['author_name']) : '' ?>
                        <?php if ($h['undone_at']): ?>
                            <span class="pill pill-refused">annulé le <?= e(fmt_datetime($h['undone_at'])) ?></span>
                        <?php elseif (Permissions::can('log.view')): ?>
                            · <a href="<?= e(url('reglages/journal.php?ligne=' . (int) $h['id'])) ?>">Annuler cet import…</a>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
            <p class="hint">Annuler un import met ses fiches à la corbeille (sauf celles déjà rattachées à un compte Discord). Elles se restaurent depuis la corbeille.</p>
        </section>
    <?php endif; ?>

<?php else: ?>
    <?php
    $post = $file['post'] ?? null;
    $headers = $file['headers'];
    $rows = $file['rows'];
    $map = $post === null ? NotionImport::guessMapping($headers) : NotionImport::mappingFromPost($post, $headers);
    $values = NotionImport::gradeValues($rows, $map);
    $gradeMap = NotionImport::gradeMap($values, $grades, $post);
    $preview = NotionImport::preview($rows, $map, $gradeMap);
    $selected = NotionImport::selected($preview, $post);
    $nSel = count(array_filter($selected));
    $nErr = count(array_filter($preview, fn ($r) => $r['error'] !== null));
    $sample = function (int $col) use ($rows): string {
        foreach ($rows as $r) {
            if (trim((string) ($r[$col] ?? '')) !== '') {
                return mb_strimwidth((string) $r[$col], 0, 40, '…');
            }
        }
        return '';
    };
    $gradeById = [];
    foreach ($grades as $g) {
        $gradeById[(int) $g['id']] = $g;
    }
    $missingName = !isset($map['full_name']) && !isset($map['first_name']) && !isset($map['last_name']);
    $dateOrder = NotionImport::dateOrder($rows, $map);
    $ambiguous = array_keys(array_filter($dateOrder, fn ($o) => $o['ambiguous']));
    ?>
    <form class="form" method="post" action="<?= e($self) ?>" id="import-form">
        <?= csrf_field() ?>

        <section class="card">
            <div class="section-head">
                <div>
                    <h2>2. Colonnes reconnues</h2>
                    <p class="hint">Fichier <strong><?= e($file['file']) ?></strong> : <?= count($rows) ?> ligne<?= count($rows) > 1 ? 's' : '' ?>, <?= count($headers) ?> colonnes. Corrige une association si besoin : l'aperçu se met à jour.</p>
                </div>
                <button class="btn" type="submit" name="do" value="discard" formnovalidate>Changer de fichier</button>
            </div>
            <?php if ($missingName): ?>
                <div class="flash flash-error">Aucune colonne de nom reconnue : choisis-la ci-dessous (« Nom complet », ou « Prénom » et « Nom de famille »).</div>
            <?php endif; ?>
            <div class="grid-2">
                <?php foreach (NotionImport::FIELDS as $field => [$label]): ?>
                    <label><?= e($label) ?>
                        <select name="map[<?= e($field) ?>]" data-autosubmit>
                            <option value="">— aucune —</option>
                            <?php foreach ($headers as $col => $h): ?>
                                <option value="<?= (int) $col ?>"<?= ($map[$field] ?? null) === $col ? ' selected' : '' ?>><?= e($h) ?><?= ($s = $sample($col)) !== '' ? ' — ex. ' . e($s) : '' ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                <?php endforeach; ?>
            </div>
        </section>

        <section class="card">
            <h2>3. Grades</h2>
            <?php if (!isset($map['grade'])): ?>
                <p class="hint">Choisis d'abord la colonne « Grade » ci-dessus.</p>
            <?php else: ?>
                <p class="hint">Chaque grade de Notion est associé à un grade du site. « Ne pas importer » laisse ces lignes de côté.</p>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Dans Notion</th><th class="num">Lignes</th><th>Grade sur le site</th></tr></thead>
                        <tbody>
                            <?php $i = 0; foreach ($values as $v => $count): ?>
                                <tr>
                                    <td><strong><?= e((string) $v) ?></strong></td>
                                    <td class="num"><?= (int) $count ?></td>
                                    <td>
                                        <select name="grade[<?= $i ?>]" data-autosubmit<?= $gradeMap[$v] === 0 ? ' class="has-error"' : '' ?>>
                                            <option value="0"<?= $gradeMap[$v] === 0 ? ' selected' : '' ?>>— Ne pas importer —</option>
                                            <?php foreach ($grades as $g): ?>
                                                <option value="<?= (int) $g['id'] ?>"<?= $gradeMap[$v] === (int) $g['id'] ? ' selected' : '' ?>><?= e($g['name']) ?><?= $g['pole_name'] ? ' · ' . e($g['pole_name']) : '' ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </td>
                                </tr>
                            <?php $i++; endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <section class="card">
            <h2>4. Aperçu</h2>
            <?php if ($ambiguous !== []): ?>
                <div class="notice">Les dates écrites avec des chiffres (ex. 04/09/2026) sont lues comme <strong>jour/mois</strong> : 4 septembre. Si Notion était réglé en anglais (mois/jour), corrige ces dates dans Notion au format « 2026-09-04 » ou vérifie-les sur les fiches après l'import.</div>
            <?php endif; ?>
            <p class="hint">
                <strong><?= $nSel ?></strong> ligne<?= $nSel > 1 ? 's' : '' ?> cochée<?= $nSel > 1 ? 's' : '' ?> sur <?= count($preview) ?>.
                <?php if ($nErr > 0): ?><?= $nErr ?> ligne<?= $nErr > 1 ? 's' : '' ?> ne peu<?= $nErr > 1 ? 'vent' : 't' ?> pas être importée<?= $nErr > 1 ? 's' : '' ?> (raison en rouge).<?php endif; ?>
                Les remarques en orange n'empêchent pas l'import : les champs concernés restent vides et l'employé pourra les compléter lui-même.
            </p>
            <div class="table-wrap">
                <table class="table import-preview">
                    <thead>
                        <tr>
                            <th>Importer</th><th class="num">Ligne</th><th>Nom</th><th>Grade</th><th>Arrivée</th><th>Téléphone</th>
                            <th>Naissance</th><th>UUID</th><th>RIB</th><th>Permis</th><th>Visite</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($preview as $i => $r): ?>
                            <?php $d = $r['data']; $ok = $r['error'] === null; ?>
                            <?php $hasNote = !$ok || $r['warnings'] !== []; ?>
                            <tr class="<?= $ok ? '' : 'is-skipped' ?><?= $hasNote ? ' has-note' : '' ?>">
                                <td>
                                    <?php if ($ok): ?>
                                        <input type="checkbox" name="row[<?= $i ?>]" value="1"<?= !empty($selected[$i]) ? ' checked' : '' ?> aria-label="Importer la ligne <?= (int) $r['n'] ?>">
                                    <?php else: ?>—<?php endif; ?>
                                </td>
                                <td class="num"><?= (int) $r['n'] ?></td>
                                <td><?= e($d === [] ? '—' : trim($d['first_name'] . ' ' . $d['last_name'])) ?></td>
                                <td><?= $ok && isset($gradeById[$r['grade_id']]) ? grade_chip($gradeById[$r['grade_id']]['name'], $gradeById[$r['grade_id']]['color']) : e($d['grade_raw'] ?? '') ?></td>
                                <td><?= e(isset($d['hired_at']) && $d['hired_at'] ? fmt_date($d['hired_at']) : '—') ?></td>
                                <td><?= e($d['phone'] ?? '—') ?></td>
                                <td><?= e(isset($d['birth_date']) && $d['birth_date'] ? fmt_date($d['birth_date']) : '—') ?></td>
                                <td><?= e($d['game_uuid'] ?? '—') ?></td>
                                <td><?= e($d['rib'] ?? '—') ?></td>
                                <td><?= !empty($d['license_url']) ? '<a href="' . e($d['license_url']) . '" target="_blank" rel="noopener noreferrer">voir</a>' : '—' ?></td>
                                <td><?= !empty($d['medical_url']) ? '<a href="' . e($d['medical_url']) . '" target="_blank" rel="noopener noreferrer">voir</a>' : '—' ?></td>
                            </tr>
                            <?php if ($hasNote): ?>
                                <tr class="import-note<?= $ok ? '' : ' is-skipped' ?>">
                                    <td></td>
                                    <td colspan="10" class="wrap"><div class="import-note-text">
                                        <?php if (!$ok): ?><span class="field-error">Non importée : <?= e($r['error']) ?></span><?php endif; ?>
                                        <?php if ($r['warnings'] !== []): ?><span class="import-warn"><?= e(implode(' · ', $r['warnings'])) ?></span><?php endif; ?>
                                    </div></td>
                                </tr>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <div class="card import-bar">
            <p class="hint">Les employés sont créés <strong>actifs</strong>, sans compte Discord, avec leur date d'arrivée de Notion. Aucun créneau n'est attribué : ils le choisiront dans leur dossier (ou un gradé l'attribue depuis leur fiche). L'import s'annule depuis le journal d'activité.</p>
            <div class="actions">
                <button class="btn" type="submit" name="do" value="preview">Mettre à jour l'aperçu</button>
                <button class="btn btn-primary" type="submit" name="do" value="import"<?= $nSel === 0 ? ' disabled' : '' ?>>Importer <?= $nSel ?> employé<?= $nSel > 1 ? 's' : '' ?></button>
            </div>
        </div>
    </form>
    <script>
    // Changer une association met l'aperçu à jour tout de suite.
    document.querySelectorAll('#import-form [data-autosubmit]').forEach(function (el) {
        el.addEventListener('change', function () {
            var f = document.getElementById('import-form');
            var h = document.createElement('input');
            h.type = 'hidden'; h.name = 'do'; h.value = 'preview';
            f.appendChild(h);
            f.submit();
        });
    });
    // Le nombre sur le bouton suit les cases cochées.
    (function () {
        var f = document.getElementById('import-form');
        var btn = f.querySelector('button[value="import"]');
        f.addEventListener('change', function (ev) {
            if (!ev.target.matches('input[type="checkbox"][name^="row["]')) return;
            var n = f.querySelectorAll('input[type="checkbox"][name^="row["]:checked').length;
            btn.textContent = 'Importer ' + n + ' employé' + (n > 1 ? 's' : '');
            btn.disabled = n === 0;
        });
    })();
    </script>
<?php endif; ?>
<?php
settings_page_end();
