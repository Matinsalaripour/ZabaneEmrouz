<?php
require_once __DIR__ . '/../config.php';
// فقط مدیر کامل (نه منشی) اجازه‌ی ورود به پنل معلمان را دارد
require_role(['admin']);

$teacherId = (int)($_GET['teacher_id'] ?? 0);
if ($teacherId <= 0) {
    redirect('admin/teachers.php');
}

$stmt = $pdo->prepare("
    SELECT u.id, u.role, u.full_name, u.avatar
    FROM teachers t
    JOIN users u ON u.id = t.user_id
    WHERE t.id = ? AND u.role = 'teacher' AND u.is_active = 1
");
$stmt->execute([$teacherId]);
$teacherUser = $stmt->fetch();

if (!$teacherUser) {
    redirect('admin/teachers.php');
}

start_impersonation([
    'id'        => $teacherUser['id'],
    'role'      => $teacherUser['role'],
    'full_name' => $teacherUser['full_name'],
    'avatar'    => $teacherUser['avatar'],
]);

redirect('teacher/dashboard.php');
