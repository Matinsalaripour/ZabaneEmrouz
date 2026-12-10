<?php
// =====================================================================
// admin/class_print_secretary.php — «لیست منشی» (چاپ)
// قالب: کاغذ Letter افقی، ۱۵ ردیف در هر برگه، مطابق فایل «لیست_منشی».
// نام دانش‌آموز، شماره‌ی پدر/مادر/دانش‌آموز و مشخصات کلاس خودکار پر می‌شود.
// برای هر ۱۵ دانش‌آموز یک برگه‌ی جدید ساخته می‌شود؛ برگه‌ی آخر با ردیف خالی تکمیل می‌شود.
// =====================================================================
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/ui.php';
require_once __DIR__ . '/../includes/student_avatar.php';
require_role(['admin', 'secretary']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';

$classId = (int)($_GET['class_id'] ?? 0);
if ($classId <= 0) redirect('admin/classes.php');

$st = $pdo->prepare("
    SELECT c.*, u.full_name AS teacher_name
    FROM classes c
    LEFT JOIN teachers tc ON tc.id = c.teacher_id
    LEFT JOIN users u ON u.id = tc.user_id
    WHERE c.id = ?
");
$st->execute([$classId]);
$class = $st->fetch();
if (!$class) redirect('admin/classes.php');

// دانش‌آموزان فعال کلاس + شماره‌ها (پدر/مادر از حساب والد، شماره‌ی دانش‌آموز از پروفایل خودش)
$hasHome = true;
try { $pdo->query("SELECT home_phone FROM students LIMIT 1"); } catch (Throwable $e) { $hasHome = false; }   // قبل از migration 9
$homeCol = $hasHome ? 's.home_phone' : 'NULL';
$st = $pdo->prepare("
    SELECT s.id, s.full_name, MAX(s.avatar) AS avatar, s.phone AS student_phone, $homeCol AS home_phone,
           MAX(NULLIF(u.father_phone, '')) AS father_phone,
           MAX(NULLIF(u.mother_phone, '')) AS mother_phone
    FROM class_students cs
    JOIN students s ON s.id = cs.student_id
    LEFT JOIN student_parent sp ON sp.student_id = s.id
    LEFT JOIN users u ON u.id = sp.parent_user_id
    WHERE cs.class_id = ? AND cs.is_active = 1
    GROUP BY s.id, s.full_name, s.phone" . ($hasHome ? ', s.home_phone' : '') . "
    ORDER BY s.full_name
");
$st->execute([$classId]);
$students = $st->fetchAll();

// روز و ساعت کلاس: «یکشنبه ۱۶:۰۰–۱۷:۳۰ ، سه‌شنبه ...»
$days = $pdo->prepare("SELECT weekday, week_type, start_time, end_time FROM class_days WHERE class_id=? ORDER BY weekday, start_time");
$days->execute([$classId]);
$weekdayNames = [0 => 'یکشنبه', 1 => 'دوشنبه', 2 => 'سه‌شنبه', 3 => 'چهارشنبه', 4 => 'پنجشنبه', 5 => 'جمعه', 6 => 'شنبه'];
$hm = fn($t) => ui_fa_digits(substr((string)$t, 0, 5));
$parts = [];
foreach ($days->fetchAll() as $d) {
    $wt = $d['week_type'] === 'all' ? '' : ' (هفته‌ی ' . $d['week_type'] . ')';
    $time = ($d['start_time'] && $d['start_time'] !== '00:00:00') ? ' ' . $hm($d['start_time']) . ' تا ' . $hm($d['end_time']) : '';
    $parts[] = ($weekdayNames[(int)$d['weekday']] ?? '') . $time . $wt;
}
if (!$parts && $class['start_time']) {
    $parts[] = $hm($class['start_time']) . ' تا ' . $hm($class['end_time']);
}
$dayTime = implode('، ', $parts);

$perPage = 15;
$pages   = max(1, (int)ceil(count($students) / $perPage));
$digits  = fn($v) => ui_fa_digits((string)($v ?? ''));
/**
 * شماره را همان‌طور که می‌خوانیم گروه‌بندی می‌کند:
 *   موبایل  ۰۹۱۹ ۳۶۰ ۱۴ ۷۰   (۴-۳-۲-۲)
 *   ثابت    ۰۲۱ ۶۵۴۴ ۹۰ ۹۲   (۳-۴-۲-۲ با کد شهر)  یا  ۶۵۴۴ ۹۰ ۹۲ (بدون کد)
 */
function secretary_fmt_phone(?string $v): string
{
    $d = preg_replace('/\D+/', '', ui_en_digits((string)$v));
    if ($d === '') return '';
    if (strlen($d) === 10 && $d[0] === '9') $d = '0' . $d;                    // ۹۱۹... ← ۰۹۱۹...
    if (strlen($d) === 11 && str_starts_with($d, '09')) $out = substr($d, 0, 4) . ' ' . substr($d, 4, 3) . ' ' . substr($d, 7, 2) . ' ' . substr($d, 9, 2);
    elseif (strlen($d) === 11 && $d[0] === '0')          $out = substr($d, 0, 3) . ' ' . substr($d, 3, 4) . ' ' . substr($d, 7, 2) . ' ' . substr($d, 9, 2);
    elseif (strlen($d) === 8)                            $out = substr($d, 0, 4) . ' ' . substr($d, 4, 2) . ' ' . substr($d, 6, 2);
    else                                                 $out = $d;
    return ui_fa_digits($out);
}
$phone = fn($v) => ($t = secretary_fmt_phone($v)) !== '' ? '<span dir="ltr" style="unicode-bidi:isolate">' . e($t) . '</span>' : '';
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>لیست منشی <?= e($class['name']) ?> | <?= e($appName) ?></title>
    <link href="../assets/css/style.css" rel="stylesheet">
    <style>
        /* Letter افقی، حاشیه‌ها مطابق فایل نمونه */
        @page { size: 279.4mm 215.9mm; margin: 8mm 8mm 8mm 8mm; }   /* حاشیه‌ی امن برای چاپگر: گوشه‌ها بریده نشوند */
        * { box-sizing: border-box; }
        html, body { margin: 0; padding: 0; background: #e5e7eb; }
        body { font-family: 'Peyda400', Tahoma, sans-serif; color: #000; }
        .bar { max-width: 640px; margin: 0 auto; padding: 14px 16px; display: flex; gap: 10px; align-items: center; background: #18181b; color: #fff; }
        .bar a { color: #a1a1aa; text-decoration: none; }
        .bar button { margin-right: auto; background: #3b82f6; color: #fff; border: 0; border-radius: 8px; padding: 8px 14px; font-family: inherit; font-size: 13px; cursor: pointer; }
        .hint { max-width: 640px; margin: 8px auto; font-size: 11px; color: #52525b; text-align: center; line-height: 1.9; }
        .sheet { width: 100%; max-width: 263.4mm; margin: 10px auto; background: #fff; page-break-after: always; break-after: page; }
        .sheet:last-of-type { page-break-after: auto; break-after: auto; }
        table { border-collapse: collapse; table-layout: fixed; width: 100%; }
        .head { margin-bottom: 3mm; }
        .head td { font-family: 'Peyda700', Tahoma, sans-serif; font-size: 14pt; height: 9mm; vertical-align: middle; padding: 0 1mm; border: 0; white-space: nowrap; }
        .head td span { font-family: 'Peyda500', Tahoma, sans-serif; font-size: 11.5pt; }
        .head td span.fill { display: inline-block; width: 78mm; border-bottom: 1.5pt dotted #000; height: 6mm; vertical-align: bottom; }
        .grid th, .grid td { border: 0.75pt solid #000; padding: 0 1.5mm; }
        .grid th { background: #bfbfbf; font-family: 'Peyda800', Tahoma, sans-serif; font-size: 9pt; height: 7mm; text-align: center; }
        .grid td { height: 11.4mm; font-size: 13pt; font-family: 'Peyda700', Tahoma, sans-serif; vertical-align: middle; text-align: center; line-height: 1.25; }
        .grid td.num { vertical-align: top; text-align: right; font-size: 8pt; font-family: 'Peyda500', Tahoma, sans-serif; padding: 0.5mm 1.2mm 0 0; }
        .grid td.name { text-align: right; font-size: 12.5pt; font-family: 'Peyda800', Tahoma, sans-serif; }
        .grid tr.even td { background: #d9d9d9; }
        .grid, .grid * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        @media print {
            html, body { background: #fff; }
            .no-print { display: none !important; }
            .sheet { margin: 0; }
        }
    </style>
</head>
<body>
<div class="bar no-print">
    <a href="classes.php">→ بازگشت</a>
    <span>لیست منشی — <?= e($class['name']) ?></span>
    <button type="button" onclick="window.print()">چاپ / ذخیره PDF</button>
</div>
<p class="hint no-print">
    در پنجره‌ی چاپ: اندازه‌ی کاغذ <b>Letter</b>، جهت <b>Landscape (افقی)</b>، Margins روی <b>Default/None</b>،
    و تیک «Headers and footers» برداشته شود. <?= count($students) ?> دانش‌آموز — <?= $pages ?> برگه.
</p>

<?php for ($p = 0; $p < $pages; $p++): ?>
<div class="sheet">
    <table class="head">
        <tr>
            <td style="width:27%">کلاس: <span><?= e($class['name']) ?></span></td>
            <td style="width:25%">دبیر: <span><?= e($class['teacher_name'] ?? '') ?></span></td>
            <td class="time" style="width:48%">روز و ساعت: <span class="fill"></span></td>
        </tr>
    </table>
    <table class="grid">
        <colgroup>
            <col style="width:4%"><col style="width:20%"><col style="width:16.5%">
            <col style="width:19.5%"><col style="width:20%"><col style="width:20%">
        </colgroup>
        <thead>
            <tr>
                <th>ردیف</th><th>نام و نام خانوادگی</th><th>شماره منزل</th>
                <th>شماره مادر</th><th>شماره پدر</th><th>شماره دانش آموز</th>
            </tr>
        </thead>
        <tbody>
        <?php for ($r = 0; $r < $perPage; $r++):
            $idx = $p * $perPage + $r; $s = $students[$idx] ?? null; ?>
            <tr class="<?= $r % 2 === 1 ? 'even' : '' ?>">
                <td class="num"><?= $digits($idx + 1) ?></td>
                <td class="name"><?= $s ? student_avatar_badge_html($s['avatar'] ?? null, $s['full_name'], 'sm') . ' ' . e($s['full_name']) : '' ?></td>
                <td><?= $s ? $phone($s['home_phone'] ?? null) : '' ?></td>
                <td><?= $s ? $phone($s['mother_phone']) : '' ?></td>
                <td><?= $s ? $phone($s['father_phone']) : '' ?></td>
                <td><?= $s ? $phone($s['student_phone']) : '' ?></td>
            </tr>
        <?php endfor; ?>
        </tbody>
    </table>
</div>
<?php endfor; ?>
</body>
</html>
