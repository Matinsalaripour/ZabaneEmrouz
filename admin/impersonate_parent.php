<?php
require_once __DIR__ . '/../config.php';
// فقط مدیر کامل (نه منشی) اجازه‌ی ورود به پنل اولیا/دانش‌آموز را دارد
require_role(['admin']);

$parentUserId = (int)($_GET['parent_user_id'] ?? 0);
$studentId    = (int)($_GET['student_id'] ?? 0);

if ($parentUserId <= 0) {
    redirect('admin/students.php');
}

$stmt = $pdo->prepare("
    SELECT id, role, full_name, avatar
    FROM users
    WHERE id = ? AND role = 'parent' AND is_active = 1
");
$stmt->execute([$parentUserId]);
$parentUser = $stmt->fetch();

if (!$parentUser) {
    redirect('admin/students.php');
}

// این ولی واقعاً به این دانش‌آموز متصل است؟ (جلوگیری از دستکاری آدرس)
if ($studentId > 0) {
    $checkStmt = $pdo->prepare("SELECT 1 FROM student_parent WHERE parent_user_id = ? AND student_id = ?");
    $checkStmt->execute([$parentUserId, $studentId]);
    if (!$checkStmt->fetch()) {
        $studentId = 0;
    }
}

start_impersonation([
    'id'        => $parentUser['id'],
    'role'      => $parentUser['role'],
    'full_name' => $parentUser['full_name'],
    'avatar'    => $parentUser['avatar'],
]);

redirect('parent/dashboard.php' . ($studentId > 0 ? '?child_id=' . $studentId : ''));
