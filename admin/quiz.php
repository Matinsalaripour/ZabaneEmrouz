<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/quiz_manage.php';
require_role(['admin']);
quiz_manage_page('admin');
