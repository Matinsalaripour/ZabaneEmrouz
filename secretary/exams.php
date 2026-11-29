<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/exams.php';
require_role(['secretary']);
exam_page('secretary');
