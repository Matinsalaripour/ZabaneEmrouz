<?php
require_once __DIR__ . '/../config.php';
// فقط مدیر کامل (نه منشی) اجازه‌ی ورود به پنل منشی‌ها را دارد
require_role(['admin']);

$secretaryUserId = (int)($_GET['secretary_user_id'] ?? 0);
if ($secretaryUserId <= 0) {
    redirect('admin/secretaries.php');
}

$stmt = $pdo->prepare("
    SELECT id, role, full_name, avatar
    FROM users
    WHERE id = ? AND role = 'secretary' AND is_active = 1
");
$stmt->execute([$secretaryUserId]);
$secretaryUser = $stmt->fetch();

if (!$secretaryUser) {
    redirect('admin/secretaries.php');
}

start_impersonation([
    'id'        => $secretaryUser['id'],
    'role'      => $secretaryUser['role'],
    'full_name' => $secretaryUser['full_name'],
    'avatar'    => $secretaryUser['avatar'],
]);

redirect('secretary/dashboard.php');
