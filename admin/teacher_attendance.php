<?php
require_once __DIR__ . '/../config.php';
require_role(['admin', 'secretary']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';
$user     = current_user();
$flash = ''; $errors = [];

// نکته (رفع اشکال صفحه‌ی حضور و غیاب معلمان): بلاک‌های ذخیره‌سازی این صفحه
// از قبل با db_query() در برابر خطای گذرای #1615 محافظت شده بودند، اما این
// سه کوئری خواندنی (لیست معلمان، وضعیت‌های ثبت‌شده، تاریخ‌های اخیر) هنوز
// مستقیم با $pdo->query()/$pdo->prepare() اجرا می‌شدند و بدون try/catch —
// یعنی اگر همان خطای گذرا روی یکی از همین‌ها رخ می‌داد، کل صفحه به‌جای
// نمایش دوباره، با خطای ۵۰۰/صفحه‌ی سفید متوقف می‌شد. حالا مثل بقیه‌ی صفحه
// از db_query() استفاده می‌کنند.
$teachers = db_query($pdo, "
    SELECT t.id, u.full_name FROM teachers t JOIN users u ON u.id = t.user_id WHERE u.is_active = 1 ORDER BY u.full_name
")->fetchAll();

$selectedDate = $_GET['date'] ?? date('Y-m-d');
$selectedShift = ($_GET['shift'] ?? 'morning') === 'afternoon' ? 'afternoon' : 'morning';

// =====================================================
// ذخیره‌ی حضور و غیاب معلمان (فقط مدیر یا منشی — قابل ویرایش در هر زمان)
// هر رکورد بر اساس (معلم، تاریخ، شیفت) یکتا است — چون معلمی که هم صبح و
// هم بعدازظهر تدریس می‌کند ممکن است در هر شیفت وضعیت متفاوتی داشته باشد.
//
// ذخیره‌ی تکی هر معلم (AJAX): وقتی مدیر روی دکمه‌ی «ذخیره»ی زیر نام یک
// معلم خاص کلیک می‌کند، فقط همان یک رکورد ذخیره می‌شود — بدون رفرش صفحه
// و بدون اینکه تغییرات ثبت‌نشده‌ی سایر معلمان از دست برود.
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_save'])) {
    header('Content-Type: application/json; charset=UTF-8');
    $postDate = $_POST['attendance_date'] ?? $selectedDate;
    $postShift = ($_POST['shift'] ?? 'morning') === 'afternoon' ? 'afternoon' : 'morning';
    $teacherId = (int)($_POST['teacher_id'] ?? 0);
    $status = $_POST['status'] ?? '';

    if (!$teacherId || !in_array($status, ['present', 'absent', 'late', 'no_class'], true)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'ورودی نامعتبر است.']);
        exit;
    }

    // نکته‌ی مهم (رفع اشکال): این بلاک قبلاً مستقیماً از $pdo->prepare()/execute()
    // استفاده می‌کرد که در برابر خطای گذرای معروف #1615 («Prepared statement
    // needs to be re-prepared» — رایج در هاست‌های اشتراکی، مثلاً وقتی چند
    // ذخیره‌ی پشت‌سرهم برای چند معلم مختلف به‌سرعت ارسال شوند) محافظت نداشت.
    // یک خطای گذرا در وسط این بلاک باعث می‌شد پاسخ به‌جای JSON معتبر، خطای
    // PHP/صفحه‌ی خالی برگرداند و در سمت کاربر به‌صورت «خطای شبکه» نمایش داده
    // شود؛ در حالی که ذخیره‌سازی داده اصلاً موفق نشده بود. حالا از db_query()
    // (که همین خطا را تا ۳ بار خودکار دوباره تلاش می‌کند) استفاده می‌شود و
    // کل بلاک هم در try/catch قرار گرفته تا هر خطای دیگری هم همیشه یک پاسخ
    // JSON معتبر و قابل‌فهم برای کاربر برگرداند، نه یک پاسخ خراب.
    //
    // نکته‌ی دوم (رفع اشکال واقعی‌تر): ستون recorded_by یک کلید خارجی به
    // users(id) است. اگر آی‌دی کاربر لاگین‌شده در سشن به هر دلیلی (مثلاً
    // بازسازی/ایمپورت دیتابیس، یا حذف/تغییر آن حساب) دیگر در جدول users
    // وجود نداشته باشد، درج به‌خاطر نقض کلید خارجی همیشه (نه فقط گاهی)
    // شکست می‌خورد — که دقیقاً با «باز هم همین خطا» در گزارش شما هم‌خوانی
    // دارد. حالا قبل از درج، وجود این آی‌دی بررسی می‌شود و در صورت نامعتبر
    // بودن، recorded_by به‌جای شکست کل عملیات، NULL ذخیره می‌شود.
    try {
        // نکته (رفع اشکال «Column 'id' in field list is ambiguous»): چون هم
        // teachers و هم users ستونی به نام id دارند، نوشتن ساده‌ی «id» در
        // SELECT وقتی این دو جدول JOIN شده‌اند برای MySQL مبهم است و همیشه
        // (نه گاه‌به‌گاه) با همین خطا شکست می‌خورد. با مشخص‌کردن نام جدول
        // (t.id) این ابهام برطرف می‌شود.
        $chk = db_query($pdo, "SELECT t.id FROM teachers t JOIN users u ON u.id=t.user_id WHERE t.id=? AND u.is_active=1", [$teacherId]);
        if (!$chk->fetch()) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'معلم یافت نشد.']);
            exit;
        }

        $minutes = $status === 'late' ? (int)($_POST['late_minutes'] ?? 0) : 0;
        $note = trim($_POST['note'] ?? '');
        $recordedBy = null;
        if (!empty($user['id'])) {
            $userChk = db_query($pdo, "SELECT id FROM users WHERE id=?", [$user['id']]);
            $recordedBy = $userChk->fetch() ? $user['id'] : null;
        }

        db_query($pdo, "
            INSERT INTO teacher_attendance (teacher_id, attendance_date, shift, status, late_minutes, note, recorded_by)
            VALUES (?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE status = VALUES(status), late_minutes = VALUES(late_minutes), note = VALUES(note), recorded_by = VALUES(recorded_by)
        ", [$teacherId, $postDate, $postShift, $status, $minutes, $note ?: null, $recordedBy]);

        echo json_encode(['ok' => true]);
    } catch (Throwable $e) {
        http_response_code(500);
        // این صفحه فقط برای مدیر/منشی قابل‌دسترس است (require_role بالای
        // فایل)، بنابراین نمایش پیام فنی واقعی خطر امنیتی ندارد و برای
        // پیدا کردن ریشه‌ی مشکل واقعی لازم است — پیام مبهم قبلی («خطای
        // موقت») باعث می‌شد خطاهای غیرموقت (مثل نقض کلید خارجی) هم همیشه
        // به‌عنوان یک خطای گذرا نمایش داده شوند و هیچ‌وقت واقعاً حل نشوند.
        echo json_encode(['ok' => false, 'error' => 'خطا در ذخیره‌سازی: ' . $e->getMessage()]);
    }
    exit;
}

