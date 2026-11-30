<?php
/**
 * Actions du panneau « pointages du jour » du tableau des heures :
 *   - corrections de pointage (hours.correct, motif obligatoire, journalisées) ;
 *   - absence justifiée (team.justify_absence) : poser, retirer, valider ou
 *     refuser une demande ;
 *   - demande d'absence de l'employé pour un jour à venir (et son retrait).
 * Retour au panneau de la case après chaque action.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

$account = Auth::requireAccess();
Permissions::require('hours.view');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(url('heures/'));
}

$cid = (int) ($_POST['character_id'] ?? 0);
$day = (string) ($_POST['day'] ?? '');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
    $day = date('Y-m-d');
}
$back = url('heures/?semaine=' . $day . '&case=' . $cid . '&jour=' . $day);

if (!csrf_check()) {
    flash('error', 'Le formulaire a expiré. Recommence.');
    redirect($back);
}

$action = (string) ($_POST['action'] ?? '');
$reason = (string) ($_POST['reason'] ?? '');
$shift  = (int) ($_POST['shift_id'] ?? 0);

// Depuis le tableau des heures, c'est la permission hours.correct qui autorise les corrections.
Garage::useCorrectionPermission('hours.correct');

try {
    $message = match ($action) {
        'end'            => Garage::endFor($account, $cid, (string) ($_POST['ended_at'] ?? ''), $reason),
        'add'            => Garage::addShift($account, $cid, (string) ($_POST['started_at'] ?? ''), (string) ($_POST['ended_at'] ?? ''), 0, $reason),
        'edit'           => Garage::editShift($account, $shift, (string) ($_POST['started_at'] ?? ''), (string) ($_POST['ended_at'] ?? ''), $reason),
        'delete'         => Garage::deleteShift($account, $shift, $reason),
        'restore'        => Garage::restoreShift($account, $shift),
        'absence_add'    => Hours::addAbsence($account, $cid, $day, $reason, (string) ($_POST['day_to'] ?? '')),
        'absence_remove' => Hours::removeAbsence($account, (int) ($_POST['absence_id'] ?? 0)),
        'absence_request'=> Hours::requestAbsence($account, $day, $reason, (string) ($_POST['day_to'] ?? '')),
        'absence_cancel' => Hours::cancelAbsenceRequest($account, (int) ($_POST['absence_id'] ?? 0)),
        'absence_approve'=> Hours::reviewAbsence($account, (int) ($_POST['absence_id'] ?? 0), true, (string) ($_POST['note'] ?? '')),
        'absence_reject' => Hours::reviewAbsence($account, (int) ($_POST['absence_id'] ?? 0), false, (string) ($_POST['note'] ?? '')),
        default          => throw new DomainException('Action inconnue.'),
    };
    // « Action faite · Annuler » : l'auteur peut défaire sa correction pendant quelques minutes.
    if ($action !== 'restore' && ActivityLog::lastId() !== null) {
        flash_undo($message, ActivityLog::lastId());
    } else {
        flash('success', $message);
    }
} catch (DomainException $e) {
    keep_old($_POST);
    flash('error', $e->getMessage());
}
redirect($back);
