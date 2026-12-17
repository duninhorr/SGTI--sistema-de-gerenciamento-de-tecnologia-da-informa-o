<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

sgti_destroy_session();
header('Location: login.php');
exit;
