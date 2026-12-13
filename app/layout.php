<?php
/**
 * Éléments d'affichage partagés : barre du haut, avatar, dates.
 */

declare(strict_types=1);

/** Nom affiché d'un compte Discord (nom d'affichage, sinon identifiant). */
function account_name(array $account): string
{
    return (string) (($account['discord_global_name'] ?? '') ?: ($account['discord_username'] ?? ''));
}

/**
 * Avatar Discord. Si l'image ne charge plus (avatar changé depuis la
 * dernière connexion), le navigateur affiche l'avatar par défaut de Discord.
 */
function avatar_img(?string $url, int $size = 32, string $alt = ''): string
{
    $fallback = 'https://cdn.discordapp.com/embed/avatars/0.png';
    return '<img class="avatar" src="' . e($url ?: $fallback) . '" alt="' . e($alt) . '"'
        . ' width="' . $size . '" height="' . $size . '" loading="lazy" referrerpolicy="no-referrer"'
        . ' onerror="this.onerror=null;this.src=\'' . $fallback . '\'">';
}

/** Date SQL (AAAA-MM-JJ) au format JJ/MM/AAAA. */
function fmt_date(?string $date): string
{
    if (!$date) {
        return '—';
    }
    $d = date_create($date);
    return $d ? $d->format('d/m/Y') : '—';
}

/** Date et heure SQL au format JJ/MM/AAAA à HH:MM. */
function fmt_datetime(?string $datetime): string
{
    if (!$datetime) {
        return '—';
    }
    $d = date_create($datetime);
    return $d ? $d->format('d/m/Y à H:i') : '—';
}

/** Durée en minutes au format « 1 h 30 », « 45 min », « 2 h ». */
function fmt_minutes(int $minutes): string
{
    $h = intdiv($minutes, 60);
    $m = $minutes % 60;
    if ($h === 0) {
        return $m . ' min';
    }
    return $m === 0 ? $h . ' h' : sprintf('%d h %02d', $h, $m);
}

/**
 * Barre latérale + barre du haut des pages connectées (direction artistique A).
 * $current : identifiant de la page active ('garage', 'home', 'hours', 'team', 'compta', 'settings').
 * Affiche aussi, sous la barre du haut, le bandeau « Passez votre visite médicale »
 * tant que l'employé connecté ne l'a pas renseignée.
 */
