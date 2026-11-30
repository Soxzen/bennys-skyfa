<?php
/**
 * Assistant d'installation du site Benny's.
 *
 *   Étape 1 — Configuration : vérifie l'hébergement, teste la base, écrit config.php
 *             (en local). Sur Vercel, la configuration vient des variables d'environnement.
 *   Étape 2 — Base de données : crée les tables et les données de départ.
 *   Étape 3 — Administrateur : la première personne qui se connecte avec Discord
 *             devient super-administrateur, puis l'assistant se verrouille.
 */

declare(strict_types=1);

define('BENNYS_INSTALLER', true);
require dirname(__DIR__) . '/app/bootstrap.php';

$state  = Installer::state();
$errors = [];
$old    = [];
$self   = 'index.php';

// -----------------------------------------------------------------------------
// Traitement des formulaires
// -----------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');

    if (!csrf_check()) {
        $errors[] = 'Le formulaire a expiré. Recharge la page et recommence.';
    } elseif ($action === 'save_config' && $state === Installer::STATE_CONFIG && !Installer::onVercel()) {
        $old = array_map(fn ($v) => is_string($v) ? trim($v) : '', $_POST);

        $siteUrl  = rtrim($old['site_url'] ?? '', '/');
        $timezone = $old['timezone'] ?? 'Europe/Paris';
        $db = [
            'host' => $old['db_host'] ?? '',
            'port' => (int) ($old['db_port'] ?? 5432),
            'name' => $old['db_name'] ?? '',
            'user' => $old['db_user'] ?? '',
            'pass' => (string) ($_POST['db_pass'] ?? ''), // non « trimé » : un mot de passe peut contenir des espaces
            'sslmode' => in_array($old['db_sslmode'] ?? '', ['prefer', 'require', 'disable'], true) ? $old['db_sslmode'] : 'prefer',
        ];
        $discord = [
            'client_id'     => $old['discord_client_id'] ?? '',
            'client_secret' => $old['discord_client_secret'] ?? '',
            'guild_id'      => $old['discord_guild_id'] ?? '',
        ];

        if (!Installer::requirementsOk()) {
            $errors[] = 'L\'hébergement ne remplit pas les conditions nécessaires (voir la liste ci-dessus).';
        }
        if (!preg_match('#^https?://[^\s/]+(/[^\s]*)?$#i', $siteUrl)) {
            $errors[] = 'L\'URL du site doit commencer par http:// ou https://.';
        }
        if (!in_array($timezone, timezone_identifiers_list(), true)) {
            $errors[] = 'Fuseau horaire inconnu.';
        }
        if ($db['host'] === '' || $db['name'] === '' || $db['user'] === '') {
            $errors[] = 'Serveur, nom de la base et utilisateur sont obligatoires.';
        }
        if ($db['port'] < 1 || $db['port'] > 65535) {
            $errors[] = 'Port de base de données invalide.';
        }
        if (!preg_match('/^\d{17,20}$/', $discord['client_id'])) {
            $errors[] = 'L\'ID client Discord doit contenir 17 à 20 chiffres.';
        }
        if (strlen($discord['client_secret']) < 16) {
            $errors[] = 'Le secret client Discord semble incomplet.';
        }
        if (!preg_match('/^\d{17,20}$/', $discord['guild_id'])) {
            $errors[] = 'L\'ID du serveur Discord doit contenir 17 à 20 chiffres.';
        }

        if ($errors === []) {
            date_default_timezone_set($timezone);
            $dbError = Installer::testDatabase($db);
            if ($dbError !== null) {
                $errors[] = $dbError;
            }
        }

        if ($errors === []) {
            try {
                Installer::writeConfig([
                    'app' => [
                        'url'      => $siteUrl,
                        'timezone' => $timezone,
                        'key'      => bin2hex(random_bytes(32)),
                        'debug'    => false,
                    ],
                    'db'      => $db,
                    'discord' => $discord,
                ]);
                flash('success', 'Configuration enregistrée.');
                redirect($self);
            } catch (Throwable $e) {
                $errors[] = $e->getMessage();
            }
        }
    } elseif ($action === 'create_tables' && $state === Installer::STATE_DATABASE) {
        try {
            Installer::createTables();
            flash('success', 'Tables et données de départ créées.');
            redirect($self);
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
            $state = Installer::state();
        }
    } elseif ($action === 'reset_tables' && $state === Installer::STATE_PARTIAL) {
        try {
            Installer::dropSiteTables();
            Installer::createTables();
            flash('success', 'Tables recréées.');
            redirect($self);
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
            $state = Installer::state();
        }
    }
}

