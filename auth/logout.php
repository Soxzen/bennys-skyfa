<?php
/**
 * Déconnexion (POST uniquement, avec jeton CSRF).
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    Auth::logout();
}

redirect(url(''));
