<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/ranking.php';
require_role(['teacher']);
ranking_staff_page('teacher');
