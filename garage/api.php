<?php
/**
 * API JSON de la page Garage, interrogée toutes les quelques secondes
 * (pas de WebSockets sur un hébergement mutualisé).
 *
 *   GET  ?action=state           → état complet du tableau
 *   GET  ?action=coverage&q=...  → vérifier une couverture
 *   POST action=clock_in | pause | resume | clock_out
 *        action=move        (character_id, zone_id)
 *        action=end_for     (character_id, reason)  → terminer le service d'un autre
 *        action=radio       (value)
 *        action=undo_clock_in | undo_clock_out (shift_id)
 *   Chaque POST renvoie { ok, message, undo, state }.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function json_out(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$account = Auth::account();
if ($account === null) {
    json_out(['ok' => false, 'error' => 'Ta session a expiré : recharge la page pour te reconnecter.', 'reload' => true], 401);
}
if (!Signup::hasAccess($account) || !Permissions::can('garage.view')) {
    json_out(['ok' => false, 'error' => 'Accès refusé.', 'reload' => true], 403);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    if ($method === 'GET') {
        $action = (string) ($_GET['action'] ?? 'state');
        if ($action === 'coverage') {
            if (!Permissions::can('garage.check_coverage')) {
                json_out(['ok' => false, 'error' => 'Ton grade ne te permet pas de vérifier les couvertures.'], 403);
            }
            json_out(['ok' => true] + Garage::coverage((string) ($_GET['q'] ?? '')));
        }
        json_out(['ok' => true, 'state' => Garage::state($account)]);
    }

    if ($method !== 'POST') {
        json_out(['ok' => false, 'error' => 'Méthode non prise en charge.'], 405);
    }
    if (!csrf_check()) {
        json_out(['ok' => false, 'error' => 'La page a expiré : recharge-la.', 'reload' => true], 419);
    }

    $action = (string) ($_POST['action'] ?? '');
    $cid    = (int) ($_POST['character_id'] ?? 0);

    [$message, $undo] = match ($action) {
        'clock_in'       => Garage::clockIn($account),
        'pause'          => Garage::pause($account),
        'resume'         => Garage::resume($account),
        'clock_out'      => Garage::clockOut($account),
        'undo_clock_in'  => Garage::undoClockIn($account, (int) ($_POST['shift_id'] ?? 0)),
        'undo_clock_out' => Garage::undoClockOut($account, (int) ($_POST['shift_id'] ?? 0)),
        'move'           => Garage::move($account, $cid, (int) ($_POST['zone_id'] ?? 0)),
        'end_for'        => [Garage::endFor($account, $cid, null, (string) ($_POST['reason'] ?? '')), null],
        'radio'          => ['Fréquence radio : ' . (Garage::setRadio($account, (string) ($_POST['value'] ?? '')) ?: 'aucune'), null],
        default          => throw new DomainException('Action inconnue.'),
    };

    json_out(['ok' => true, 'message' => $message, 'undo' => $undo, 'state' => Garage::state($account)]);
} catch (DomainException $e) {
    json_out(['ok' => false, 'error' => $e->getMessage(), 'state' => Garage::state($account)]);
} catch (Throwable $e) {
    error_log('[garage/api] ' . $e);
    json_out(['ok' => false, 'error' => config('app.debug') ? $e->getMessage() : 'Erreur du serveur. Réessaie dans un instant.'], 500);
}
