<?php
// =====================================================================
// includes/cancellations.php — اعلام کنسلی کلاس (مدیر / معلم / منشی)
// و بنر چشمک‌زن برای والدین.
//
// بنر از لحظه‌ی ثبت تا ساعت ۲۴ «روز کنسلی» در داشبورد والدینِ دانش‌آموزانِ
// همان کلاس نمایش داده می‌شود.
// =====================================================================
require_once __DIR__ . '/ui.php';

/** کلاس‌هایی که این نقش اجازه‌ی اعلام کنسلی برایشان دارد */
function cancel_allowed_classes(PDO $pdo, string $role, int $teacherId): array
{
    if ($role === 'teacher') {
        $st = $pdo->prepare("SELECT id, name FROM classes WHERE teacher_id=? AND is_active=1 ORDER BY name");
        $st->execute([$teacherId]);
        return $st->fetchAll();
    }
    return $pdo->query("SELECT id, name FROM classes WHERE is_active=1 ORDER BY name")->fetchAll();
}

/** صفحه‌ی کامل «اعلام کنسلی کلاس» برای نقش admin | teacher | secretary */
function cancel_page(string $role): void
{
    global $pdo;
    $user      = current_user();
    $teacherId = $role === 'teacher' ? ui_teacher_id($pdo, (int)$user['id']) : 0;
    $classes   = cancel_allowed_classes($pdo, $role, $teacherId);
    $allowed   = array_map(fn($c) => (int)$c['id'], $classes);

    $flash = ''; $errors = [];

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action = $_POST['action'] ?? '';

        if ($action === 'add') {
            $classId = (int)($_POST['class_id'] ?? 0);
            $date    = trim($_POST['cancel_date'] ?? '');
            $note    = trim($_POST['note'] ?? '');
            if (!in_array($classId, $allowed, true)) {
                $errors[] = 'کلاس انتخاب‌شده معتبر نیست.';
            } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false) {
                $errors[] = 'تاریخ کنسلی را انتخاب کنید.';
            } elseif ($date < date('Y-m-d')) {
                $errors[] = 'تاریخ کنسلی نمی‌تواند در گذشته باشد.';
            } else {
                $pdo->prepare("
                    INSERT INTO class_cancellations (class_id, cancel_date, note, created_by, created_by_role)
                    VALUES (?,?,?,?,?)
                    ON DUPLICATE KEY UPDATE note = VALUES(note), created_by = VALUES(created_by),
                        created_by_role = VALUES(created_by_role), created_at = NOW()
                ")->execute([$classId, $date, mb_substr($note, 0, 255) ?: null, $user['id'], $role]);
                $flash = 'کنسلی کلاس ثبت شد و تا ساعت ۲۴ همان روز در صفحه‌ی والدین نمایش داده می‌شود.';
            }
        } elseif ($action === 'delete') {
            $id = (int)($_POST['id'] ?? 0);
            $st = $pdo->prepare("SELECT class_id FROM class_cancellations WHERE id=?");
            $st->execute([$id]);
            $row = $st->fetch();
            if ($row && in_array((int)$row['class_id'], $allowed, true)) {
                $pdo->prepare("DELETE FROM class_cancellations WHERE id=?")->execute([$id]);
                $flash = 'کنسلی لغو شد.';
            }
        }
    }

    // کنسلی‌های امروز به بعد (و ۷ روز گذشته برای مرجع)
    $rows = [];
    if ($allowed) {
        $in = implode(',', $allowed);
        $rows = $pdo->query("
            SELECT cc.*, c.name AS class_name, u.full_name AS by_name
            FROM class_cancellations cc
            JOIN classes c ON c.id = cc.class_id
            LEFT JOIN users u ON u.id = cc.created_by
            WHERE cc.class_id IN ($in) AND cc.cancel_date >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)
            ORDER BY cc.cancel_date DESC, cc.id DESC
        ")->fetchAll();
    }
    $roleLabels = ['admin' => 'مدیر', 'teacher' => 'معلم', 'secretary' => 'منشی'];

    ui_page_start('اعلام کنسلی کلاس', 'dashboard.php', '../', $role === 'admin');
    ui_flash($flash, $errors);
    ?>
    <form method="POST" class="px-5 py-5 space-y-3">
        <input type="hidden" name="action" value="add">
        <div>
            <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">کلاس</label>
            <select name="class_id" required class="<?= UI_INPUT ?>">
                <option value="">انتخاب کلاس...</option>
                <?php foreach ($classes as $c): ?>
                <option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">تاریخ کنسلی</label>
            <input type="date" name="cancel_date" required value="<?= date('Y-m-d') ?>" class="<?= UI_INPUT ?>">
        </div>
        <div>
            <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">توضیح داخلی (اختیاری — به والدین نمایش داده نمی‌شود)</label>
            <input type="text" name="note" maxlength="255" class="<?= UI_INPUT ?>">
        </div>
        <button type="submit" class="<?= UI_BTN ?>">اعلام کنسلی</button>
        <p class="text-[10px] text-zinc-400 leading-5">متن نمایش‌داده‌شده به والدین: «کلاس ۱۰۹ روز یکشنبه تاریخ ۳/۰۸/۱۴۰۵ تشکیل نمی‌شود.»</p>
    </form>

    <div class="px-5 space-y-2">
        <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-2">کنسلی‌های اخیر و آینده</h2>
        <?php foreach ($rows as $r):
            $isPast = $r['cancel_date'] < date('Y-m-d'); ?>
        <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-3 flex items-center gap-3 <?= $isPast ? 'opacity-50' : '' ?>">
            <div class="flex-1 min-w-0">
                <p class="text-sm font-medium text-zinc-900 dark:text-white truncate"><?= e($r['class_name']) ?></p>
                <p class="text-[11px] text-zinc-500 dark:text-zinc-400">
                    <?= e(ui_weekday_fa($r['cancel_date'])) ?> <?= e(gregorianToJalali($r['cancel_date'])) ?>
                    · ثبت‌شده توسط <?= e($roleLabels[$r['created_by_role']] ?? '') ?> <?= e($r['by_name'] ?? '') ?>
                    <?= $isPast ? ' · (گذشته)' : '' ?>
                </p>
                <?php if (!empty($r['note'])): ?><p class="text-[10px] text-zinc-400 mt-0.5"><?= e($r['note']) ?></p><?php endif; ?>
            </div>
            <form method="POST" onsubmit="return confirm('این کنسلی لغو شود؟')">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                <button type="submit" class="text-[11px] text-red-500 px-2 py-1">لغو</button>
            </form>
        </div>
        <?php endforeach; ?>
        <?php if (!$rows): ?>
        <p class="text-xs text-zinc-400 text-center py-6">کنسلی ثبت‌شده‌ای وجود ندارد.</p>
        <?php endif; ?>
    </div>
    <?php
    ui_page_end();
}

