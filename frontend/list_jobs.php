<?php
require __DIR__ . '/config.php';
requireLogin();
header('Location: my_jobs.php', true, 302);
exit;
