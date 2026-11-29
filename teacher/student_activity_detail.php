<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/usage_report.php';
require_role(['teacher']);
usage_detail_page('teacher');
