<?php
require __DIR__ . '/lib/bootstrap.php';
// Sign-out is a POST from the account page, so other sites cannot sign people out with a link.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_ok()) {
    logout_user();
}
redirect('/');