function render_topbar(array $account, string $current = ''): void
{
    // [id, libellé, lien, compteur, titre du compteur, icône]
    $sections = [];
    if (Signup::hasAccess($account)) {
        $garage = [];
        if (Permissions::can('garage.view')) {
            $garage[] = ['garage', 'Garage', url(''), 0, '', 'garage'];
        } else {
            $garage[] = ['home', 'Accueil', url(''), 0, '', 'garage'];
        }
        $sections[] = ['Garage', 'var(--sec-garage)', $garage];

        if (Team::canOpenPage($account)) {
            // Badge : inscriptions et demandes de créneau à traiter
            // + propositions de la discipline (avertissements à passer inactifs, licenciements proposés).
            $todo = (Permissions::can('team.validate_signup') ? Signup::pendingCount() : 0) + Hours::pendingCount() + Hours::pendingAbsenceCount()
                + Discipline::pendingCount($account);
            $sections[] = ['Équipe', 'var(--sec-team)', [['team', 'Employés', url('equipe/'), $todo, 'À traiter', 'users']]];
        }

        $compta = [];
        if (Permissions::can('compta.view')) {
            $compta[] = ['compta', 'Semaine', url('compta/'), 0, '', 'dollar'];
            $compta[] = ['taxes', 'Impôts', url('compta/impots.php'), 0, '', 'percent'];
        }
        if (Permissions::can('hours.view')) {
            $compta[] = ['hours', 'Tableau des heures', url('heures/'), 0, '', 'clock'];
        }
        if ($compta) {
            $sections[] = ['Compta', 'var(--sec-compta)', $compta];
        }

        if (settings_sections() !== []) {
            $sections[] = ['Administration', 'var(--sec-admin)', [['settings', 'Réglages', url('reglages/'), 0, '', 'sliders']]];
        }
    }

    $icons = [
        'garage'  => 'M3 21V9l9-6 9 6v12M7 21v-8h10v8M7 17h10',
        'users'   => 'M16 20v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 10a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM22 20v-2a4 4 0 0 0-3-3.9M16 2.1a4 4 0 0 1 0 7.8',
        'dollar'  => 'M12 2v20M17 6H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6',
        'clock'   => 'M12 7v5l3 2M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0z',
        'sliders' => 'M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12M14 4v4M8 10v4M16 16v4',
        'percent' => 'M19 5L5 19M6.5 9a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5zM17.5 20a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5z',
    ];
    $crumbs = ['garage' => 'Garage', 'home' => 'Accueil', 'hours' => 'Tableau des heures', 'team' => 'Équipe', 'compta' => 'Compta', 'taxes' => 'Impôts', 'settings' => 'Réglages'];
    $days   = ['DIM.', 'LUN.', 'MAR.', 'MER.', 'JEU.', 'VEN.', 'SAM.'];
    $months = ['JANV.', 'FÉVR.', 'MARS', 'AVR.', 'MAI', 'JUIN', 'JUIL.', 'AOÛT', 'SEPT.', 'OCT.', 'NOV.', 'DÉC.'];
    $today  = $days[(int) date('w')] . ' ' . date('j') . ' ' . $months[(int) date('n') - 1];
    $logo   = brand_logo();
    ?>
<aside class="sidebar" id="sidebar" aria-label="Navigation principale">
    <a class="sb-brand" href="<?= e(url('')) ?>">
        <?php if ($logo !== ''): ?>
            <?= $logo ?>
        <?php else: ?>
            <span class="sb-logo">Benny's</span>
            <span class="sb-logo-sub">Original Motor Works</span>
        <?php endif; ?>
    </a>
    <?php if ($sections): ?>
        <nav class="sb-nav">
            <?php foreach ($sections as [$secLabel, $secColor, $items]): ?>
                <div class="sb-sec">
                    <div class="sb-sec-label"><span class="sb-sec-bar" style="background:<?= e($secColor) ?>"></span><span class="sb-text"><?= e($secLabel) ?></span></div>
                    <?php foreach ($items as [$id, $label, $href, $count, $countTitle, $icon]): ?>
                        <a class="sb-item<?= $id === $current ? ' active' : '' ?>" href="<?= e($href) ?>"<?= $id === $current ? ' aria-current="page"' : '' ?> title="<?= e($label) ?>">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="<?= $icons[$icon] ?>"/></svg>
                            <span class="sb-text"><?= e($label) ?></span>
                            <?php if ($count > 0): ?><span class="count" title="<?= e($countTitle) ?>"><?= (int) $count ?></span><?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>
    <div class="sb-foot">
        <?= avatar_img($account['avatar_url'] ?? null, 36) ?>
        <div class="sb-who sb-text">
            <b><?= e(account_name($account)) ?></b>
            <?php if ((int) $account['is_superadmin'] === 1): ?><small>Super-admin</small><?php endif; ?>
        </div>
        <form class="sb-logout" method="post" action="<?= e(url('auth/logout.php')) ?>">
            <?= csrf_field() ?>
            <button class="sb-icon-btn" type="submit" title="Déconnexion" aria-label="Déconnexion">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/></svg>
            </button>
        </form>
    </div>
</aside>
<div class="sb-scrim" data-sidebar-close></div>
<header class="topbar">
    <button class="topbar-btn" type="button" data-sidebar-toggle aria-controls="sidebar" aria-label="Replier ou ouvrir le menu">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M3 5h18M3 12h18M3 19h18"/></svg>
    </button>
    <nav class="crumbs" aria-label="Fil d'Ariane">
        <span>Benny's</span><span aria-hidden="true">/</span><strong><?= e($crumbs[$current] ?? 'Accueil') ?></strong>
    </nav>
    <div class="topbar-user">
        <span class="date-badge"><?= e($today) ?></span>
        <?= theme_button((string) ($account['theme'] ?? 'auto')) ?>
    </div>
</header>
<?php
    static $sidebarScript = false;
    if (!$sidebarScript) {
        $sidebarScript = true;
        ?>
<script>
(function () {
    var root = document.documentElement;
    var mobile = window.matchMedia('(max-width: 900px)');
    document.addEventListener('click', function (ev) {
        if (ev.target.closest('[data-sidebar-toggle]')) {
            if (mobile.matches) {
                root.classList.toggle('sb-open');
            } else {
                var collapsed = root.classList.toggle('sb-collapsed');
                try { localStorage.setItem('bennys-sidebar', collapsed ? 'collapsed' : 'open'); } catch (e) {}
            }
        } else if (ev.target.closest('[data-sidebar-close]')) {
            root.classList.remove('sb-open');
        }
    });
    document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape') root.classList.remove('sb-open');
    });
})();
</script>
<?php
    }
    // Super-admin : problème de connexion Discord (configuration fausse, refus en série…).
    if ((int) ($account['is_superadmin'] ?? 0) === 1 || Permissions::can('settings.general')) {
        $dProblem = Discord::configProblem();
        $dLast = Discord::lastError();
        if ($dProblem !== null || $dLast !== null) {
            ?>
<div class="med-banner med-banner-error" role="alert">
    <strong>Connexion Discord à vérifier.</strong>
    <span><?= e($dProblem ?? (string) $dLast['message']) ?><?= $dProblem === null && !empty($dLast['at']) ? ' (le ' . e(fmt_datetime((string) $dLast['at'])) . ')' : '' ?> Les personnes déjà connectées gardent leur session, mais plus personne ne peut se connecter tant que ce n'est pas corrigé dans <?= e(config_location()) ?>.</span>
</div>
<?php
        }
    }
    $missing = Signup::hasAccess($account) ? Team::missingMedical($account) : null;
    if ($missing !== null) {
        $href = url('equipe/?fiche=' . (int) $missing['id'] . '&modifier=1#infos');
        ?>
<div class="med-banner" role="status">
    <strong>Passez votre visite médicale.</strong>
    <span>Une fois faite, ajoute le lien de l'image sur ta fiche.</span>
    <a class="btn btn-small" href="<?= e($href) ?>">Ajouter le lien</a>
</div>
<?php
    }
}

