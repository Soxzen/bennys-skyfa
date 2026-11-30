<?php
/**
 * Morceaux d'affichage partagés par les pages des Réglages
 * (formulaires de grade, barre d'ordre, corbeille de section).
 * Inclus uniquement par les pages reglages/*.php.
 */

declare(strict_types=1);

/** Message d'erreur sous un champ. */
function field_error(array $errors, string $field): string
{
    return isset($errors[$field]) ? '<span class="field-error">' . e($errors[$field]) . '</span>' : '';
}

/** Classe CSS d'un champ en erreur. */
function error_class(array $errors, string $field): string
{
    return isset($errors[$field]) ? ' class="has-error"' : '';
}

/** Valeurs d'un grade pour le formulaire (depuis la base). */
function grade_form_values(?array $grade): array
{
    if ($grade === null) {
        return [
            'name' => '', 'color' => '#6b7280', 'pole_id' => '', 'salary_level_id' => '',
            'pay_mode' => 'variable', 'quota' => '10,5', 'base_amount' => '', 'rate_per_hour' => '',
            'default_fixed_amount' => '', 'subject_to_slot' => '1',
        ];
    }
    return [
        'name' => $grade['name'],
        'color' => $grade['color'],
        'pole_id' => (string) $grade['pole_id'],
        'salary_level_id' => (string) $grade['salary_level_id'],
        'pay_mode' => $grade['pay_mode'],
        'quota' => fmt_hours_input((int) $grade['quota_minutes']),
        'base_amount' => (string) $grade['base_amount'],
        'rate_per_hour' => (string) $grade['rate_per_hour'],
        'default_fixed_amount' => $grade['default_fixed_amount'] === null ? '' : (string) $grade['default_fixed_amount'],
        'subject_to_slot' => (string) $grade['subject_to_slot'],
    ];
}

/** Valeurs du formulaire, en reprenant la saisie refusée s'il y en a une. */
function grade_form_with_old(?array $grade, array $oldInput): array
{
    $values = grade_form_values($grade);
    if ($oldInput === []) {
        return $values;
    }
    foreach ($values as $key => $_) {
        if (array_key_exists($key, $oldInput)) {
            $values[$key] = (string) $oldInput[$key];
        }
    }
    $values['subject_to_slot'] = !empty($oldInput['subject_to_slot']) ? '1' : '0'; // case décochée = absente du POST
    return $values;
}

/**
 * Formulaire d'un grade (création ou modification).
 * $external : grade externe (nom et couleur seulement).
 */
