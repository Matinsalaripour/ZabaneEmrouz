<?php
// =====================================================================
// includes/exams.php — اعلام روز و محدوده‌ی امتحان (مدیر / معلم / منشی) + بنر اولیا
// متن: «کلاس ۱۰۹: امتحان میان‌ترم روز یکشنبه تاریخ ۳/۰۸/۱۴۰۵ از صفحه ۱۲ تا صفحه ۴۵ برگزار می‌شود.»
// بنر تا پایان روز امتحان در داشبورد اولیای دانش‌آموزان همان کلاس نمایش داده می‌شود.
// =====================================================================
require_once __DIR__ . '/cancellations.php';
require_once __DIR__ . '/exam_sms.php';


function exam_line(array $e): string
{
    return 'کلاس ' . ui_class_number((string)$e['class_name']) . ': امتحان ' . (EXAM_TYPES[$e['exam_type']] ?? '')
        . ' روز ' . ui_weekday_fa($e['exam_date']) . ' تاریخ ' . ui_jalali_dmy($e['exam_date'])
        . ' از صفحه ' . ui_fa_digits((string)(int)$e['from_page']) . ' تا صفحه ' . ui_fa_digits((string)(int)$e['to_page'])
        . ' برگزار می‌شود.';
}

/** ارسال پیامک و ساخت پیام خلاصه برای نمایش به کاربر */
function exam_sms_flash(PDO $pdo, int $examId): string
{
    try {
        $r = exam_sms_send($pdo, $examId);
    } catch (Throwable $e) {
        return 'ارسال پیامک انجام نشد: ' . ($e instanceof RuntimeException ? $e->getMessage() : 'خطای سیستمی (آیا migration 11 اجرا شده؟)');
    }
    if ($r['recipients'] === 0) return 'پیامکی ارسال نشد: برای هیچ‌کدام از دانش‌آموزان این کلاس شماره‌ی موبایل معتبرِ گیرنده ثبت نیست.';
    $msg = "پیامک برای {$r['recipients']} شماره: " . ($r['sent'] ? "{$r['sent']} ارسال‌شده" : '') . ($r['failed'] ? " {$r['failed']} ناموفق" : '')
         . ($r['pending'] ? " {$r['pending']} در صف (سرویس پیامک در «تنظیمات» فعال نیست؛ فقط در سوابق پیامک ثبت شد)" : '');
    if ($r['no_phone'] > 0) $msg .= " — {$r['no_phone']} دانش‌آموز شماره‌ی گیرنده نداشتند";
    return trim($msg) . '.';
}