// -----------------------------------------------------------------------------
// Affichage
// -----------------------------------------------------------------------------
$steps = [
    1 => 'Configuration',
    2 => 'Base de données',
    3 => 'Administrateur',
];
$current = match ($state) {
    Installer::STATE_CONFIG, Installer::STATE_DB_ERROR => 1,
    Installer::STATE_DATABASE, Installer::STATE_PARTIAL => 2,
    default => 3,
};

render_header('Installation', ['css' => '../' . ltrim(substr(asset_url('assets/css/app.css'), strlen(url(''))), '/')]);
?>
<main class="install">
    <header class="install-head">
        <h1>Installation du site Benny's</h1>
        <?php if ($state !== Installer::STATE_LOCKED): ?>
        <ol class="steps">
            <?php foreach ($steps as $n => $label): ?>
                <li class="<?= $n < $current ? 'done' : ($n === $current ? 'current' : '') ?>">
                    <span><?= $n ?></span> <?= e($label) ?>
                </li>
            <?php endforeach; ?>
        </ol>
        <?php endif; ?>
    </header>

    <?php foreach ($errors as $error): ?>
        <div class="flash flash-error"><?= e($error) ?></div>
    <?php endforeach; ?>

<?php if ($state === Installer::STATE_LOCKED): ?>
    <!-- ===================================================== Verrouillé -->
    <section class="card">
        <h2>Installation terminée</h2>
        <p>L'assistant est verrouillé : un super-administrateur existe déjà.</p>
        <p><a class="btn" href="<?= e(url('')) ?>">Aller sur le site</a></p>
    </section>

<?php elseif ($state === Installer::STATE_CONFIG && Installer::onVercel()): ?>
    <!-- ===================================================== Étape 1 (Vercel) -->
    <section class="card">
        <h2>Variables d'environnement à renseigner</h2>
        <p>Sur Vercel, le site ne peut pas écrire de fichier de configuration : tout se règle dans
            <em>Project → Settings → Environment Variables</em>, puis il faut <strong>redéployer</strong>.</p>
        <ul class="checklist">
            <?php foreach (Installer::ENV_VARS as $name => [$required, $help]): ?>
                <?php $set = Installer::env($name) !== null; ?>
                <li class="<?= $set ? 'ok' : ($required ? 'ko' : 'warn') ?>">
                    <strong><?= $set ? '✓' : ($required ? '✗' : '–') ?></strong>
                    <code><?= e($name) ?></code><?= $required ? '' : ' (facultatif)' ?>
                    <small><?= e($help) ?></small>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php if (Installer::env('DATABASE_URL') !== null && Installer::parseDatabaseUrl((string) Installer::env('DATABASE_URL')) === null): ?>
            <p class="flash flash-error"><code>DATABASE_URL</code> est illisible : elle doit commencer par <code>postgresql://</code>.</p>
        <?php endif; ?>
        <p>URL de redirection à enregistrer dans l'application Discord (OAuth2 → Redirects) :</p>
        <p><code><?= e(rtrim(Installer::env('SITE_URL') ?? Installer::guessSiteUrl(), '/')) ?>/auth/callback.php</code></p>
        <p><a class="btn" href="<?= e($self) ?>">Vérifier à nouveau</a></p>
    </section>

