<?php
// «گفتگوی گروهی» قدیمی حذف شد؛ این آدرس فقط کاربر را به صفحه‌ی گروه شاد می‌برد.
// (این پوشه‌ی chat را می‌توانید از هاست پاک کنید.)
require_once __DIR__ . '/../config.php';
$role = $_SESSION['user']['role'] ?? '';
$map = ['parent' => 'parent/shad.php', 'teacher' => 'teacher/shad.php', 'admin' => 'admin/shad_links.php'];
redirect($map[$role] ?? ($role ? $role . '/dashboard.php' : 'index.php'));
