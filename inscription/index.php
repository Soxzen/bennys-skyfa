<?php
/**
 * Dossier d'inscription du joueur.
 *
 *   - Pas encore de dossier       → formulaire.
 *   - Dossier en attente          → récapitulatif, possibilité de le modifier.
 *   - Dossier refusé              → motif, nouveau dossier pré-rempli.
 *   - Personnage parti / mort RP  → nouveau dossier pour un nouveau personnage.
 *   - Personnage actif            → accueil.
 *
 * La visite médicale n'est pas demandée ici : elle est renseignée après l'embauche.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

$account   = Auth::requireLogin();
$accountId = (int) $account['id'];
$state     = Signup::state($account);
$current   = Signup::currentCharacter($accountId);
$last      = Signup::lastCharacter($accountId);
$self      = url('inscription/');

if ($current !== null && $current['status'] === 'active') {
    redirect(url(''));
}

$isPending = $current !== null;   // en attente (un personnage actif est renvoyé ci-dessus)
$canCreate = !$isPending && in_array($state, [Signup::STATE_NONE, Signup::STATE_REFUSED, Signup::STATE_DEPARTED, Signup::STATE_STAFF], true);

// -----------------------------------------------------------------------------
// Envoi du formulaire
// -----------------------------------------------------------------------------
$mode   = null;   // 'create' ou 'update' : formulaire affiché
$values = Signup::emptyValues();
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'create' && $canCreate) {
        $mode = 'create';
    } elseif ($action === 'update' && $isPending) {
        $mode = 'update';
    } else {
        flash('error', 'Cette action n\'est plus possible : ton dossier a changé de statut.');
        redirect($self);
    }

    $values = Signup::valuesFromPost($_POST);
    $photo = is_string($_POST['photo_url'] ?? null) ? trim($_POST['photo_url']) : '';

    if (!csrf_check()) {
        $errors['_form'] = 'Le formulaire a expiré. Vérifie tes informations et renvoie-le.';
    } else {
        [$data, $errors] = Signup::validate($_POST, $accountId);
        // Photo de profil : facultative (vide = avatar Discord).
        if ($photo !== '' && ($photoError = Auth::checkAvatarUrl($photo)) !== null) {
            $errors['photo_url'] = $photoError;
        }
        if ($errors === []) {
            try {
                if ($mode === 'create') {
                    Signup::create($accountId, $data);
                    flash('success', 'Dossier envoyé. Un gradé va l\'examiner.');
                } else {
                    Signup::update((int) $current['id'], $accountId, $data);
                    flash('success', 'Dossier mis à jour.');
                }
                Auth::setCustomAvatar($account, $accountId, $photo);
                redirect($self);
            } catch (DomainException $e) {
                $errors['_form'] = $e->getMessage();
            }
        }
    }
}

// -----------------------------------------------------------------------------
// Choix de la vue (GET, ou POST sans erreur bloquante déjà redirigé)
// -----------------------------------------------------------------------------
$view = 'form';
if ($mode === null) {
    if ($isPending) {
        if (isset($_GET['modifier'])) {
            $mode   = 'update';
            $values = Signup::valuesFromCharacter($current);
        } else {
            $view = 'pending';
        }
    } elseif ($state === Signup::STATE_STAFF) {
        if (!isset($_GET['nouveau'])) {
            redirect(url(''));
        }
        $mode = 'create';
    } elseif ($state === Signup::STATE_REFUSED) {
        if (isset($_GET['nouveau'])) {
            $mode   = 'create';
            $values = Signup::valuesFromCharacter($last); // on repart du dossier refusé
        } else {
            $view = 'refused';
        }
    } elseif ($state === Signup::STATE_DEPARTED) {
        if (isset($_GET['nouveau'])) {
            $mode = 'create'; // nouveau personnage : formulaire vide
        } else {
            $view = 'departed';
        }
    } else {
        $mode = 'create';
    }
}

$slots      = Signup::slots();
$slotLabels = Signup::slotLabels();

/** Message d'erreur d'un champ. */
$err = static function (string $field) use ($errors): string {
    return isset($errors[$field]) ? '<span class="field-error">' . e($errors[$field]) . '</span>' : '';
};
/** Classe d'un champ en erreur. */
$cls = static fn (string $field): string => isset($errors[$field]) ? ' class="has-error"' : '';

render_header('Inscription', ['theme' => $account['theme']]);
render_topbar($account);
?>
<main class="page page-narrow">