<?php elseif ($state === Installer::STATE_CONFIG): ?>
    <!-- ===================================================== Étape 1 -->
    <section class="card">
        <h2>Vérification de l'hébergement</h2>
        <ul class="checklist">
            <?php foreach (Installer::requirements() as [$label, $ok, $blocking, $detail]): ?>
                <li class="<?= $ok ? 'ok' : ($blocking ? 'ko' : 'warn') ?>">
                    <strong><?= $ok ? '✓' : ($blocking ? '✗' : '!') ?></strong>
                    <?= e($label) ?>
                    <?php if ($detail !== ''): ?><small><?= e($detail) ?></small><?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>

    <form method="post" action="<?= e($self) ?>" class="card form" autocomplete="off">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_config">

        <h2>Site</h2>
        <label>URL du site
            <input type="url" name="site_url" required value="<?= e($old['site_url'] ?? Installer::guessSiteUrl()) ?>">
            <small>Adresse de la page d'accueil, sans « / » final. Ex. : http://bennys.test</small>
        </label>
        <label>Fuseau horaire
            <input type="text" name="timezone" required value="<?= e($old['timezone'] ?? 'Europe/Paris') ?>">
            <small>Sert à découper les journées et les créneaux. Laisse Europe/Paris sauf besoin particulier.</small>
        </label>

        <h2>Base de données</h2>
        <div class="grid-2">
            <label>Serveur
                <input type="text" name="db_host" required value="<?= e($old['db_host'] ?? 'localhost') ?>">
                <small>PostgreSQL de Laragon : localhost · Supabase : aws-0-&lt;région&gt;.pooler.supabase.com</small>
            </label>
            <label>Port
                <input type="number" name="db_port" required min="1" max="65535" value="<?= e($old['db_port'] ?? '5432') ?>">
            </label>
            <label>Nom de la base
                <input type="text" name="db_name" required value="<?= e($old['db_name'] ?? 'bennys') ?>">
                <small>En local, elle est créée si elle n'existe pas. Supabase : postgres.</small>
            </label>
            <label>Utilisateur
                <input type="text" name="db_user" required value="<?= e($old['db_user'] ?? 'postgres') ?>">
                <small>Supabase : postgres.&lt;identifiant du projet&gt;</small>
            </label>
            <label>Mot de passe
                <input type="password" name="db_pass" value="">
            </label>
            <label>Connexion chiffrée (SSL)
                <select name="db_sslmode">
                    <?php foreach (['prefer' => 'Si possible (local)', 'require' => 'Obligatoire (Supabase)', 'disable' => 'Désactivée'] as $v => $l): ?>
                        <option value="<?= e($v) ?>" <?= ($old['db_sslmode'] ?? 'prefer') === $v ? 'selected' : '' ?>><?= e($l) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        </div>

        <h2>Application Discord</h2>
        <p class="hint">Sur <a href="https://discord.com/developers/applications" target="_blank" rel="noopener">discord.com/developers/applications</a>,
            crée une application, puis dans <em>OAuth2</em> ajoute cette URL de redirection :</p>
        <p><code id="redirect-uri"><?= e(rtrim($old['site_url'] ?? Installer::guessSiteUrl(), '/')) ?>/auth/callback.php</code></p>
        <div class="grid-2">
            <label>ID client (Client ID)
                <input type="text" name="discord_client_id" required inputmode="numeric" pattern="\d{17,20}" value="<?= e($old['discord_client_id'] ?? '') ?>">
            </label>
            <label>Secret client (Client Secret)
                <input type="password" name="discord_client_secret" required value="<?= e($old['discord_client_secret'] ?? '') ?>">
            </label>
            <label class="span-2">ID du serveur Discord du Benny's
                <input type="text" name="discord_guild_id" required inputmode="numeric" pattern="\d{17,20}" value="<?= e($old['discord_guild_id'] ?? '') ?>">
                <small>Discord → Paramètres → Avancés → Mode développeur, puis clic droit sur le serveur → « Copier l'identifiant du serveur ».</small>
            </label>
        </div>

        <p><button class="btn btn-primary" type="submit" <?= Installer::requirementsOk() ? '' : 'disabled' ?>>Tester et enregistrer</button></p>
    </form>
    <script>
        // Met à jour l'URL de redirection affichée quand on modifie l'URL du site.
        document.querySelector('[name=site_url]').addEventListener('input', function () {
            document.getElementById('redirect-uri').textContent = this.value.replace(/\/+$/, '') + '/auth/callback.php';
        });
    </script>

