<?php
/**
 * Redirige vers Discord pour la connexion (portées identify et guilds).
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

if (Auth::check()) {
    redirect(url(''));
}

// Configuration Discord visiblement fausse : on le dit ici plutôt que de laisser Discord afficher une erreur.
$problem = Discord::configProblem() ?? Discord::checkApplication();
if ($problem !== null) {
    Discord::recordError($problem);
    render_message(
        'Configuration Discord incorrecte',
        'La connexion est impossible : ' . e($problem) . '<br>Préviens l\'administrateur du site (à corriger dans ' . e(config_location()) . ').',
        500
    );
}

$state = bin2hex(random_bytes(16));
$_SESSION['oauth_state'] = $state;

redirect(Discord::authorizeUrl($state));