/** Montant entier au format « 55 000 $ ». */
function fmt_amount(?int $amount): string
{
    return $amount === null ? '—' : number_format($amount, 0, ',', "\u{202F}") . "\u{00A0}$";
}

/** Minutes → valeur d'un champ « heures » (« 10,5 », « 10 », « 10h25 »). */
function fmt_hours_input(int $minutes): string
{
    if ($minutes % 60 === 0) {
        return (string) intdiv($minutes, 60);
    }
    if (($minutes * 10) % 60 === 0) {
        return str_replace('.', ',', (string) ($minutes / 60));
    }
    return sprintf('%dh%02d', intdiv($minutes, 60), $minutes % 60);
}

/** Pastille de couleur (grade, pôle). */
function color_dot(?string $color): string
{
    $c = preg_match('/^#[0-9a-fA-F]{6}$/', (string) $color) ? $color : '#6b7280';
    return '<span class="dot" style="background:' . e($c) . '"></span>';
}

/** Étiquette de grade colorée. */
function grade_chip(string $name, ?string $color): string
{
    return '<span class="chip">' . color_dot($color) . e($name) . '</span>';
}

// =============================================================================
// Réglages : sections, navigation, panneau latéral
// =============================================================================

/**
 * Sections des Réglages accessibles au compte connecté.
 * [id => [titre, chemin, description]]
 */