/**
 * بنر چشمک‌زن کنسلی برای صفحه‌ی والدین.
 * $children: آرایه‌ی ردیف دانش‌آموزان (حداقل id و full_name).
 * فقط کنسلی‌هایی که تاریخشان امروز یا آینده است (تا ساعت ۲۴ همان روز) نمایش داده می‌شود.
 */
function cancel_parent_banner_html(PDO $pdo, array $children): string
{
    if (!$children) return '';
    $ids = array_map(fn($c) => (int)$c['id'], $children);
    $names = [];
    foreach ($children as $c) { $names[(int)$c['id']] = $c['full_name'] ?? ''; }
    $in = implode(',', $ids);

    try {
        $rows = $pdo->query("
            SELECT DISTINCT cc.id, cc.cancel_date, c.name AS class_name, cs.student_id
            FROM class_cancellations cc
            JOIN classes c ON c.id = cc.class_id
            JOIN class_students cs ON cs.class_id = c.id AND cs.is_active = 1
            WHERE cs.student_id IN ($in) AND cc.cancel_date >= CURDATE()
            ORDER BY cc.cancel_date ASC, cc.id ASC
        ")->fetchAll();
    } catch (Throwable $e) {
        return '';   // جدول هنوز ساخته نشده (قبل از اجرای migration 7)
    }
    if (!$rows) return '';

    // یک خط برای هر کنسلی (اگر چند فرزند در یک کلاس باشند، نام‌هایشان کنار هم می‌آید)
    $grouped = [];
    foreach ($rows as $r) {
        $grouped[$r['id']] ??= ['date' => $r['cancel_date'], 'class' => $r['class_name'], 'students' => []];
        $grouped[$r['id']]['students'][] = $names[(int)$r['student_id']] ?? '';
    }
    $multi = count($children) > 1;
    $html  = '<style>@keyframes cancelBlink{0%,100%{opacity:1;box-shadow:0 0 0 0 rgba(239,68,68,.55)}50%{opacity:.45;box-shadow:0 0 0 8px rgba(239,68,68,0)}}'
           . '.cancel-blink{animation:cancelBlink 1.1s ease-in-out infinite}</style>';
    foreach ($grouped as $g) {
        // قالب: «کلاس ۱۰۹ روز یکشنبه تاریخ ۳/۰۸/۱۴۰۵ تشکیل نمی‌شود.»
        $line = 'کلاس ' . ui_class_number($g['class']) . ' روز ' . ui_weekday_fa($g['date'])
              . ' تاریخ ' . ui_jalali_dmy($g['date']) . ' تشکیل نمی‌شود.';
        if ($multi) $line = '(' . implode('، ', array_unique($g['students'])) . ') ' . $line;
        $html .= '<div class="cancel-blink mx-5 mt-4 bg-red-500 text-white rounded-2xl px-4 py-3 flex items-start gap-2.5" role="alert">'
              .  '<svg class="w-5 h-5 shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/></svg>'
              .  '<p class="text-sm font-medium leading-6">' . e($line) . '</p></div>';
    }
    return $html;
}

/** اطلاعیه‌ی کنسلی‌های امروز و آینده برای داشبورد مدیر و منشی */
function cancel_staff_notices_html(PDO $pdo): string
{
    try {
        $rows = $pdo->query("
            SELECT cc.cancel_date, c.name AS class_name
            FROM class_cancellations cc
            JOIN classes c ON c.id = cc.class_id
            WHERE cc.cancel_date >= CURDATE()
            ORDER BY cc.cancel_date, c.name, cc.id
        ")->fetchAll();
    } catch (Throwable $e) {
        error_log('Could not load cancellation notices: ' . $e->getMessage());
        return '';
    }
    if (!$rows) return '';

    $html = '<section class="ze-dashboard-cancellation-notices mx-5 mt-4 flex flex-col gap-3 rounded-2xl border border-red-200 bg-red-50 p-4 dark:border-red-900 dark:bg-red-950/30" aria-label="کنسلی کلاس‌ها">'
        . '<div class="ze-dashboard-cancellation-heading flex items-center gap-3">'
        . '<span class="ze-dashboard-cancellation-heading-icon grid h-9 w-9 flex-shrink-0 place-items-center rounded-xl bg-red-100 text-red-600 dark:bg-red-900/30 dark:text-red-300" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="17" rx="2"/><path d="M16 2v4M8 2v4M3 10h18M9 14l6 6m0-6-6 6"/></svg></span>'
        . '<span class="ze-dashboard-cancellation-heading-copy grid min-w-0 flex-1"><strong>اطلاعیهٔ کنسلی کلاس‌ها</strong><small>تغییر برنامهٔ برگزاری کلاس</small></span>'
        . '<span class="ze-dashboard-cancellation-count grid h-7 w-7 flex-shrink-0 place-items-center rounded-lg bg-red-100 text-red-600 dark:bg-red-900/30 dark:text-red-300">' . e(ui_fa_digits((string)count($rows))) . '</span>'
        . '</div>';
    foreach ($rows as $row) {
        $line = 'کلاس ' . ui_class_number((string)$row['class_name'])
            . ' روز ' . ui_weekday_fa((string)$row['cancel_date'])
            . ' تاریخ ' . ui_jalali_dmy((string)$row['cancel_date']) . ' کنسل شد.';
        $html .= '<div class="ze-dashboard-cancellation-item flex items-center gap-3 rounded-xl border border-red-200 bg-white/80 px-4 py-3 dark:border-red-900 dark:bg-zinc-900/60" role="status">'
            . '<span class="ze-dashboard-cancellation-item-icon grid h-8 w-8 flex-shrink-0 place-items-center rounded-xl bg-red-100 text-red-600 dark:bg-red-900/30 dark:text-red-300" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 9v4m0 4h.01"/><path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h16.9a2 2 0 0 0 1.7-3l-8.5-14.1a2 2 0 0 0-3.3 0Z"/></svg></span>'
            . '<p class="m-0 min-w-0 text-xs font-medium leading-6 text-zinc-800 dark:text-zinc-100">' . e($line) . '</p></div>';
    }
    return $html . '</section>';
}
