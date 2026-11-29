<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/leitner_manage.php';
require_role(['teacher']);
leitner_manage_page('teacher');