function settings_sections(): array
{
    $all = [
        'grades'      => ['Grades', 'reglages/grades.php', 'Hiérarchie, couleurs, pôle, plafond, rémunération et créneau.', Permissions::can('settings.grades')],
        'poles'       => ['Pôles', 'reglages/poles.php', 'Regroupent les grades, donnent des permissions par défaut, répartissent les salaires direction / salariés.', Permissions::can('settings.poles')],
        'niveaux'     => ['Niveaux de plafond', 'reglages/niveaux.php', 'Une colonne par niveau dans le tableau des paliers de plafond.', Permissions::can('settings.levels')],
        'externes'    => ['Grades externes', 'reglages/externes.php', 'Staff du serveur et développeur : hors effectif, compta et heures.', Permissions::can('settings.grades') || Permissions::can('settings.external')],
        'permissions' => ['Permissions', 'reglages/permissions.php', 'Pages × actions, avec une portée : rien, soi-même, son pôle, tout.', Permissions::can('settings.permissions')],
        'creneaux'    => ['Créneaux et quotas', 'reglages/creneaux.php', 'Créneaux horaires proposés aux employés, quota journalier et malus pour quota raté.', Permissions::can('settings.slots')],
        'departs'     => ['Départs', 'reglages/departs.php', 'Salaire de la semaine versé ou annulé par défaut, selon le motif du départ.', Permissions::can('settings.general')],
        'impots'      => ['Impôts et règles fiscales', 'compta/impots.php', 'Un ou plusieurs impôts : base (CA, bénéfice, solde…), barème « jusqu\'à » ou « à partir de », taux unique ou par tranches, date d\'entrée en vigueur ; base du plafond et champs du formulaire d\'impôts.', Permissions::can('compta.view') && Permissions::can('compta.brackets_manage')],
        'paliers'     => ['Paliers de plafond', 'compta/?paliers=1', 'Plafond de salaire de chaque niveau, par palier (se configurent sur la page Compta).', Permissions::can('compta.view') && Permissions::can('compta.brackets_manage')],
        'depenses'    => ['Dépenses fixes', 'compta/?depenses_fixes=1', 'Dépenses qui réapparaissent chaque semaine, à cocher quand elles sont payées.', Permissions::can('compta.view') && (Permissions::can('settings.fixed_expenses') || Permissions::can('compta.expenses_manage'))],
        'apparence'   => ['Apparence', 'reglages/apparence.php', 'Logos du site : un pour le jour et un pour la nuit, ou un seul pour les deux.', Permissions::can('settings.general')],
        'garage'      => ['Garage et pointeuse', 'reglages/garage.php', 'Zones et stands du tableau, délai de pause, fréquence radio.', Permissions::can('settings.zones') || Permissions::can('settings.general') || Permissions::can('garage.edit_radio')],
        'avertissements' => ['Avertissements', 'reglages/avertissements.php', 'Types d\'avertissement et leur malus, délai avant de passer inactif, seuil de licenciement proposé.', Permissions::can('settings.warning_types')],
        'journal'     => ['Journal d\'activité', 'reglages/journal.php', 'Qui a fait quoi, quand, avant et après. Chaque action s\'annule d\'un bouton.', Permissions::can('log.view')],
        'import'      => ['Import Notion', 'reglages/import-notion.php', 'Reprendre la table des employés depuis un export CSV de Notion, puis rattacher chacun à son compte Discord.', Permissions::can('team.import')],
        'test'        => ['Données de test', 'reglages/donnees-test.php', 'Un jeu de fausses données qui se charge d\'un clic et se supprime d\'un clic.', Permissions::can('testdata.manage')],
        'personnage'  => ['Mon personnage', 'reglages/mon-personnage.php', 'Super-administrateur : lier ton compte à une fiche du Benny\'s, ou t\'en créer une.', Auth::isSuperAdmin()],
        'corbeille'   => ['Corbeille', 'reglages/corbeille.php', 'Rien n\'est supprimé : employés, contrats, dépenses, pointages, avertissements… se restaurent ici.', Permissions::can('trash.view')],
    ];
    $sections = [];
    foreach ($all as $id => [$title, $path, $description, $allowed]) {
        if ($allowed) {
            $sections[$id] = [$title, $path, $description];
        }
    }
    return $sections;
}

/** Ouvre une page des Réglages : en-tête, barre du haut, menu latéral. */
function settings_page_start(array $account, string $title, string $current): void
{
    render_header($title . ' · Réglages', ['theme' => $account['theme']]);
    render_topbar($account, 'settings');
    echo '<main class="page page-wide settings-layout">';
    echo '<nav class="settings-nav" aria-label="Réglages"><a class="settings-nav-title" href="' . e(url('reglages/')) . '">Réglages</a>';
    foreach (settings_sections() as $id => [$label, $path]) {
        $active = $id === $current ? ' class="active" aria-current="page"' : '';
        echo '<a href="' . e(url($path)) . '"' . $active . '>' . e($label) . '</a>';
    }
    echo '</nav><div class="settings-main">';
}

/** Ferme une page des Réglages. */
function settings_page_end(): void
{
    echo '</div></main>';
    echo '<script src="' . e(asset_url('assets/js/settings.js')) . '" defer></script>';
    render_footer();
}