function exam_page(string $role): void
{
    global $pdo;
    $user      = current_user();
    $teacherId = $role === 'teacher' ? ui_teacher_id($pdo, (int)$user['id']) : 0;
    $classes   = cancel_allowed_classes($pdo, $role, $teacherId);
    $allowed   = array_map(fn($c) => (int)$c['id'], $classes);
    $canSendSms = $role === 'admin';
    $flash = ''; $errors = [];

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action = $_POST['action'] ?? '';
        if ($action === 'add') {
            $classId = (int)($_POST['class_id'] ?? 0);
            $type    = $_POST['exam_type'] ?? '';
            $date    = trim($_POST['exam_date'] ?? '');
            $from    = (int)ui_en_digits((string)($_POST['from_page'] ?? '0'));
            $to      = (int)ui_en_digits((string)($_POST['to_page'] ?? '0'));
            if (!in_array($classId, $allowed, true))            $errors[] = 'کلاس انتخاب‌شده معتبر نیست.';
            elseif (!isset(EXAM_TYPES[$type]))                  $errors[] = 'نوع امتحان را انتخاب کنید.';
            elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false) $errors[] = 'تاریخ امتحان را انتخاب کنید.';
            elseif ($date < date('Y-m-d'))                      $errors[] = 'تاریخ امتحان نمی‌تواند در گذشته باشد.';
            elseif ($from < 1 || $to < 1 || $from > $to || $to > 9999) $errors[] = 'محدوده‌ی صفحه‌ها معتبر نیست (صفحه‌ی شروع باید کوچک‌تر یا مساوی صفحه‌ی پایان باشد).';
            else {
                $pdo->prepare("
                    INSERT INTO class_exams (class_id, exam_type, exam_date, from_page, to_page, created_by, created_by_role)
                    VALUES (?,?,?,?,?,?,?)
                    ON DUPLICATE KEY UPDATE from_page = VALUES(from_page), to_page = VALUES(to_page),
                        created_by = VALUES(created_by), created_by_role = VALUES(created_by_role), created_at = NOW()
                ")->execute([$classId, $type, $date, $from, $to, $user['id'], $role]);
                $flash = 'امتحان اعلام شد و در صفحه‌ی اولیای این کلاس نمایش داده می‌شود.';
                if ($canSendSms && !empty($_POST['send_sms'])) {
                    $eid = (int)$pdo->query("SELECT id FROM class_exams WHERE class_id=" . (int)$classId . " AND exam_type=" . $pdo->quote($type) . " AND exam_date=" . $pdo->quote($date))->fetchColumn();
                    $flash .= ' ' . exam_sms_flash($pdo, $eid);
                }
            }
        } elseif ($action === 'send_sms') {
            $id = (int)($_POST['id'] ?? 0);
            $st = $pdo->prepare("SELECT class_id FROM class_exams WHERE id=?"); $st->execute([$id]);
            $row = $st->fetch();
            if ($canSendSms && $row && in_array((int)$row['class_id'], $allowed, true)) $flash = exam_sms_flash($pdo, $id);
        } elseif ($action === 'delete') {
            $id = (int)($_POST['id'] ?? 0);
            $st = $pdo->prepare("SELECT class_id FROM class_exams WHERE id=?"); $st->execute([$id]);
            $row = $st->fetch();
            if ($row && in_array((int)$row['class_id'], $allowed, true)) {
                $pdo->prepare("DELETE FROM class_exams WHERE id=?")->execute([$id]);
                $flash = 'اعلام امتحان حذف شد.';
            }
        }
    }

    $rows = [];
    if ($allowed) {
        $in = implode(',', $allowed);
        $rows = $pdo->query("
            SELECT e.*, c.name AS class_name, u.full_name AS by_name
            FROM class_exams e JOIN classes c ON c.id = e.class_id LEFT JOIN users u ON u.id = e.created_by
            WHERE e.class_id IN ($in) AND e.exam_date >= DATE_SUB(CURDATE(), INTERVAL 14 DAY)
            ORDER BY e.exam_date DESC, e.id DESC
        ")->fetchAll();
    }
    $roleLabels = ['admin' => 'مدیر', 'teacher' => 'معلم', 'secretary' => 'منشی'];

    ui_page_start('اعلام امتحان', 'dashboard.php', '../', $role === 'admin');
    ui_flash($flash, $errors);
    ?>
    <form method="POST" class="px-5 py-5 space-y-3">
        <input type="hidden" name="action" value="add">
        <div>
            <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">کلاس</label>
            <select name="class_id" required class="<?= UI_INPUT ?>">
                <option value="">انتخاب کلاس...</option>
                <?php foreach ($classes as $c): ?><option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="flex gap-2">
            <?php foreach (EXAM_TYPES as $k => $label): ?>
            <label class="flex-1 text-center text-xs py-2.5 rounded-xl border border-zinc-300 dark:border-zinc-600 text-zinc-600 dark:text-zinc-300 cursor-pointer has-[:checked]:bg-zinc-900 has-[:checked]:text-white dark:has-[:checked]:bg-white dark:has-[:checked]:text-zinc-900">
                <input type="radio" name="exam_type" value="<?= $k ?>" class="hidden" required> امتحان <?= e($label) ?>
            </label>
            <?php endforeach; ?>
        </div>
        <div>
            <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">تاریخ امتحان</label>
            <input type="date" name="exam_date" required value="<?= date('Y-m-d') ?>" class="<?= UI_INPUT ?>">
        </div>
        <div class="grid grid-cols-2 gap-2">
            <div><label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">از صفحه</label>
                <input type="number" name="from_page" min="1" max="9999" required inputmode="numeric" class="<?= UI_INPUT ?>"></div>
            <div><label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">تا صفحه</label>
                <input type="number" name="to_page" min="1" max="9999" required inputmode="numeric" class="<?= UI_INPUT ?>"></div>
        </div>
        <?php if ($canSendSms): ?>
        <label class="flex items-start gap-2 text-xs text-zinc-600 dark:text-zinc-300 leading-6">
            <input type="checkbox" name="send_sms" value="1" class="mt-1.5">
            <span>همزمان پیامک اعلام امتحان برای اولیا ارسال شود (به مادر، و اگر شماره‌ی مادر نبود به پدر؛ مطابق تنظیم «گیرنده‌ی پیامک امتحان»)</span>
        </label>
        <?php endif; ?>
        <button type="submit" class="<?= UI_BTN ?>">اعلام امتحان</button>
        <p class="text-[10px] text-zinc-400 leading-5">نمونه‌ی متن برای اولیا: «کلاس ۱۰۹: امتحان میان‌ترم روز یکشنبه تاریخ ۳/۰۸/۱۴۰۵ از صفحه ۱۲ تا صفحه ۴۵ برگزار می‌شود.»</p>
    </form>

    <div class="px-5 space-y-2">
        <h2 class="text-xs font-medium text-zinc-500 dark:text-zinc-400 mb-2">امتحان‌های اعلام‌شده</h2>
        <?php foreach ($rows as $r): $isPast = $r['exam_date'] < date('Y-m-d'); ?>
        <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-3 flex items-center gap-3 <?= $isPast ? 'opacity-50' : '' ?>">
            <div class="flex-1 min-w-0">
                <p class="text-sm text-zinc-900 dark:text-white leading-6"><?= e(exam_line($r)) ?></p>
                <p class="text-[10px] text-zinc-400">ثبت: <?= e($roleLabels[$r['created_by_role']] ?? '') ?> <?= e($r['by_name'] ?? '') ?><?= $isPast ? ' · (گذشته)' : '' ?></p>
            </div>
            <div class="flex flex-col items-end gap-1 shrink-0">
                <?php if (!$isPast && $canSendSms): ?>
                <form method="POST" onsubmit="return confirm('<?= !empty($r['sms_sent_at']) ? 'پیامک قبلاً ارسال شده است. دوباره برای همه ارسال شود؟' : 'پیامک اعلام امتحان برای اولیای این کلاس ارسال شود؟' ?>')">
                    <input type="hidden" name="action" value="send_sms"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                    <button type="submit" class="text-[11px] text-blue-600 px-2 py-1 border border-blue-200 dark:border-blue-800 rounded-lg"><?= !empty($r['sms_sent_at']) ? 'ارسال مجدد پیامک' : 'ارسال پیامک' ?></button>
                </form>
                <?php if (!empty($r['sms_sent_at'])): ?><span class="text-[9px] text-green-600">پیامک: <?= e(ui_fa_digits(gregorianToJalali(date('Y-m-d', strtotime($r['sms_sent_at']))))) ?> · <?= ui_fa_digits((string)(int)$r['sms_count']) ?> شماره</span><?php endif; ?>
                <?php endif; ?>
                <form method="POST" onsubmit="return confirm('این اعلام حذف شود؟')">
                    <input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                    <button type="submit" class="text-[11px] text-red-500 px-2 py-1">حذف</button>
                </form>
            </div>
        </div>
        <?php endforeach; ?>
        <?php if (!$rows): ?><p class="text-xs text-zinc-400 text-center py-6">امتحانی اعلام نشده است.</p><?php endif; ?>
    </div>
    <?php
    ui_page_end();
}

