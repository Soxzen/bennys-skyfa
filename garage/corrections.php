<?php
/**
 * Corrections de pointage depuis le panneau « Pointages » de la page Garage
 * (permission garage.correct_shift, motif obligatoire, tout est journalisé).
 * Retour au panneau de la personne après chaque action.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

$account = Auth::requireAccess();
Permissions::require('garage.view');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(url(''));
}

$cid  = (int) ($_POST['character_id'] ?? 0);
$back = url('?pointages=' . $cid);

if (!csrf_check()) {
    flash('error', 'Le formulaire a expiré. Recommence.');
    redirect($back);
}

$action = (string) ($_POST['action'] ?? '');
$reason = (string) ($_POST['reason'] ?? '');
$shift  = (int) ($_POST['shift_id'] ?? 0);

try {
    $message = match ($action) {
        'start'   => Garage::startFor($account, $cid, (string) ($_POST['started_at'] ?? ''), (int) ($_POST['zone_id'] ?? 0), $reason),
        'end'     => Garage::endFor($account, $cid, (string) ($_POST['ended_at'] ?? ''), $reason),
        'add'     => Garage::addShift($account, $cid, (string) ($_POST['started_at'] ?? ''), (string) ($_POST['ended_at'] ?? ''), (int) ($_POST['zone_id'] ?? 0), $reason),
        'edit'    => Garage::editShift($account, $shift, (string) ($_POST['started_at'] ?? ''), (string) ($_POST['ended_at'] ?? ''), $reason),
        'delete'  => Garage::deleteShift($account, $shift, $reason),
        'restore' => Garage::restoreShift($account, $shift),
        default   => throw new DomainException('Action inconnue.'),
    };
    flash('success', $message);
} catch (DomainException $e) {
    keep_old($_POST);
    flash('error', $e->getMessage());
}
redirect($back);
