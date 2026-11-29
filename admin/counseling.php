<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/counseling.php';
require_role(['admin']);
counseling_page('admin');
