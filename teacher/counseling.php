<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/counseling.php';
require_role(['teacher']);
counseling_page('teacher');