/** Ouvre un panneau latéral (fiche, formulaire). Fermer = revenir à $closeUrl. $class : ex. « drawer-wide ». */
function drawer_start(string $title, string $closeUrl, string $subtitle = '', string $class = ''): void
{
    echo '<div class="drawer-layer" data-close-url="' . e($closeUrl) . '">';
    echo '<a class="drawer-scrim" href="' . e($closeUrl) . '" aria-label="Fermer le panneau"></a>';
    echo '<aside class="drawer' . ($class !== '' ? ' ' . e($class) : '') . '" role="dialog" aria-modal="true" aria-labelledby="drawer-title">';
    echo '<header class="drawer-head"><div><h2 id="drawer-title">' . e($title) . '</h2>';
    if ($subtitle !== '') {
        echo '<div class="hint">' . $subtitle . '</div>';
    }
    echo '</div><a class="btn btn-small" href="' . e($closeUrl) . '">Fermer</a></header><div class="drawer-body">';
}

/** Ferme le panneau latéral. */
function drawer_end(): void
{
    echo '</div></aside></div>';
}

/**
 * Bloc « Rattacher à un employé importé de Notion », affiché sur un dossier
 * d'inscription en attente (fiche Équipe et page Inscriptions).
 * $hidden : champs cachés en plus (ex. retour vers la liste filtrée).
 */
function render_import_link(array $dossier, string $action, string $hidden = ''): string
{
    $unlinked = NotionImport::unlinked();
    if ($unlinked === []) {
        return '';
    }
    $matches = NotionImport::matchesFor($dossier, $unlinked);
    $matchIds = array_map(fn ($m) => (int) $m['person']['id'], $matches);
    $label = function (array $u): string {
        return trim($u['first_name'] . ' ' . $u['last_name']) . ($u['grade_name'] ? ' · ' . $u['grade_name'] : '')
            . ($u['game_uuid'] ? ' · UUID ' . $u['game_uuid'] : '') . ($u['hired_at'] ? ' · arrivé(e) le ' . fmt_date($u['hired_at']) : '');
    };

    $options = '';
    foreach ($matches as $m) {
        $options .= '<option value="' . (int) $m['person']['id'] . '">' . e($label($m['person']) . ' (' . $m['why'] . ')') . '</option>';
    }
    $others = array_filter($unlinked, fn ($u) => !in_array((int) $u['id'], $matchIds, true));
    if ($others !== []) {
        $options .= $matches !== [] ? '<optgroup label="Autres employés importés">' : '<option value="">— Choisir l\'employé importé —</option>';
        foreach ($others as $u) {
            $options .= '<option value="' . (int) $u['id'] . '">' . e($label($u)) . '</option>';
        }
        $options .= $matches !== [] ? '</optgroup>' : '';
    }

    $form = '<form class="form inline-form" method="post" action="' . e($action) . '">' . csrf_field() . $hidden
        . '<input type="hidden" name="action" value="link"><input type="hidden" name="character_id" value="' . (int) $dossier['id'] . '">'
        . '<label>Fiche importée<select name="imported_id" required>' . $options . '</select></label>'
        . '<button class="btn btn-primary" type="submit">Rattacher à cette fiche</button></form>'
        . '<p class="hint">Le joueur récupère sa fiche de Notion (grade et date d\'arrivée gardés). Les champs vides de la fiche sont complétés avec le dossier, et les créneaux du dossier sont repris. Le dossier en double est classé. Annulable depuis le journal.</p>';

    if ($matches !== []) {
        $m = $matches[0];
        return '<div class="notice link-match"><strong>Ce dossier correspond à un employé importé de Notion</strong> : '
            . e(trim($m['person']['first_name'] . ' ' . $m['person']['last_name'])) . ' (' . e($m['why']) . ').'
            . ' Rattache-le plutôt que de le valider, pour garder son grade et son ancienneté.' . $form . '</div>';
    }
    return '<details class="link-match"><summary class="btn btn-small">Ancien employé importé de Notion ?</summary>'
        . '<p class="hint">Si ce joueur travaillait déjà au Benny\'s avant le site, rattache son dossier à sa fiche importée plutôt que de le valider.</p>'
        . $form . '</details>';
}

