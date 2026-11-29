<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/cancellations.php';
require_role(['teacher']);
cancel_page('teacher');