/** بنر آبیِ امتحان برای داشبورد اولیا (تا پایان روز امتحان) */
function exam_parent_banner_html(PDO $pdo, array $children): string
{
    if (!$children) return '';
    $ids = array_map(fn($c) => (int)$c['id'], $children);
    $names = [];
    foreach ($children as $c) $names[(int)$c['id']] = $c['full_name'] ?? '';
    $in = implode(',', $ids);
    try {
        $rows = $pdo->query("
            SELECT e.*, c.name AS class_name, cs.student_id
            FROM class_exams e
            JOIN classes c ON c.id = e.class_id
            JOIN class_students cs ON cs.class_id = c.id AND cs.is_active = 1
            WHERE cs.student_id IN ($in) AND e.exam_date >= CURDATE()
            ORDER BY e.exam_date ASC, e.id ASC
        ")->fetchAll();
    } catch (Throwable $e) { return ''; }   // قبل از migration 9
    if (!$rows) return '';

    $grouped = [];
    foreach ($rows as $r) {
        $grouped[$r['id']] ??= ['row' => $r, 'students' => []];
        $grouped[$r['id']]['students'][] = $names[(int)$r['student_id']] ?? '';
    }
    $multi = count($children) > 1;
    $html = '';
    foreach ($grouped as $g) {
        $line = exam_line($g['row']);
        if ($multi) $line = '(' . implode('، ', array_unique($g['students'])) . ') ' . $line;
        $html .= '<div class="mx-5 mt-4 bg-blue-600 text-white rounded-2xl px-4 py-3 flex items-start gap-2.5" role="note">'
              .  '<svg class="w-5 h-5 shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>'
              .  '<p class="text-sm font-medium leading-6">' . e($line) . '</p></div>';
    }
    return $html;
}
