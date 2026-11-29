<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/usage_report.php';
require_role(['admin']);
usage_detail_page('admin');
