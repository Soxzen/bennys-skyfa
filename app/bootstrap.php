<?php
/**
 * Point d'entrée commun : chaque page du site commence par
 *     require __DIR__ . '/app/bootstrap.php';
 *
 * Charge la configuration, la session et les classes, puis renvoie vers
 * l'assistant d'installation tant que celle-ci n'est pas terminée.
 *
 * Constante à définir AVANT l'inclusion :
 *   BENNYS_INSTALLER = true  → page de l'assistant (pas de redirection).
 */

declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));

require BASE_PATH . '/app/helpers.php';
require BASE_PATH . '/app/Database.php';
require BASE_PATH . '/app/DbSession.php';
require BASE_PATH . '/app/Settings.php';
require BASE_PATH . '/app/ActivityLog.php';
require BASE_PATH . '/app/Discord.php';
require BASE_PATH . '/app/Auth.php';
require BASE_PATH . '/app/Permissions.php';
require BASE_PATH . '/app/Organization.php';
require BASE_PATH . '/app/Signup.php';
require BASE_PATH . '/app/Garage.php';
require BASE_PATH . '/app/Hours.php';
require BASE_PATH . '/app/Team.php';
require BASE_PATH . '/app/Compta.php';
require BASE_PATH . '/app/TaxRules.php';
require BASE_PATH . '/app/Pdf.php';
require BASE_PATH . '/app/ComptaPdf.php';
require BASE_PATH . '/app/Discipline.php';
require BASE_PATH . '/app/Trash.php';
require BASE_PATH . '/app/Undo.php';
require BASE_PATH . '/app/TestData.php';
require BASE_PATH . '/app/NotionImport.php';
require BASE_PATH . '/app/layout.php';
require BASE_PATH . '/app/Installer.php';

ini_set('default_charset', 'UTF-8');

$isInstaller = defined('BENNYS_INSTALLER') && BENNYS_INSTALLER === true;

// --- Configuration ------------------------------------------------------------
// Variables d'environnement (Vercel) ou fichier config.php (installation locale).
$GLOBALS['BENNYS_CONFIG'] = Installer::loadConfig();

date_default_timezone_set((string) config('app.timezone', 'Europe/Paris'));

$debug = (bool) config('app.debug', false);
ini_set('display_errors', $debug ? '1' : '0');
error_reporting(E_ALL);

start_session();

// --- Installation non terminée : direction l'assistant ------------------------
if (!$isInstaller) {
    $state = Installer::state();
    if ($state !== Installer::STATE_LOCKED) {
        // Seule exception : le retour Discord qui désigne le premier administrateur.
        $script = basename($_SERVER['SCRIPT_NAME'] ?? '');
        $allowed = $state === Installer::STATE_ADMIN && in_array($script, ['login.php', 'callback.php'], true);
        if (!$allowed) {
            $base = Installer::hasConfig() ? url('install/') : Installer::guessSiteUrl() . '/install/';
            redirect($base);
        }
    }
}

// --- Mise à jour de la base après une nouvelle version du site ---------------
// Ajoute les colonnes manquantes, une seule fois (aucune requête SQL à lancer à la main).
if (Installer::hasConfig() && (!$isInstaller || Installer::isLocked())) {
    try {
        Installer::upgrade();
    } catch (Throwable $e) {
        error_log('Mise à jour de la base : ' . $e->getMessage());
    }
}
