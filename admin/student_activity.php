<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/usage_report.php';
require_role(['admin']);
usage_report_page('admin');