// ذخیره‌ی همه‌ی معلمان یک‌جا (روش قدیمی، هنوز به‌عنوان جایگزین نگه داشته شده)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postDate = $_POST['attendance_date'] ?? $selectedDate;
    $postShift = ($_POST['shift'] ?? 'morning') === 'afternoon' ? 'afternoon' : 'morning';
    $statuses = $_POST['status'] ?? [];
    $lateMinutes = $_POST['late_minutes'] ?? [];
    $notes = $_POST['note'] ?? [];

    // مثل بلاک ajax_save بالا: از db_query() برای محافظت در برابر خطای
    // گذرای #1615 استفاده می‌شود، و recorded_by هم قبل از درج بررسی
    // می‌شود تا نقض کلید خارجی کل ذخیره‌سازی را متوقف نکند (رجوع کنید به
    // توضیح بالا).
    $recordedBy = null;
    if (!empty($user['id'])) {
        $userChk = db_query($pdo, "SELECT id FROM users WHERE id=?", [$user['id']]);
        $recordedBy = $userChk->fetch() ? $user['id'] : null;
    }
    try {
        foreach ($statuses as $teacherId => $status) {
            $teacherId = (int)$teacherId;
            if (!in_array($status, ['present', 'absent', 'late', 'no_class'], true)) continue;
            $minutes = $status === 'late' ? (int)($lateMinutes[$teacherId] ?? 0) : 0;
            $note = trim($notes[$teacherId] ?? '');
            db_query($pdo, "
                INSERT INTO teacher_attendance (teacher_id, attendance_date, shift, status, late_minutes, note, recorded_by)
                VALUES (?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE status = VALUES(status), late_minutes = VALUES(late_minutes), note = VALUES(note), recorded_by = VALUES(recorded_by)
            ", [$teacherId, $postDate, $postShift, $status, $minutes, $note ?: null, $recordedBy]);
        }
        $flash = 'حضور و غیاب معلمان با موفقیت ذخیره شد.';
    } catch (Throwable $e) {
        // پیام فنی واقعی (رجوع کنید به توضیح بالا در بلاک ajax_save)
        $errors[] = 'خطا در ذخیره‌سازی: ' . $e->getMessage();
    }
    $selectedDate = $postDate;
    $selectedShift = $postShift;
}

// وضعیت‌های ثبت‌شده‌ی این تاریخ + شیفت
$existingStatus = [];
$stmt = db_query($pdo, "SELECT * FROM teacher_attendance WHERE attendance_date=? AND shift=?", [$selectedDate, $selectedShift]);
foreach ($stmt->fetchAll() as $row) {
    $existingStatus[$row['teacher_id']] = $row;
}

// تاریخ‌های اخیری که برای آن‌ها حضور و غیاب ثبت شده (برای دسترسی سریع/ویرایش)
$recentDates = db_query($pdo, "SELECT DISTINCT attendance_date FROM teacher_attendance ORDER BY attendance_date DESC LIMIT 10")->fetchAll();

$counts = ['present' => 0, 'absent' => 0, 'late' => 0];
foreach ($existingStatus as $r) {
    // اگر رکوردی از قبل با وضعیت «بدون کلاس» ثبت شده باشد (از زمانی که آن
    // دکمه وجود داشت)، در این شمارش نادیده گرفته می‌شود چون دیگر دکمه‌ای
    // برایش نمایش داده نمی‌شود — رکورد در دیتابیس دست‌نخورده باقی می‌ماند.
    if (isset($counts[$r['status']])) $counts[$r['status']]++;
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>حضور و غیاب معلمان | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <link href="../assets/css/style.css" rel="stylesheet">
    <link href="../assets/css/admin-desktop-scale.css?v=<?= (int)filemtime(__DIR__ . '/../assets/css/admin-desktop-scale.css') ?>" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
    <div class="max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-10">

        <header class="bg-zinc-900 dark:bg-zinc-950 px-5 pt-12 pb-5 flex items-center gap-3 sticky top-0 z-10">
            <a href="<?= is_secretary() ? '../secretary/dashboard.php' : 'dashboard.php' ?>" class="text-zinc-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>
            <h1 class="text-white text-base font-medium flex-1">حضور و غیاب معلمان</h1>
        </header>

        <?php if ($flash): ?>
        <div class="mx-5 mt-4 bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3"><?= e($flash) ?></div>
        <?php endif; ?>
        <?php if ($errors): ?>
        <div class="mx-5 mt-4 bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3"><?= e(implode(' ', $errors)) ?></div>
        <?php endif; ?>

        <!-- انتخاب تاریخ -->
        <form method="GET" class="px-5 pt-5">
            <input type="hidden" name="shift" value="<?= e($selectedShift) ?>">
            <input type="date" name="date" value="<?= e($selectedDate) ?>" onchange="this.form.submit()"
                class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-3 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
        </form>

        <!-- انتخاب شیفت: صبح یا بعدازظهر -->
        <form method="GET" class="px-5 pt-3">
            <input type="hidden" name="date" value="<?= e($selectedDate) ?>">
            <div class="flex gap-2 bg-zinc-100 dark:bg-zinc-900 rounded-xl p-1">
                <label class="flex-1 text-center text-xs rounded-lg py-2 cursor-pointer text-zinc-500 dark:text-zinc-400 transition-colors
                    has-[:checked]:bg-blue-500 has-[:checked]:text-white has-[:checked]:font-medium has-[:checked]:shadow-sm">
                    <input type="radio" name="shift" value="morning" class="hidden" onchange="this.form.submit()" <?= $selectedShift==='morning'?'checked':'' ?>> شیفت صبح
                </label>
                <label class="flex-1 text-center text-xs rounded-lg py-2 cursor-pointer text-zinc-500 dark:text-zinc-400 transition-colors
                    has-[:checked]:bg-blue-500 has-[:checked]:text-white has-[:checked]:font-medium has-[:checked]:shadow-sm">
                    <input type="radio" name="shift" value="afternoon" class="hidden" onchange="this.form.submit()" <?= $selectedShift==='afternoon'?'checked':'' ?>> شیفت بعدازظهر
                </label>
            </div>
        </form>

        <!-- تاریخ‌های اخیر (برای ویرایش سریع) -->
        <?php if ($recentDates): ?>
        <div class="px-5 pt-3 flex gap-2 overflow-x-auto">
            <?php foreach ($recentDates as $rd): ?>
            <a href="?date=<?= $rd['attendance_date'] ?>&shift=<?= e($selectedShift) ?>"
               class="shrink-0 text-[11px] px-3 py-1.5 rounded-full border <?= $rd['attendance_date'] == $selectedDate ? 'bg-blue-500 text-white border-blue-500' : 'bg-zinc-50 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400 border-zinc-200 dark:border-zinc-700' ?>">
                <?= e(gregorianToJalali($rd['attendance_date'])) ?>
            </a>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <!-- آمار روز انتخاب‌شده -->
        <?php if (!empty($existingStatus)): ?>
        <div class="px-5 pt-4">
            <p class="text-[11px] text-zinc-400 mb-2">آمار <?= $selectedShift === 'morning' ? 'شیفت صبح' : 'شیفت بعدازظهر' ?> — <?= e(gregorianToJalali($selectedDate)) ?></p>
            <div class="grid grid-cols-3 gap-2">
            <?php foreach ([
                ['present','حاضر','green'],['absent','غایب','red'],['late','تأخیر','orange']
            ] as [$key,$lbl,$clr]): ?>
            <div class="text-center bg-<?= $clr ?>-50 dark:bg-<?= $clr ?>-900/20 rounded-xl py-2">
                <div class="text-sm font-bold text-<?= $clr ?>-600 dark:text-<?= $clr ?>-400"><?= $counts[$key] ?></div>
                <div class="text-[10px] text-zinc-500 dark:text-zinc-400"><?= $lbl ?></div>
            </div>
            <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- فرم ثبت/ویرایش — هر معلم دکمه‌ی ذخیره‌ی مستقل خودش را دارد -->
        <div class="px-5 py-5">
            <input type="hidden" id="attendance_date_field" value="<?= e($selectedDate) ?>">
            <input type="hidden" id="shift_field" value="<?= e($selectedShift) ?>">

            <div class="space-y-2">
                <?php foreach ($teachers as $t):
                    $cur = $existingStatus[$t['id']]['status'] ?? 'present';
                    $curMin = $existingStatus[$t['id']]['late_minutes'] ?? '';
                    $curNote = $existingStatus[$t['id']]['note'] ?? '';
                ?>
                <div class="bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl p-3" data-teacher-card="<?= $t['id'] ?>">
                    <div class="flex items-center gap-3">
                        <p class="flex-1 text-sm text-zinc-900 dark:text-white"><?= e($t['full_name']) ?></p>
                        <div class="flex gap-1">
                            <?php foreach ([
                                'present'  => ['✓', 'حاضر', '#22c55e'],
                                'absent'   => ['✗', 'غایب', '#ef4444'],
                                'late'     => ['⏱', 'تأخیر', '#f97316'],
                            ] as $val => [$icon, $label, $colorHex]): ?>
                            <label class="cursor-pointer text-center text-xs w-9 h-9 flex items-center justify-center rounded-lg border border-zinc-300 dark:border-zinc-600 text-zinc-500 dark:text-zinc-400 transition-colors has-[:checked]:bg-[var(--active-color)] has-[:checked]:border-[var(--active-color)] has-[:checked]:text-white"
                                title="<?= e($label) ?>" style="--active-color: <?= $colorHex ?>;">
                                <input type="radio" name="status[<?= $t['id'] ?>]" value="<?= $val ?>" class="hidden"
                                    onchange="toggleLateInput(<?= $t['id'] ?>, this.value); markDirty(<?= $t['id'] ?>)" <?= $cur === $val ? 'checked' : '' ?>>
                                <span class="font-bold"><?= $icon ?></span>
                            </label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div id="late_wrap_<?= $t['id'] ?>" class="<?= $cur === 'late' ? '' : 'hidden' ?> mt-2">
                        <input type="number" min="1" name="late_minutes[<?= $t['id'] ?>]" placeholder="دقیقه تأخیر" value="<?= e((string)$curMin) ?>"
                            <?= $cur !== 'late' ? 'disabled' : '' ?> oninput="markDirty(<?= $t['id'] ?>)"
                            class="w-full bg-white dark:bg-zinc-700 border border-zinc-300 dark:border-zinc-600 rounded-lg px-3 py-1.5 text-xs text-zinc-900 dark:text-white outline-none">
                    </div>

                    <input type="text" name="note[<?= $t['id'] ?>]" value="<?= e($curNote) ?>" placeholder="یادداشت اختیاری..." oninput="markDirty(<?= $t['id'] ?>)"
                        class="w-full bg-white dark:bg-zinc-700 border border-zinc-300 dark:border-zinc-600 rounded-lg px-3 py-1.5 text-xs text-zinc-900 dark:text-white outline-none mt-2">

                    <div class="flex items-center gap-2 mt-2.5">
                        <button type="button" onclick="saveTeacherAttendance(<?= $t['id'] ?>)"
                            id="save_btn_<?= $t['id'] ?>"
                            class="flex-1 bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-lg py-2 text-xs font-medium">ذخیره</button>
                        <span id="save_status_<?= $t['id'] ?>" class="text-[11px]"></span>
                    </div>
                </div>
                <?php endforeach; ?>

                <?php if (!$teachers): ?>
                <p class="text-center text-sm text-zinc-400 py-10">معلمی ثبت نشده است.</p>
                <?php endif; ?>
            </div>
        </div>

    </div>
    <?= theme_toggle_script() ?>
    <script>
        function toggleLateInput(teacherId, value) {
            const wrap = document.getElementById('late_wrap_' + teacherId);
            const isLate = value === 'late';
            wrap.classList.toggle('hidden', !isLate);
            const input = wrap.querySelector('input[name^="late_minutes"]');
            if (input) {
                input.disabled = !isLate;
                if (isLate && !input.value) input.value = 1;
            }
        }

        // وقتی کاربر چیزی را برای یک معلم خاص تغییر می‌دهد، دکمه‌ی ذخیره‌ی
        // همان معلم را کمی برجسته می‌کنیم تا مشخص باشد تغییری ثبت‌نشده دارد
        function markDirty(teacherId) {
            const btn = document.getElementById('save_btn_' + teacherId);
            if (btn) btn.classList.add('ring-2', 'ring-amber-400');
            const status = document.getElementById('save_status_' + teacherId);
            if (status) status.textContent = '';
        }

        // ذخیره‌ی فقط یک معلم، بدون رفرش صفحه و بدون از دست رفتن تغییرات سایر معلمان
        async function saveTeacherAttendance(teacherId) {
            const card = document.querySelector('[data-teacher-card="' + teacherId + '"]');
            const btn = document.getElementById('save_btn_' + teacherId);
            const statusEl = document.getElementById('save_status_' + teacherId);
            const statusInput = card.querySelector('input[name="status[' + teacherId + ']"]:checked');

            if (!statusInput) {
                statusEl.textContent = 'یک وضعیت را انتخاب کنید';
                statusEl.className = 'text-[11px] text-red-500';
                return;
            }

            const lateInput = card.querySelector('input[name="late_minutes[' + teacherId + ']"]');
            const noteInput = card.querySelector('input[name="note[' + teacherId + ']"]');

            const formData = new FormData();
            formData.append('ajax_save', '1');
            formData.append('attendance_date', document.getElementById('attendance_date_field').value);
            formData.append('shift', document.getElementById('shift_field').value);
            formData.append('teacher_id', teacherId);
            formData.append('status', statusInput.value);
            formData.append('late_minutes', lateInput ? (lateInput.value || 0) : 0);
            formData.append('note', noteInput ? noteInput.value : '');

            btn.disabled = true;
            const originalText = btn.textContent;
            btn.textContent = 'در حال ذخیره...';

            try {
                const res = await fetch(window.location.pathname, { method: 'POST', body: formData });
                // نکته (رفع اشکال): قبلاً اگر پاسخ سرور JSON معتبر نبود (مثلاً
                // به‌خاطر یک خطای گذرای دیتابیس)، res.json() یک استثنا پرتاب
                // می‌کرد که در catch زیر همیشه به‌صورت «خطای شبکه» نمایش داده
                // می‌شد — حتی وقتی مشکل واقعاً شبکه نبود. سرور حالا همیشه JSON
                // معتبر برمی‌گرداند (رجوع کنید به try/catch در ajax_save)، اما
                // این try/catch اینجا هم به‌عنوان لایه‌ی دوم محافظتی نگه داشته
                // شده است.
                let data;
                try {
                    data = await res.json();
                } catch (parseErr) {
                    statusEl.textContent = 'پاسخ نامعتبر از سرور (کد ' + res.status + ') — دوباره تلاش کنید';
                    statusEl.className = 'text-[11px] text-red-500';
                    return;
                }
                if (data.ok) {
                    statusEl.textContent = 'ذخیره شد ✓';
                    statusEl.className = 'text-[11px] text-green-600 dark:text-green-400';
                    btn.classList.remove('ring-2', 'ring-amber-400');
                } else {
                    statusEl.textContent = data.error || 'خطا در ذخیره';
                    statusEl.className = 'text-[11px] text-red-500';
                }
            } catch (err) {
                statusEl.textContent = 'خطای شبکه — اتصال اینترنت را بررسی کنید';
                statusEl.className = 'text-[11px] text-red-500';
            } finally {
                btn.disabled = false;
                btn.textContent = originalText;
            }
        }
    </script>
    <script src="../assets/js/date-picker.js?v=1.4"></script>
</body>
</html>
