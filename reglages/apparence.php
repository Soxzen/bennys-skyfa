<?php
/**
 * Réglages → Apparence (settings.general) : logos du site.
 *
 * Un logo pour le jour et un pour la nuit, ou un seul pour les deux.
 * Le site n'héberge aucun fichier : ce sont des liens directs vers des images
 * hébergées ailleurs (Imgur…), pas sur Discord (les liens expirent).
 * Le thème jour / nuit, lui, se choisit par chacun avec le bouton de l'en-tête.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';
require BASE_PATH . '/app/settings_views.php';

$account = Auth::requireAccess();
Permissions::require('settings.general');

$self = url('reglages/apparence.php');
$keys = ['logo_light_url' => 'Le logo de jour', 'logo_dark_url' => 'Le logo de nuit'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check()) {
        flash('error', 'Le formulaire a expiré. Recommence.');
        redirect($self);
    }
    $new = [];
    $errors = [];
    foreach ($keys as $key => $label) {
        $value = trim((string) ($_POST[$key] ?? ''));
        $why = Signup::checkImageUrl($value);
        if ($why !== null) {
            $errors[$key] = $label . ' : ' . mb_strtolower(mb_substr($why, 0, 1)) . mb_substr($why, 1);
        }
        $new[$key] = $value;
    }
    if ($errors !== []) {
        keep_old($_POST, $errors);
        flash('error', implode(' ', $errors));
        redirect($self);
    }
    $before = [];
    $after = [];
    foreach ($new as $key => $value) {
        $old = (string) Settings::get($key, '');
        if ($old !== $value) {
            $before[$key] = $old;
            $after[$key] = $value;
            Settings::set($key, $value, (int) $account['id']);
        }
    }
    if ($after === []) {
        flash('success', 'Aucun changement.');
    } else {
        $log = ActivityLog::record('settings.logos', 'settings', null, $before, $after, 'Logos du site modifiés');
        flash_undo('Logos enregistrés.', $log);
    }
    redirect($self);
}

$old = take_old();
$errors = $old['errors'] ?? [];
$values = [];
foreach ($keys as $key => $_) {
    $values[$key] = array_key_exists($key, $old['input'] ?? []) ? (string) $old['input'][$key] : (string) Settings::get($key, '');
}
$day = $values['logo_light_url'];
$night = $values['logo_dark_url'] !== '' ? $values['logo_dark_url'] : $day;

settings_page_start($account, 'Apparence', 'apparence');
?>
<div class="section-head">
    <div>
        <h1>Apparence</h1>
        <p class="hint">Les logos s'affichent en haut de chaque page et sur la page de connexion. Le thème jour / nuit se choisit par chacun, avec le bouton à côté de son nom en haut à droite (par défaut, le site suit le réglage de l'appareil).</p>
    </div>
</div>

<section class="card">
    <h2>Logos</h2>
    <form class="form" method="post" action="<?= e($self) ?>">
        <?= csrf_field() ?>
        <label<?= error_class($errors, 'logo_light_url') ?>>Logo de jour (fond clair)
            <input type="url" name="logo_light_url" value="<?= e($values['logo_light_url']) ?>" placeholder="https://i.imgur.com/....png" maxlength="500">
            <?= field_error($errors, 'logo_light_url') ?>
        </label>
        <label<?= error_class($errors, 'logo_dark_url') ?>>Logo de nuit (fond sombre) — facultatif
            <input type="url" name="logo_dark_url" value="<?= e($values['logo_dark_url']) ?>" placeholder="Vide = le logo de jour sert aussi la nuit" maxlength="500">
            <?= field_error($errors, 'logo_dark_url') ?>
        </label>
        <p class="hint">Lien direct vers l'image (il finit par .png, .jpg, .webp…), hébergée sur un site d'images comme Imgur : le site n'héberge aucun fichier, et les liens Discord expirent. Un PNG à fond transparent rend mieux. Les deux champs vides : le nom « Benny's » s'affiche en texte.</p>

        <div class="logo-preview" aria-label="Aperçu">
            <div class="on-light">
                <?php if ($day !== ''): ?><img src="<?= e($day) ?>" alt="Logo de jour" referrerpolicy="no-referrer"><?php else: ?><span class="brand">Benny's<span class="brand-dot">.</span></span><?php endif; ?>
                <small>Aperçu jour</small>
            </div>
            <div class="on-dark">
                <?php if ($night !== ''): ?><img src="<?= e($night) ?>" alt="Logo de nuit" referrerpolicy="no-referrer"><?php else: ?><span class="brand" style="color:#f2f2f3">Benny's<span class="brand-dot">.</span></span><?php endif; ?>
                <small>Aperçu nuit</small>
            </div>
        </div>

        <div class="actions"><button class="btn btn-primary" type="submit">Enregistrer</button></div>
    </form>
</section>
<?php
settings_page_end();