// =============================================================================
// Thème jour / nuit et logos
// =============================================================================

/**
 * Logo du site selon le thème : un logo pour le jour et un pour la nuit, ou un
 * seul pour les deux (Réglages → Apparence). Chaîne vide s'il n'y en a aucun
 * (la marque s'affiche alors en texte).
 */
function brand_logo(string $class = ''): string
{
    $day   = (string) Settings::get('logo_light_url', '');
    $night = (string) Settings::get('logo_dark_url', '');
    $img = fn (string $src, string $extra) => '<img class="' . trim($class . ' ' . $extra) . '" src="' . e($src) . '" alt="Benny\'s" referrerpolicy="no-referrer">';
    if ($day !== '' && $night !== '' && $day !== $night) {
        return $img($day, 'logo-day') . $img($night, 'logo-night');
    }
    $one = $day !== '' ? $day : $night;
    return $one === '' ? '' : $img($one, '');
}

/**
 * Bouton du thème dans l'en-tête : automatique → jour → nuit → automatique.
 * Fonctionne sans JavaScript (formulaire) ; avec, le changement est immédiat.
 */
function theme_button(string $theme): string
{
    $theme = in_array($theme, ['auto', 'light', 'dark'], true) ? $theme : 'auto';
    $labels = ['auto' => 'Thème : automatique (suit l\'appareil)', 'light' => 'Thème : jour', 'dark' => 'Thème : nuit'];
    $next = ['auto' => 'light', 'light' => 'dark', 'dark' => 'auto'][$theme];
    $icons = [
        'auto'  => '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><circle cx="12" cy="12" r="8" fill="none" stroke="currentColor" stroke-width="2"/><path d="M12 4a8 8 0 0 1 0 16z" fill="currentColor"/></svg>',
        'light' => '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><circle cx="12" cy="12" r="4.5" fill="currentColor"/><g stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M12 2v2.5M12 19.5V22M2 12h2.5M19.5 12H22M4.9 4.9l1.8 1.8M17.3 17.3l1.8 1.8M4.9 19.1l1.8-1.8M17.3 6.7l1.8-1.8"/></g></svg>',
        'dark'  => '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path d="M20 14.5A8.5 8.5 0 0 1 9.5 4a8.5 8.5 0 1 0 10.5 10.5z" fill="currentColor"/></svg>',
    ];
    $html = '<form class="theme-form" method="post" action="' . e(url('auth/theme.php')) . '" data-theme-form'
        . ' data-icons="' . e((string) json_encode($icons)) . '" data-labels="' . e((string) json_encode($labels, JSON_UNESCAPED_UNICODE)) . '">'
        . csrf_field()
        . '<input type="hidden" name="theme" value="' . $next . '">'
        . '<input type="hidden" name="back" value="' . e((string) ($_SERVER['REQUEST_URI'] ?? '')) . '">'
        . '<button class="btn btn-small btn-icon" type="submit" title="' . e($labels[$theme]) . ' — cliquer pour changer" aria-label="' . e($labels[$theme]) . ' — cliquer pour changer">'
        . $icons[$theme] . '</button></form>';
    static $script = false;
    if (!$script) {
        $script = true;
        $html .= <<<'JS'
<script>
(function () {
    var order = { auto: 'light', light: 'dark', dark: 'auto' };
    document.addEventListener('submit', function (ev) {
        var form = ev.target;
        if (!form.matches('[data-theme-form]') || !window.fetch) return;
        ev.preventDefault();
        var input = form.querySelector('input[name="theme"]');
        var theme = input.value;
        var icons = JSON.parse(form.dataset.icons), labels = JSON.parse(form.dataset.labels);
        document.documentElement.setAttribute('data-theme', theme);
        var data = new FormData(form); // envoie le thème choisi, avant de préparer le clic suivant
        fetch(form.action, { method: 'POST', body: data, headers: { 'X-Requested-With': 'fetch' }, credentials: 'same-origin' });
        var btn = form.querySelector('button');
        btn.innerHTML = icons[theme];
        btn.title = labels[theme] + ' — cliquer pour changer';
        btn.setAttribute('aria-label', btn.title);
        input.value = order[theme];
    });
})();
</script>
JS;
    }
    return $html;
}