function render_grade_form(string $action, array $v, array $errors, bool $external, ?int $id, string $submitLabel): void
{
    $poles  = Organization::poles();
    $levels = Organization::levels();
    ?>
    <form class="form" method="post" action="<?= e($action) ?>" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="<?= $id === null ? 'create' : 'update' ?>">
        <?php if ($id !== null): ?><input type="hidden" name="id" value="<?= $id ?>"><?php endif; ?>

        <div class="grid-2">
            <label<?= error_class($errors, 'name') ?>>Nom
                <input type="text" name="name" maxlength="64" required value="<?= e((string) $v['name']) ?>" autofocus>
                <?= field_error($errors, 'name') ?>
            </label>
            <label<?= error_class($errors, 'color') ?>>Couleur
                <span class="color-field">
                    <input type="color" name="color" value="<?= e((string) $v['color']) ?>">
                    <span class="hint">Affichée sur les pastilles du Garage, l'équipe, la compta…</span>
                </span>
                <?= field_error($errors, 'color') ?>
            </label>
        </div>

        <?php if (!$external): ?>
            <div class="grid-2">
                <label<?= error_class($errors, 'pole_id') ?>>Pôle
                    <select name="pole_id" required>
                        <option value="">— Choisir —</option>
                        <?php foreach ($poles as $p): ?>
                            <option value="<?= (int) $p['id'] ?>"<?= (string) $p['id'] === (string) $v['pole_id'] ? ' selected' : '' ?>><?= e($p['name']) ?><?= (int) $p['is_direction'] === 1 ? ' (direction)' : '' ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($id === null): ?><small>Le nouveau grade reçoit les permissions par défaut de ce pôle.</small><?php endif; ?>
                    <?= field_error($errors, 'pole_id') ?>
                </label>
                <label<?= error_class($errors, 'salary_level_id') ?>>Niveau de plafond
                    <select name="salary_level_id" required>
                        <option value="">— Choisir —</option>
                        <?php foreach ($levels as $l): ?>
                            <option value="<?= (int) $l['id'] ?>"<?= (string) $l['id'] === (string) $v['salary_level_id'] ? ' selected' : '' ?>><?= e($l['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?= field_error($errors, 'salary_level_id') ?>
                </label>
            </div>

            <fieldset class="fieldset" data-pay-mode>
                <legend>Rémunération</legend>
                <div class="segmented" role="radiogroup" aria-label="Mode de rémunération">
                    <label><input type="radio" name="pay_mode" value="variable"<?= $v['pay_mode'] === 'variable' ? ' checked' : '' ?>><span>Prime variable</span></label>
                    <label><input type="radio" name="pay_mode" value="fixed"<?= $v['pay_mode'] === 'fixed' ? ' checked' : '' ?>><span>Prime fixe</span></label>
                </div>
                <?= field_error($errors, 'pay_mode') ?>

                <div class="pay-variable">
                    <p class="hint">Prime = base ÷ quota × heures sous le quota ; au-delà : base + heures en plus × taux.</p>
                    <div class="grid-3">
                        <label<?= error_class($errors, 'quota') ?>>Quota (heures / semaine)
                            <input type="text" name="quota" inputmode="decimal" value="<?= e((string) $v['quota']) ?>" placeholder="10,5">
                            <?= field_error($errors, 'quota') ?>
                        </label>
                        <label<?= error_class($errors, 'base_amount') ?>>Base ($)
                            <input type="text" name="base_amount" inputmode="numeric" value="<?= e((string) $v['base_amount']) ?>" placeholder="45000">
                            <?= field_error($errors, 'base_amount') ?>
                        </label>
                        <label<?= error_class($errors, 'rate_per_hour') ?>>Taux par heure en plus ($)
                            <input type="text" name="rate_per_hour" inputmode="numeric" value="<?= e((string) $v['rate_per_hour']) ?>" placeholder="2500">
                            <?= field_error($errors, 'rate_per_hour') ?>
                        </label>
                    </div>
                </div>
                <div class="pay-fixed">
                    <label<?= error_class($errors, 'default_fixed_amount') ?>>Montant proposé par défaut ($, facultatif)
                        <input type="text" name="default_fixed_amount" inputmode="numeric" value="<?= e((string) $v['default_fixed_amount']) ?>" placeholder="Saisi chaque semaine dans la compta">
                        <small>La prime fixe se saisit chaque semaine dans la compta ; ce montant pré-remplit la case.</small>
                        <?= field_error($errors, 'default_fixed_amount') ?>
                    </label>
                </div>
            </fieldset>

            <label class="check">
                <input type="checkbox" name="subject_to_slot" value="1"<?= (string) $v['subject_to_slot'] === '1' ? ' checked' : '' ?>>
                <span>Soumis au créneau <small>Doit faire son quota journalier dans son créneau. Décoché : aucun quota d'heures (ex. haut gradés).</small></span>
            </label>
        <?php endif; ?>

        <div class="actions">
            <button class="btn btn-primary" type="submit"><?= e($submitLabel) ?></button>
        </div>
    </form>
    <?php
}

/** Formulaire caché qui enregistre un nouvel ordre (rempli par settings.js). */
function render_reorder_form(string $action, string $label = 'Enregistrer le nouvel ordre'): void
{
    ?>
    <form class="reorder-bar" method="post" action="<?= e($action) ?>" data-reorder-form hidden>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="reorder">
        <input type="hidden" name="order" value="">
        <span>L'ordre a changé.</span>
        <a class="btn btn-small" href="<?= e($action) ?>">Annuler</a>
        <button class="btn btn-small btn-primary" type="submit"><?= e($label) ?></button>
    </form>
    <?php
}

/** Poignée et flèches de déplacement d'une ligne triable. */
function sort_handle(bool $locked, string $name): string
{
    if ($locked) {
        return '<span class="drag-handle is-locked" title="Verrouillé">🔒</span>';
    }
    return '<span class="drag-handle" title="Glisser pour déplacer" aria-hidden="true">⠿</span>'
        . '<span class="move-buttons">'
        . '<button type="button" class="move-btn" data-move="up" aria-label="Monter ' . e($name) . '">▲</button>'
        . '<button type="button" class="move-btn" data-move="down" aria-label="Descendre ' . e($name) . '">▼</button>'
        . '</span>';
}

/** Section « Supprimés » avec bouton Restaurer. $rows : [id, libellé HTML, date de suppression]. */
function render_trash_section(string $title, string $action, array $rows, string $hint = ''): void
{
    if ($rows === []) {
        return;
    }
    ?>
    <details class="card trash">
        <summary><strong><?= e($title) ?></strong> <span class="hint-inline"><?= count($rows) ?></span></summary>
        <?php if ($hint !== ''): ?><p class="hint"><?= e($hint) ?></p><?php endif; ?>
        <ul class="trash-list">
            <?php foreach ($rows as [$id, $labelHtml, $deletedAt]): ?>
                <li>
                    <span><?= $labelHtml ?> <span class="hint-inline">supprimé le <?= e(fmt_datetime($deletedAt)) ?></span></span>
                    <form method="post" action="<?= e($action) ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="restore">
                        <input type="hidden" name="id" value="<?= (int) $id ?>">
                        <button class="btn btn-small" type="submit">Restaurer</button>
                    </form>
                </li>
            <?php endforeach; ?>
        </ul>
    </details>
    <?php
}

/** Petit résumé de la rémunération d'un grade (HTML, deux lignes). */
function pay_summary(array $g): string
{
    if ($g['pay_mode'] === 'fixed') {
        return '<span class="pay-mode">Prime fixe</span>'
            . ($g['default_fixed_amount'] !== null ? '<span class="pay-detail">' . e(fmt_amount((int) $g['default_fixed_amount'])) . ' par défaut</span>' : '');
    }
    return '<span class="pay-mode">Variable</span><span class="pay-detail">'
        . e(fmt_amount((int) $g['base_amount'])) . ' · +' . e(fmt_amount((int) $g['rate_per_hour'])) . '/h · '
        . e(fmt_minutes((int) $g['quota_minutes'])) . '</span>';
}

/** Zone « supprimer » en bas d'un panneau de modification de grade. */
function render_drawer_danger(array $account, array $grade, string $href, string $label): void
{
    echo '<div class="drawer-danger">';
    if (Organization::canControlGrade($account, $grade)) {
        echo '<a class="btn btn-small btn-ghost-danger" href="' . e($href) . '">' . e($label) . '</a>';
        echo '<small class="hint">Le grade part dans les grades supprimés et reste restaurable.</small>';
    } else {
        echo '<small class="hint">' . e(Organization::lockReason($account, $grade)) . ' Tu peux modifier son nom, sa couleur et sa rémunération, pas le supprimer.</small>';
    }
    echo '</div>';
}
