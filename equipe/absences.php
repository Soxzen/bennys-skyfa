<?php
/**
 * Absences : demandes des employés et validation par les gradés.
 *
 *   - « Mes absences » : l'employé embauché demande une absence pour un jour ou
 *     une période à venir (de demain à deux mois à l'avance, 31 jours d'affilée
 *     au plus), avec un motif. Elle ne compte qu'une fois validée. Il peut
 *     retirer une demande encore en attente.
 *   Une demande sur plusieurs jours se valide, se refuse ou se retire d'un coup.
 *   - « Demandes à traiter » (team.justify_absence, avec portée) : valider ou
 *     refuser, avec un commentaire facultatif. On ne valide pas sa propre demande.
 * Un gradé peut toujours poser directement une absence depuis le tableau des heures.
 * Tout est tracé dans le journal d'activité.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

$account   = Auth::requireAccess();
$mine      = Signup::currentCharacter((int) $account['id']);
$mine      = $mine !== null && $mine['status'] === 'active' ? $mine : null;
$canReview = Permissions::can('team.justify_absence');
if ($mine === null && !$canReview) {
    render_message('Accès refusé', 'Cette page concerne les employés embauchés.', 403, url(''), 'Retour à l\'accueil');
}

$self = url('equipe/absences.php');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check()) {
        flash('error', 'Le formulaire a expiré. Recommence.');
        redirect($self);
    }
    $action = (string) ($_POST['action'] ?? '');
    $id     = (int) ($_POST['absence_id'] ?? 0);
    $back   = $self;
    try {
        $message = match ($action) {
            'request' => Hours::requestAbsence($account, (string) ($_POST['day'] ?? ''), (string) ($_POST['reason'] ?? ''), (string) ($_POST['day_to'] ?? '')),
            'cancel'  => Hours::cancelAbsenceRequest($account, $id),
            'approve' => Hours::reviewAbsence($account, $id, true, (string) ($_POST['note'] ?? '')),
            'reject'  => Hours::reviewAbsence($account, $id, false, (string) ($_POST['note'] ?? '')),
            default   => throw new DomainException('Action inconnue.'),
        };
        if (ActivityLog::lastId() !== null) {
            flash_undo($message, ActivityLog::lastId());
        } else {
            flash('success', $message);
        }
    } catch (DomainException $e) {
        keep_old($_POST);
        flash('error', $e->getMessage());
        $back = $action === 'request' ? $self . '#demande' : $self;
    }
    redirect($back);
}

$old      = take_old();
$oldIn    = $old['input'];
$pending  = Hours::pendingAbsences();
$myOwn    = $mine !== null ? Hours::absenceRequestsOf((int) $mine['id']) : [];
$minDay   = date('Y-m-d', strtotime('+1 day'));
$maxDay   = date('Y-m-d', strtotime('+' . Hours::ABSENCE_HORIZON_DAYS . ' days'));
$range    = fn (array $g) => ucfirst(Hours::dayRangeLabel((string) $g['first'], (string) $g['last']));
$statusLabels = ['pending' => 'En attente', 'approved' => 'Validée', 'rejected' => 'Refusée'];
$dayLabel = fn (string $d) => Hours::DAYS[(int) date('N', strtotime($d . ' 12:00:00'))] . ' ' . fmt_date($d);

render_header('Absences', ['theme' => $account['theme']]);
render_topbar($account, 'team');
?>
<main class="page">
    <div class="section-head">
        <div>
            <h1>Absences</h1>
            <p class="hint">Une absence validée évite que le jour compte comme raté (pas de malus). Les demandes se font à l'avance ; pour un jour passé, un gradé peut poser l'absence lui-même depuis le tableau des heures.</p>
        </div>
        <a class="btn" href="<?= e(url('equipe/')) ?>">Équipe</a>
    </div>

    <?php if ($canReview): ?>
        <section class="card" id="demandes">
            <h2>Demandes à traiter <span class="hint-inline"><?= count($pending) ?></span></h2>
            <?php if ($pending === []): ?>
                <p class="hint">Aucune demande en attente.</p>
            <?php else: ?>
                <ul class="request-list">
                    <?php foreach ($pending as $a): ?>
                        <?php $own = $a['account_id'] !== null && (int) $a['account_id'] === (int) $account['id']; ?>
                        <li class="request">
                            <div class="request-head">
                                <span class="hours-person">
                                    <?= avatar_img($a['avatar_url'], 28) ?>
                                    <span><strong><?= e(trim($a['first_name'] . ' ' . $a['last_name'])) ?></strong>
                                        <span class="hours-grade"><?= color_dot($a['grade_color']) ?><?= e((string) $a['grade_name']) ?></span></span>
                                </span>
                                <span class="tag"><?= e($range($a)) ?></span>
                            </div>
                            <p><?= e($a['reason']) ?></p>
                            <p class="hint">Demandée le <?= e(fmt_datetime($a['created_at'])) ?>.</p>
                            <?php if ($own && (int) $account['is_superadmin'] !== 1): ?>
                                <p class="hint">C'est ta demande : un autre gradé doit la traiter.</p>
                            <?php else: ?>
                                <form class="form inline-form" method="post" action="<?= e($self) ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="absence_id" value="<?= (int) $a['id'] ?>">
                                    <label>Commentaire <span class="hint-inline">(facultatif)</span>
                                        <input type="text" name="note" maxlength="500">
                                    </label>
                                    <button class="btn btn-primary btn-small" type="submit" name="action" value="approve">Valider</button>
                                    <button class="btn btn-small btn-ghost-danger" type="submit" name="action" value="reject">Refuser</button>
                                </form>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <?php if ($mine !== null): ?>
        <section class="card" id="demande">
            <h2>Demander une absence</h2>
            <form class="form inline-form" method="post" action="<?= e($self) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="request">
                <label>Du
                    <input type="date" name="day" required min="<?= e($minDay) ?>" max="<?= e($maxDay) ?>" value="<?= e((string) (($oldIn['action'] ?? '') === 'request' ? ($oldIn['day'] ?? '') : '')) ?>">
                </label>
                <label>Au <span class="hint-inline">(facultatif)</span>
                    <input type="date" name="day_to" min="<?= e($minDay) ?>" max="<?= e($maxDay) ?>" value="<?= e((string) (($oldIn['action'] ?? '') === 'request' ? ($oldIn['day_to'] ?? '') : '')) ?>">
                </label>
                <label>Motif
                    <input type="text" name="reason" maxlength="500" required value="<?= e((string) (($oldIn['action'] ?? '') === 'request' ? ($oldIn['reason'] ?? '') : '')) ?>" placeholder="ex. rendez-vous, indisponible ce soir-là">
                </label>
                <button class="btn btn-primary" type="submit">Envoyer la demande</button>
            </form>
            <p class="hint">Un seul jour : laisse « Au » vide. Une période : jusqu'à <?= Hours::ABSENCE_MAX_DAYS ?> jours d'affilée, de demain à deux mois à l'avance. Tant qu'elle n'est pas validée, le quota de ces jours reste dû.</p>

            <h3 class="section-title">Mes absences</h3>
            <?php if ($myOwn === []): ?>
                <p class="hint">Aucune absence à venir ni récente.</p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Jours</th><th>Motif</th><th>Statut</th><th class="col-actions"></th></tr></thead>
                        <tbody>
                            <?php foreach ($myOwn as $a): ?>
                                <tr>
                                    <td><?= e($range($a)) ?></td>
                                    <td class="wrap"><?= e($a['reason']) ?><?= $a['review_note'] ? '<br><span class="hint-inline">« ' . e($a['review_note']) . ' »</span>' : '' ?></td>
                                    <td><span class="tag<?= $a['status'] === 'approved' ? ' tag-ok' : ($a['status'] === 'rejected' ? ' tag-warn' : '') ?>"><?= e($statusLabels[$a['status']] ?? $a['status']) ?></span><?= $a['reviewer'] ? ' <span class="hint-inline">par ' . e($a['reviewer']) . '</span>' : '' ?></td>
                                    <td class="col-actions">
                                        <?php if ($a['status'] === 'pending'): ?>
                                            <form method="post" action="<?= e($self) ?>">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="cancel">
                                                <input type="hidden" name="absence_id" value="<?= (int) $a['id'] ?>">
                                                <button class="btn btn-small btn-ghost-danger" type="submit">Retirer</button>
                                            </form>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</main>
<?php
render_footer();
