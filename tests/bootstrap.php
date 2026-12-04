<?php

// PHPUnit bootstrap: loads the Module 3 functions without starting a session or connecting to MySQL.
// includes/auth.php is not loaded on purpose (it starts the session and sends headers).

require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/helpers.php';
require __DIR__ . '/../module_3/functions.php';

date_default_timezone_set('Asia/Kuala_Lumpur');
