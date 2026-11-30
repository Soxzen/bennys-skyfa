<?php
/**
 * Accueil des Réglages : une carte par section accessible.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

$account  = Auth::requireAccess();
$sections = settings_sections();
if ($sections === []) {
    render_message('Accès refusé', 'Ton grade ne te donne accès à aucun réglage.', 403, url(''), 'Retour à l\'accueil');
}

settings_page_start($account, 'Réglages', '');
?>
<h1>Réglages</h1>
<div class="settings-cards">
    <?php foreach ($sections as [$title, $path, $description]): ?>
        <a class="card settings-card" href="<?= e(url($path)) ?>">
            <h2><?= e($title) ?></h2>
            <p class="hint"><?= e($description) ?></p>
        </a>
    <?php endforeach; ?>
</div>
<?php
settings_page_end();
