<?php
require_once __DIR__ . '/../config.php';

// قبل از بازگرداندن هویت مدیر، بفهمیم داشتیم جای چه نقشی بودیم تا مدیر را
// به صفحه‌ی مرتبط (لیست معلمان یا لیست دانش‌آموزان) برگردانیم.
$wasRole = $_SESSION['user']['role'] ?? null;

if (is_impersonating()) {
    stop_impersonation();
}

redirect(
    $wasRole === 'parent' ? 'admin/students.php'
    : ($wasRole === 'secretary' ? 'admin/secretaries.php'
    : 'admin/teachers.php')
);