<?php if ($view === 'pending'): ?>
    <?php $mySlots = Signup::currentSlots((int) $current['id']); ?>
    <div class="card">
        <span class="pill pill-pending">En attente de validation</span>
        <h1>Dossier de <?= e($current['first_name'] . ' ' . $current['last_name']) ?></h1>
        <p>Ton dossier a été envoyé le <?= e(fmt_datetime($current['created_at'])) ?>. Un gradé va l'examiner, puis t'attribuer un grade. Tu auras accès au site dès sa validation.</p>

        <dl class="kv">
            <dt>Téléphone</dt><dd><?= e($current['phone']) ?></dd>
            <dt>Date de naissance</dt><dd><?= e(fmt_date($current['birth_date'])) ?></dd>
            <dt>UUID</dt><dd><?= e($current['game_uuid']) ?></dd>
            <dt>RIB</dt><dd><?= e($current['rib']) ?></dd>
            <dt>Permis</dt><dd><a href="<?= e($current['license_url']) ?>" target="_blank" rel="noopener noreferrer">Voir l'image</a></dd>
        </dl>

        <h2>Créneaux</h2>
        <table class="slot-table">
            <?php foreach (Signup::WEEKDAYS as $day => $label): ?>
                <tr><th><?= e($label) ?></th><td><?= e($slotLabels[$mySlots[$day] ?? 0] ?? '—') ?></td></tr>
            <?php endforeach; ?>
        </table>

        <div class="actions">
            <a class="btn" href="<?= e($self) ?>">Actualiser</a>
            <a class="btn" href="<?= e($self . '?modifier=1') ?>">Modifier mon dossier</a>
        </div>
    </div>

<?php elseif ($view === 'refused'): ?>
    <div class="card">
        <span class="pill pill-refused">Dossier refusé</span>
        <h1>Ton dossier n'a pas été retenu</h1>
        <?php if (!empty($last['review_note'])): ?>
            <p><strong>Motif :</strong> <?= nl2br(e($last['review_note'])) ?></p>
        <?php else: ?>
            <p>Aucun motif n'a été indiqué. Rapproche-toi de la direction du Benny's pour en savoir plus.</p>
        <?php endif; ?>
        <p class="hint">Tu peux corriger ton dossier et le renvoyer : il sera examiné à nouveau.</p>
        <div class="actions">
            <a class="btn btn-primary" href="<?= e($self . '?nouveau=1') ?>">Corriger et renvoyer mon dossier</a>
        </div>
    </div>

<?php elseif ($view === 'departed'): ?>
    <div class="card">
        <span class="pill pill-departed"><?= $last['status'] === 'dead' ? 'Mort RP' : 'Parti' ?></span>
        <h1><?= e($last['first_name'] . ' ' . $last['last_name']) ?> ne fait plus partie du Benny's</h1>
        <p>Ton accès au site est désactivé pour ce personnage.</p>
        <?php if ($last['status'] !== 'dead'): ?>
            <p class="hint">Pour une réembauche de ce même personnage, contacte la direction : elle peut te réintégrer directement.</p>
        <?php endif; ?>
        <p>Si tu reviens avec un <strong>nouveau personnage</strong>, dépose un nouveau dossier. Il sera examiné comme une nouvelle inscription.</p>
        <div class="actions">
            <a class="btn btn-primary" href="<?= e($self . '?nouveau=1') ?>">Nouveau dossier</a>
        </div>
    </div>

