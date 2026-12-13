<?php
/**
 * Actions de la page Compta (POST) : saisies de la semaine, salaires, contrats,
 * dépenses, paliers, coupure, vérification, clôture et réouverture.
 * Chaque action vérifie sa propre permission (voir Compta) et est journalisée.
 * Retour à la page d'origine (champ « back »), avec un message.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

$account = Auth::requireAccess();
Permissions::require('compta.view');

$home = url('compta/');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect($home);
}

// Retour : uniquement vers une page de la compta.
$back = (string) ($_POST['back'] ?? '');
if (!str_starts_with($back, $home)) {
    $back = $home;
}

if (!csrf_check()) {
    flash('error', 'Le formulaire a expiré. Recommence.');
    redirect($back);
}

$action  = (string) ($_POST['action'] ?? '');
$weekId  = (int) ($_POST['week_id'] ?? 0);
$id      = (int) ($_POST['id'] ?? 0);
$cid     = (int) ($_POST['character_id'] ?? 0);
$onError = (string) ($_POST['back_error'] ?? '');
if ($onError !== '' && !str_starts_with($onError, $home)) {
    $onError = '';
}

try {
    $message = match ($action) {
        // --- Démarrage ---------------------------------------------------------
        'start'           => (function () use ($account) {
            if (!Permissions::can('compta.close_week')) {
                throw new DomainException('Ton grade ne te permet pas de démarrer la compta.');
            }
            return Compta::start($account, $_POST);
        })(),

        // --- Saisies de la semaine -----------------------------------------------
        'revenue'         => Compta::setRevenue($account, $weekId, (string) ($_POST['revenue_invoices'] ?? '')),
        'real_balance'    => Compta::setRealBalance($account, $weekId, (string) ($_POST['real_balance'] ?? '')),
        'real_apply'      => Compta::applyRealBalance($account, $weekId, true, (string) ($_POST['real_reason'] ?? '')),
        'real_unapply'    => Compta::applyRealBalance($account, $weekId, false, ''),
        'opening_set'     => Compta::setOpeningBalance($account, $weekId, (string) ($_POST['opening_balance_forced'] ?? ''), (string) ($_POST['opening_reason'] ?? '')),
        'opening_reset'   => Compta::setOpeningBalance($account, $weekId, '', ''),
        'salary_inputs'   => Compta::saveSalaryInputs($account, $weekId, $cid, $_POST),
        'force_amount'    => Compta::forceAmount($account, $weekId, $cid, (string) ($_POST['forced_amount'] ?? ''), (string) ($_POST['forced_reason'] ?? ''), !empty($_POST['forced_over_cap'])),
        'unforce'         => Compta::forceAmount($account, $weekId, $cid, '', (string) ($_POST['forced_reason'] ?? 'Retour au montant calculé')),
        'warn'            => Discipline::addWarning($account, $cid, $_POST)[0],
        'commend'         => Discipline::addCommendation($account, $cid, $_POST)[0],

        // --- Contrats ----------------------------------------------------------------
        'contract_pay'    => Compta::setContractPaid($account, $weekId, $id, (int) ($_POST['due_week_id'] ?? $weekId), true),
        'contract_unpay'  => Compta::setContractPaid($account, $weekId, $id, (int) ($_POST['due_week_id'] ?? $weekId), false),
        'contract_create' => Compta::createContract($account, $_POST) > 0 ? 'Contrat enregistré. Il apparaît dans les semaines où il est actif.' : '',
        'contract_update' => Compta::updateContract($account, $id, $_POST),
        'contract_delete' => Compta::deleteContract($account, $id),
        'contract_restore'=> Compta::restoreContract($account, $id),

        // --- Dépenses -------------------------------------------------------------------
        'expense_pay'     => Compta::setExpensePaid($account, $id, true),
        'expense_unpay'   => Compta::setExpensePaid($account, $id, false),
        'expense_add'     => Compta::addExpense($account, $weekId, $_POST),
        'expense_update'  => Compta::updateExpense($account, $id, $_POST),
        'expense_delete'  => Compta::deleteExpense($account, $id),
        'expense_restore' => Compta::restoreExpense($account, $id),
        'fixed_save'      => Compta::saveFixedExpense($account, $id, $_POST),
        'fixed_delete'    => Compta::deleteFixedExpense($account, $id),
        'fixed_restore'   => Compta::restoreFixedExpense($account, $id),

        // --- Paliers de plafond ------------------------------------------------------------
        'cap_save'        => Compta::saveCapBracket($account, $id, $_POST),
        'cap_delete'      => Compta::deleteBracket($account, 'cap', $id),
        'cap_restore'     => Compta::restoreBracket($account, 'cap', $id),

        // --- Règles fiscales (page Impôts) ------------------------------------------------------
        'regime_save'      => (function () use ($account, $id, &$back) {
            [$msg, $newId] = TaxRules::save($account, $id, $_POST);
            $back = url('compta/impots.php?regle=' . $newId);
            return $msg;
        })(),
        'regime_duplicate' => (function () use ($account, $id, &$back) {
            [$msg, $newId] = TaxRules::duplicate($account, $id);
            $back = url('compta/impots.php?regle=' . $newId);
            return $msg;
        })(),
        'regime_delete'    => (function () use ($account, $id, &$back) {
            $msg = TaxRules::delete($account, $id);
            $back = url('compta/impots.php');
            return $msg;
        })(),
        'regime_restore'   => TaxRules::restore($account, $id),
        'week_regime'      => TaxRules::setWeekRegime($account, $weekId, (int) ($_POST['tax_regime_id'] ?? 0)),

        // --- Étapes de la semaine -------------------------------------------------------------
        'cut'             => Compta::cut($account, $weekId, (string) ($_POST['cut_at'] ?? '')),
        'cut_update'      => Compta::updateCut($account, $weekId, (string) ($_POST['cut_at'] ?? '')),
        'cut_cancel'      => Compta::cancelCut($account, $weekId),
        'verify'          => Compta::startVerify($account, $weekId),
        'verify_back'     => Compta::backToCut($account, $weekId),
        'close'           => Compta::close($account, $weekId, !empty($_POST['confirm'])),
        'reopen'          => Compta::reopen($account, $weekId, !empty($_POST['reload_settings']), (string) ($_POST['reason'] ?? '')),

        default           => throw new DomainException('Action inconnue.'),
    };
    // Petites actions : « Action faite · Annuler » (les étapes de la semaine gardent leur confirmation).
    $quick = ['revenue', 'real_balance', 'real_apply', 'real_unapply', 'opening_set', 'opening_reset', 'salary_inputs', 'warn', 'commend', 'contract_pay', 'contract_unpay',
              'expense_pay', 'expense_unpay', 'expense_add', 'expense_update', 'expense_delete', 'week_regime', 'regime_delete'];
    if (in_array($action, $quick, true) && ActivityLog::lastId() !== null) {
        flash_undo($message, ActivityLog::lastId());
    } else {
        flash('success', $message);
    }
} catch (FormError $e) {
    keep_old($_POST, $e->errors);
    flash('error', $e->getMessage());
    if ($onError !== '') {
        $back = $onError;
    }
} catch (DomainException $e) {
    keep_old($_POST);
    flash('error', $e->getMessage());
    if ($onError !== '') {
        $back = $onError;
    }
} catch (PDOException $e) {
    // Seuil en double malgré la vérification (deux saisies en même temps).
    if (Database::isIntegrityError($e)) {
        flash('error', 'Deux éléments ne peuvent pas avoir la même valeur (ex. deux paliers avec le même seuil).');
    } else {
        throw $e;
    }
}
redirect($back);
