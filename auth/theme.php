<?php
/**
 * Thème jour / nuit (bouton de l'en-tête), mémorisé par compte.
 *   auto  → suit le réglage de l'appareil (par défaut) ;
 *   light → toujours jour ;
 *   dark  → toujours nuit.
 * Appelé en JavaScript (réponse JSON) ou, sans JavaScript, par le formulaire
 * du bouton (retour à la page d'origine).
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

$account = Auth::requireLogin();
$isAjax  = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch';

$back = (string) ($_POST['back'] ?? '');
if ($back === '' || !str_starts_with($back, '/') || str_starts_with($back, '//') || preg_match('/[\r\n]/', $back)) {
    $back = url('');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_check()) {
    if ($isAjax) {
        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false]);
        exit;
    }
    redirect($back);
}

$theme = (string) ($_POST['theme'] ?? 'auto');
if (!in_array($theme, ['auto', 'light', 'dark'], true)) {
    $theme = 'auto';
}
Database::query('UPDATE accounts SET theme = ? WHERE id = ?', [$theme, (int) $account['id']]);

if ($isAjax) {
    header('Content-Type: application/json');
    echo json_encode(['ok' => true, 'theme' => $theme]);
    exit;
}
redirect($back);
