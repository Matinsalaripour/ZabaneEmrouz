<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/cancellations.php';
require_role(['secretary']);
cancel_page('secretary');