<?php else: ?>
    <form class="card form" method="post" action="<?= e($self) ?>" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="<?= e($mode) ?>">

        <h1><?= $mode === 'update' ? 'Modifier mon dossier' : 'Dossier d\'inscription' ?></h1>
        <p class="hint">Remplis les informations de ton personnage. Ton dossier sera examiné par un gradé avant que tu aies accès au site.</p>
        <?php if ($mode !== 'update' && NotionImport::unlinkedCount() > 0): ?>
            <div class="notice"><strong>Tu travaillais déjà au Benny's avant le site ?</strong> Remplis quand même ce dossier, avec <strong>ton vrai UUID</strong> : un gradé le rattachera à ta fiche existante. Tu gardes ton grade et ta date d'arrivée.</div>
        <?php endif; ?>

        <?php if (isset($errors['_form'])): ?>
            <div class="flash flash-error"><?= e($errors['_form']) ?></div>
        <?php elseif ($errors !== []): ?>
            <div class="flash flash-error">Certaines informations sont à corriger (en rouge ci-dessous).</div>
        <?php endif; ?>

        <h2>Personnage</h2>
        <div class="grid-2">
            <label<?= $cls('first_name') ?>>Prénom
                <input type="text" name="first_name" value="<?= e($values['first_name']) ?>" maxlength="64" required autocomplete="off">
                <?= $err('first_name') ?>
            </label>
            <label<?= $cls('last_name') ?>>Nom
                <input type="text" name="last_name" value="<?= e($values['last_name']) ?>" maxlength="64" required autocomplete="off">
                <?= $err('last_name') ?>
            </label>
            <label<?= $cls('phone') ?>>Téléphone
                <input type="tel" name="phone" value="<?= e($values['phone']) ?>" maxlength="32" required autocomplete="off">
                <small>Ton numéro en jeu.</small>
                <?= $err('phone') ?>
            </label>
            <label<?= $cls('birth_date') ?>>Date de naissance
                <input type="date" name="birth_date" value="<?= e($values['birth_date']) ?>" min="1900-01-01" max="<?= e(date('Y-m-d')) ?>" required>
                <?= $err('birth_date') ?>
            </label>
            <label<?= $cls('game_uuid') ?>>UUID
                <input type="text" name="game_uuid" value="<?= e($values['game_uuid']) ?>" maxlength="24" inputmode="numeric" pattern="[0-9 ]*" required autocomplete="off">
                <small>C'est ton ID Skyfa, visible en bas à droite de ton écran en jeu ou dans le F4.</small>
                <?= $err('game_uuid') ?>
            </label>
            <label<?= $cls('rib') ?>>RIB
                <input type="text" name="rib" value="<?= e($values['rib']) ?>" maxlength="70" inputmode="numeric" pattern="[0-9 ]*" required autocomplete="off">
                <small>Chiffres uniquement.</small>
                <?= $err('rib') ?>
            </label>
            <label class="span-2<?= isset($errors['license_url']) ? ' has-error' : '' ?>">Permis (lien vers l'image)
                <input type="url" name="license_url" value="<?= e($values['license_url']) ?>" maxlength="500" placeholder="https://i.imgur.com/exemple.png" required autocomplete="off">
                <small>Lien direct vers l'image, qui se termine par .png, .jpg, .jpeg, .webp ou .gif. Héberge-la sur un site d'images (Imgur par exemple) : les liens Discord expirent.</small>
                <?= $err('license_url') ?>
            </label>
            <?php $photoVal = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string) ($_POST['photo_url'] ?? '') : (string) ($account['custom_avatar_url'] ?? ''); ?>
            <label class="span-2<?= isset($errors['photo_url']) ? ' has-error' : '' ?>">Photo de profil <span class="hint-inline">(facultatif)</span>
                <span class="input-row"><?= avatar_img((string) ($account['discord_avatar_url'] ?? $account['avatar_url'] ?? ''), 36) ?>
                    <input type="url" name="photo_url" value="<?= e($photoVal) ?>" maxlength="500" placeholder="vide = ta photo Discord" autocomplete="off"></span>
                <small>Par défaut, le site affiche ta photo Discord. Tu peux mettre à la place le lien d'une image (https, hors Discord). Tu pourras la changer plus tard depuis ta fiche.</small>
                <?= $err('photo_url') ?>
            </label>
        </div>

        <h2>Créneaux horaires</h2>
        <p class="hint">Choisis ton créneau pour chaque jour : tu devras y faire au moins <?= e(fmt_minutes(Settings::int('daily_quota_minutes', 90))) ?> de service. Une fois embauché, un changement de créneau passera par une validation.</p>

        <?php if ($slots === []): ?>
            <div class="flash flash-error">Aucun créneau n'est configuré. Préviens la direction du Benny's.</div>
        <?php else: ?>
            <div class="slot-all">
                <label for="slot-all">Même créneau tous les jours</label>
                <select id="slot-all">
                    <option value="">—</option>
                    <?php foreach ($slots as $slot): ?>
                        <option value="<?= (int) $slot['id'] ?>"><?= e($slot['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <table class="slot-table<?= isset($errors['slot']) ? ' has-error' : '' ?>">
                <?php foreach (Signup::WEEKDAYS as $day => $label): ?>
                    <tr>
                        <th><label for="slot-<?= $day ?>"><?= e($label) ?></label></th>
                        <td>
                            <select id="slot-<?= $day ?>" name="slot[<?= $day ?>]" class="slot-day" required>
                                <option value="">Choisir…</option>
                                <?php foreach ($slots as $slot): ?>
                                    <option value="<?= (int) $slot['id'] ?>"<?= (int) ($values['slot'][$day] ?? 0) === (int) $slot['id'] ? ' selected' : '' ?>><?= e($slot['label']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </table>
            <?= $err('slot') ?>
        <?php endif; ?>

        <div class="actions">
            <button class="btn btn-primary" type="submit"><?= $mode === 'update' ? 'Enregistrer les modifications' : 'Envoyer mon dossier' ?></button>
            <?php if ($isPending || $state !== Signup::STATE_NONE): ?>
                <a class="btn" href="<?= e($state === Signup::STATE_STAFF && !$isPending ? url('') : $self) ?>">Annuler</a>
            <?php endif; ?>
        </div>
    </form>

    <script>
    // « Même créneau tous les jours » : remplit les sept listes d'un coup.
    document.getElementById('slot-all')?.addEventListener('change', function () {
        if (!this.value) return;
        document.querySelectorAll('.slot-day').forEach(s => { s.value = this.value; });
    });
    </script>
<?php endif; ?>

</main>
<?php
render_footer();