<?php elseif ($state === Installer::STATE_DB_ERROR): ?>
    <!-- ===================================================== Base injoignable -->
    <section class="card">
        <h2>Base de données injoignable</h2>
        <p><?= Installer::onVercel() ? 'La variable <code>DATABASE_URL</code> est renseignée' : 'Le fichier <code>config.php</code> existe' ?>, mais la connexion à la base échoue.</p>
        <?php
        try { Database::pdo(); } catch (Throwable $e) { echo '<p class="flash flash-error">' . e($e->getMessage()) . '</p>'; }
        ?>
        <?php if (Installer::onVercel()): ?>
            <p>Vérifie <code>DATABASE_URL</code> dans les variables d'environnement Vercel (utilise l'adresse du <em>Session pooler</em> de Supabase, mot de passe compris), puis redéploie.</p>
        <?php else: ?>
            <p>Corrige les identifiants dans <code>config.php</code>, ou supprime ce fichier pour relancer l'assistant depuis le début.</p>
        <?php endif; ?>
        <p><a class="btn" href="<?= e($self) ?>">Réessayer</a></p>
    </section>

<?php elseif ($state === Installer::STATE_DATABASE): ?>
    <!-- ===================================================== Étape 2 -->
    <form method="post" action="<?= e($self) ?>" class="card">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="create_tables">
        <h2>Création des tables</h2>
        <p>La connexion fonctionne. L'assistant va créer les <?= count(Installer::expectedTables()) ?> tables du site
            et les données de départ : grades, pôles, niveaux de plafond, permissions, créneaux, zones et stands, types d'avertissement.</p>
        <p>Tout restera modifiable depuis les Réglages.</p>
        <p><button class="btn btn-primary" type="submit">Créer les tables</button></p>
    </form>

<?php elseif ($state === Installer::STATE_PARTIAL): ?>
    <!-- ===================================================== Création interrompue -->
    <form method="post" action="<?= e($self) ?>" class="card"
          onsubmit="return confirm('Supprimer les tables du site déjà créées et tout recréer ?');">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="reset_tables">
        <h2>Installation incomplète</h2>
        <p>Une partie des tables existe déjà (<?= count(Installer::existingTables()) ?> sur <?= count(Installer::expectedTables()) ?>) :
            la création a probablement été interrompue.</p>
        <p>L'assistant peut supprimer ces tables et tout recréer. Seules les tables du site sont touchées.</p>
        <p><button class="btn btn-danger" type="submit">Supprimer et recréer les tables</button></p>
    </form>

<?php else: ?>
    <!-- ===================================================== Étape 3 -->
    <section class="card">
        <h2>Premier administrateur</h2>
        <p>Dernière étape : <strong>la première personne qui se connecte devient super-administrateur</strong>,
            puis l'assistant se verrouille définitivement.</p>
        <p>Vérifie que l'URL de redirection suivante est bien enregistrée dans l'application Discord (OAuth2 → Redirects) :</p>
        <p><code><?= e(Discord::redirectUri()) ?></code></p>
        <p>Tu dois être membre du serveur Discord configuré.</p>
        <p><a class="btn btn-discord" href="<?= e(url('auth/login.php')) ?>">Se connecter avec Discord</a></p>
    </section>
<?php endif; ?>
</main>
<?php
render_footer();
