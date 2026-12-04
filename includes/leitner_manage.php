<?php
// =====================================================================
// includes/leitner_manage.php — مدیریت جعبه‌ی لایتنر (مدیر + معلمِ انتخاب‌شده)
//  • گروه‌ها و کتاب‌ها را خودتان می‌سازید/ویرایش/حذف می‌کنید (مثل بخش پادکست)
//  • برای هر کتاب: آپلود اکسل (کلمه، فونتیک، معنی، جمله، معنی جمله، درس)،
//    افزودن/ویرایش/حذف تک‌تک کلمه‌ها و تعیین «درس» هر کلمه
//  • مدیر: انتخاب معلم مسئول
// =====================================================================
require_once __DIR__ . '/ui.php';
require_once __DIR__ . '/leitner.php';

function leitner_manage_page(string $role): void
{
    global $pdo;
    $user = current_user();
    $flash = ''; $errors = [];

    if ($role === 'teacher' && !teacher_has_leitner_access($pdo, (int)$user['id'])) {
        redirect('teacher/dashboard.php');
    }
    if (!leitner_ready($pdo)) {
        ui_page_start('جعبه لایتنر', 'dashboard.php', '../', $role === 'admin', '<link rel="stylesheet" href="../assets/css/leitner.css?v=1">');
        ui_flash('', ['ابتدا فایل‌های sql_migrations/7_school_features.sql و 8_counseling_approval_leitner_groups.sql را روی دیتابیس اجرا کنید.']);
        ui_page_end();
        return;
    }
    $A = $_POST['action'] ?? '';
    $trim = fn($k, $max = 150) => mb_substr(trim((string)($_POST[$k] ?? '')), 0, $max);

    // ---------- مدیر: معلم مسئول ----------
    if ($role === 'admin' && $A === 'set_teacher') {
        $tid = (int)($_POST['teacher_id'] ?? 0);
        $ok = true;
        if ($tid) { $st = $pdo->prepare("SELECT COUNT(*) FROM teachers WHERE id=?"); $st->execute([$tid]); $ok = (bool)$st->fetchColumn(); }
        if ($ok) {
            $pdo->prepare("UPDATE app_settings SET leitner_teacher_id = ? ORDER BY id DESC LIMIT 1")->execute([$tid ?: null]);
            clear_settings_cache();
            $flash = $tid ? 'معلم مسئول جعبه لایتنر ذخیره شد.' : 'دسترسی معلم به جعبه لایتنر برداشته شد.';
        } else $errors[] = 'معلم معتبر نیست.';
    }

    // ---------- گروه‌ها ----------
    if ($A === 'save_group') {
        $id = (int)($_POST['id'] ?? 0); $name = $trim('name', 120);
        if ($name === '') $errors[] = 'نام گروه را بنویسید.';
        elseif ($id) { $pdo->prepare("UPDATE leitner_groups SET name=? WHERE id=?")->execute([$name, $id]); $flash = 'گروه ذخیره شد.'; }
        else { $pdo->prepare("INSERT INTO leitner_groups (name, sort_order) VALUES (?, (SELECT COALESCE(MAX(s),0)+1 FROM (SELECT sort_order s FROM leitner_groups) t))")->execute([$name]); $flash = 'گروه جدید اضافه شد.'; }
    }
    if ($A === 'delete_group') {
        $id = (int)($_POST['id'] ?? 0);
        $st = $pdo->prepare("SELECT id FROM leitner_books WHERE group_id=?"); $st->execute([$id]);
        leitner_delete_books($pdo, array_column($st->fetchAll(), 'id'));
        $pdo->prepare("DELETE FROM leitner_groups WHERE id=?")->execute([$id]);
        $flash = 'گروه با همه‌ی کتاب‌ها و کلمه‌هایش حذف شد.';
    }
    // ---------- کتاب‌ها ----------
    if ($A === 'save_book') {
        $id = (int)($_POST['id'] ?? 0); $gid = (int)($_POST['group_id'] ?? 0); $title = $trim('title');
        $st = $pdo->prepare("SELECT COUNT(*) FROM leitner_groups WHERE id=?"); $st->execute([$gid]);
        if ($title === '') $errors[] = 'نام کتاب را بنویسید.';
        elseif (!$st->fetchColumn()) $errors[] = 'گروه معتبر نیست.';
        elseif ($id) { $pdo->prepare("UPDATE leitner_books SET title=?, group_id=? WHERE id=?")->execute([$title, $gid, $id]); $flash = 'کتاب ذخیره شد.'; }
        else { $pdo->prepare("INSERT INTO leitner_books (group_id, title) VALUES (?,?)")->execute([$gid, $title]); $_GET['book_id'] = (int)$pdo->lastInsertId(); $flash = 'کتاب جدید اضافه شد؛ حالا کلمه‌ها را آپلود کنید.'; }
    }
    if ($A === 'delete_book') {
        leitner_delete_books($pdo, [(int)($_POST['id'] ?? 0)]);
        $flash = 'کتاب با کلمه‌هایش حذف شد.';
        if ((int)($_GET['book_id'] ?? 0) === (int)($_POST['id'] ?? 0)) unset($_GET['book_id']);
    }

    // ---------- کتاب انتخاب‌شده ----------
    $bookId = (int)($_POST['book_id'] ?? $_GET['book_id'] ?? 0);
    $book = null;
    if ($bookId) {
        $st = $pdo->prepare("SELECT b.*, g.name AS group_name FROM leitner_books b JOIN leitner_groups g ON g.id=b.group_id WHERE b.id=?");
        $st->execute([$bookId]); $book = $st->fetch() ?: null;
    }

    if ($book && $A === 'upload') {
        $f = $_FILES['words_file'] ?? null;
        if (!$f || $f['error'] !== UPLOAD_ERR_OK) $errors[] = 'فایل آپلود نشد.';
        elseif ($f['size'] > 5 * 1024 * 1024) $errors[] = 'حجم فایل بیش از ۵ مگابایت است.';
        else {
            $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
            try {
                if ($ext === 'xlsx') $rows = leitner_read_xlsx($f['tmp_name']);
                elseif (in_array($ext, ['csv', 'txt'], true)) $rows = leitner_read_csv($f['tmp_name']);
                else throw new RuntimeException('فقط فایل .xlsx یا .csv مجاز است.');
                $parsed = leitner_rows_to_words($rows);
                if (!$parsed['words']) throw new RuntimeException('هیچ کلمه‌ی معتبری در فایل پیدا نشد (ستون «کلمه» و «معنی» الزامی است).');
                $res = leitner_sync_book($pdo, (int)$book['id'], $parsed['words']);
                $flash = "جعبه‌ی لایتنر «{$book['title']}» ساخته شد: {$res['added']} کلمه‌ی جدید، {$res['updated']} به‌روزرسانی، {$res['removed']} حذف"
                       . ($parsed['skipped'] ? "، {$parsed['skipped']} ردیف ناقص/تکراری نادیده گرفته شد" : '') . '.';
            } catch (Throwable $e) {
                $errors[] = $e instanceof RuntimeException ? $e->getMessage() : 'خواندن فایل ناموفق بود.';
            }
        }
    }
    if ($book && $A === 'clear') {
        $pdo->prepare("DELETE FROM leitner_progress WHERE book_id=?")->execute([$book['id']]);
        $pdo->prepare("DELETE FROM leitner_state WHERE book_id=?")->execute([$book['id']]);
        $pdo->prepare("DELETE FROM leitner_words WHERE book_id=?")->execute([$book['id']]);
        $flash = 'همه‌ی کلمه‌های این کتاب حذف شد.';
    }
    if ($book && $A === 'save_word') {
        $wid = (int)($_POST['id'] ?? 0);
        $w = $trim('word', 190); $m = $trim('meaning', 500);
        if ($w === '' || $m === '') $errors[] = 'کلمه و معنی الزامی است.';
        else {
            $vals = [$trim('phonetic', 190) ?: null, $m, $trim('sentence', 500) ?: null, $trim('sentence_fa', 500) ?: null, $trim('lesson', 100) ?: null];
            $dup = $pdo->prepare("SELECT id FROM leitner_words WHERE book_id=? AND word=? AND id<>?");
            $dup->execute([$book['id'], $w, $wid]);
            if ($dup->fetchColumn()) $errors[] = 'این کلمه قبلاً در این کتاب وجود دارد.';
            elseif ($wid) {
                $pdo->prepare("UPDATE leitner_words SET word=?, phonetic=?, meaning=?, sentence=?, sentence_fa=?, lesson=? WHERE id=? AND book_id=?")
                    ->execute([$w, ...$vals, $wid, $book['id']]);
                $savedId = $wid;
                $flash = 'کلمه ذخیره شد.';
            } else {
                $pdo->prepare("INSERT INTO leitner_words (book_id, word, phonetic, meaning, sentence, sentence_fa, lesson, sort_order)
                               VALUES (?,?,?,?,?,?,?, (SELECT COALESCE(MAX(x.s),0)+1 FROM (SELECT sort_order s FROM leitner_words WHERE book_id=" . (int)$book['id'] . ") x))")
                    ->execute([$book['id'], $w, ...$vals]);
                $savedId = (int)$pdo->lastInsertId();
                $flash = 'کلمه اضافه شد.';
            }
            // مترادف / متضاد / تعریف (ستون‌ها با migration 11 ساخته می‌شوند)
            if (!empty($savedId) && leitner_has_extras($pdo)) {
                $pdo->prepare("UPDATE leitner_words SET synonym=?, antonym=?, definition=? WHERE id=? AND book_id=?")
                    ->execute([$trim('synonym', 500) ?: null, $trim('antonym', 500) ?: null, $trim('definition', 2000) ?: null, $savedId, $book['id']]);
            }
        }
    }
    if ($book && $A === 'delete_word') {
        $wid = (int)($_POST['id'] ?? 0);
        $pdo->prepare("DELETE FROM leitner_progress WHERE word_id=?")->execute([$wid]);
        $pdo->prepare("DELETE FROM leitner_words WHERE id=? AND book_id=?")->execute([$wid, $book['id']]);
        $flash = 'کلمه حذف شد.';
    }

    // ---------- داده‌های نمایش ----------
    $groups = $pdo->query("SELECT * FROM leitner_groups ORDER BY sort_order, id")->fetchAll();
    $booksByGroup = [];
    foreach ($pdo->query("SELECT b.*, (SELECT COUNT(*) FROM leitner_words w WHERE w.book_id=b.id) AS word_count FROM leitner_books b ORDER BY b.sort_order, b.title")->fetchAll() as $b) {
        $booksByGroup[(int)$b['group_id']][] = $b;
    }
    $words = []; $lessons = []; $filterLesson = null; $editWord = null; $wordCount = 0;
    if ($book) {
        $lessons = leitner_lessons($pdo, (int)$book['id']);
        $filterLesson = isset($_GET['lesson']) && $_GET['lesson'] !== '' ? (string)$_GET['lesson'] : null;
        $sql = "SELECT * FROM leitner_words WHERE book_id=?" . ($filterLesson !== null ? " AND lesson=?" : '') . " ORDER BY sort_order, id LIMIT 400";
        $st = $pdo->prepare($sql); $st->execute($filterLesson !== null ? [$book['id'], $filterLesson] : [$book['id']]);
        $words = $st->fetchAll();
        $st = $pdo->prepare("SELECT COUNT(*) FROM leitner_words WHERE book_id=?"); $st->execute([$book['id']]); $wordCount = (int)$st->fetchColumn();
        if (isset($_GET['edit_word'])) {
            $st = $pdo->prepare("SELECT * FROM leitner_words WHERE id=? AND book_id=?"); $st->execute([(int)$_GET['edit_word'], $book['id']]);
            $editWord = $st->fetch() ?: null;
        }
    }
    $teachers = []; $selectedTeacher = 0;
    if ($role === 'admin') {
        $teachers = $pdo->query("SELECT t.id, u.full_name FROM teachers t JOIN users u ON u.id=t.user_id WHERE u.is_active=1 ORDER BY u.full_name")->fetchAll();
        try { $selectedTeacher = (int)$pdo->query("SELECT leitner_teacher_id FROM app_settings ORDER BY id DESC LIMIT 1")->fetchColumn(); } catch (Throwable $e) {}
    }
    $smallBtn = 'text-[11px] px-2.5 py-1.5 rounded-lg';
    $self = $role === 'admin' ? 'leitner.php' : 'leitner.php';

    ui_page_start('جعبه لایتنر', 'dashboard.php', '../', $role === 'admin');
    ui_flash($flash, $errors);
    ?>
    <div class="px-5 py-5 space-y-6 leitner-page leitner-manage">

    <?php if ($role === 'admin'): ?>
    <form method="POST" class="bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-2xl p-4 space-y-2">
        <input type="hidden" name="action" value="set_teacher">
        <label class="block text-xs font-medium text-zinc-600 dark:text-zinc-300">معلمِ دارای دسترسی به جعبه لایتنر</label>
        <select name="teacher_id" class="<?= UI_INPUT ?>">
            <option value="0">— هیچ معلمی (فقط مدیر) —</option>
            <?php foreach ($teachers as $t): ?>
            <option value="<?= (int)$t['id'] ?>" <?= $selectedTeacher === (int)$t['id'] ? 'selected' : '' ?>><?= e($t['full_name']) ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="<?= UI_BTN ?>">ذخیره</button>
    </form>
    <?php endif; ?>

    <!-- ===================== گروه‌ها و کتاب‌ها ===================== -->
    <section class="space-y-3">
        <h2 class="text-sm font-medium text-zinc-900 dark:text-white">گروه‌ها و کتاب‌ها</h2>
        <form method="POST" class="flex gap-2">
            <input type="hidden" name="action" value="save_group">
            <input type="text" name="name" required maxlength="120" dir="auto" placeholder="گروه جدید (مثلاً Elementary)" class="<?= UI_INPUT ?>">
            <button type="submit" class="shrink-0 bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl px-4 text-xs font-medium">افزودن گروه</button>
        </form>

        <?php foreach ($groups as $g):
            $gBooks = $booksByGroup[(int)$g['id']] ?? [];
            $open = $book && (int)$book['group_id'] === (int)$g['id'] || (count($groups) === 1); ?>
        <details class="leitner-manage-group bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-2xl" <?= $open ? 'open' : '' ?>>
            <summary class="px-4 py-3 cursor-pointer flex items-center justify-between">
                <span class="text-sm font-medium text-zinc-900 dark:text-white" dir="auto"><?= e($g['name']) ?></span>
                <span class="text-[10px] text-zinc-400"><?= count($gBooks) ?> کتاب</span>
            </summary>
            <div class="px-4 pb-4 space-y-3 border-t border-zinc-100 dark:border-zinc-700 pt-3">
                <form method="POST" class="flex gap-2">
                    <input type="hidden" name="action" value="save_group"><input type="hidden" name="id" value="<?= (int)$g['id'] ?>">
                    <input type="text" name="name" value="<?= e($g['name']) ?>" required maxlength="120" dir="auto" class="<?= UI_INPUT ?>">
                    <button type="submit" class="shrink-0 <?= $smallBtn ?> bg-zinc-100 dark:bg-zinc-700 text-zinc-700 dark:text-zinc-200">ذخیره نام</button>
                </form>

                <?php foreach ($gBooks as $b): ?>
                <div class="leitner-manage-book flex items-center gap-2 bg-zinc-50 dark:bg-zinc-900/40 rounded-xl px-3 py-2 <?= $book && (int)$book['id'] === (int)$b['id'] ? 'ring-2 ring-orange-400' : '' ?>">
                    <a href="?book_id=<?= (int)$b['id'] ?>" class="flex-1 min-w-0">
                        <p class="text-sm text-zinc-900 dark:text-white truncate" dir="auto"><?= e($b['title']) ?></p>
                        <p class="text-[10px] text-zinc-400"><?= (int)$b['word_count'] ?> کلمه — مدیریت کلمه‌ها ←</p>
                    </a>
                    <form method="POST" onsubmit="var t=prompt('نام جدید کتاب:', this.dataset.t); if(t===null||!t.trim()) return false; this.title.value=t; return true;" data-t="<?= e($b['title']) ?>">
                        <input type="hidden" name="action" value="save_book"><input type="hidden" name="id" value="<?= (int)$b['id'] ?>">
                        <input type="hidden" name="group_id" value="<?= (int)$g['id'] ?>"><input type="hidden" name="title" value="">
                        <button type="submit" class="<?= $smallBtn ?> text-blue-500">ویرایش</button>
                    </form>
                    <form method="POST" onsubmit="return confirm('کتاب «<?= e($b['title']) ?>» با همه‌ی کلمه‌ها و پیشرفت دانش‌آموزان حذف شود؟')">
                        <input type="hidden" name="action" value="delete_book"><input type="hidden" name="id" value="<?= (int)$b['id'] ?>">
                        <button type="submit" class="<?= $smallBtn ?> text-red-500">حذف</button>
                    </form>
                </div>
                <?php endforeach; ?>

                <form method="POST" class="flex gap-2">
                    <input type="hidden" name="action" value="save_book"><input type="hidden" name="group_id" value="<?= (int)$g['id'] ?>">
                    <input type="text" name="title" required maxlength="150" dir="auto" placeholder="کتاب جدید در این گروه (مثلاً Family 2)" class="<?= UI_INPUT ?>">
                    <button type="submit" class="shrink-0 <?= $smallBtn ?> bg-orange-500 text-white">افزودن کتاب</button>
                </form>

                <form method="POST" onsubmit="return confirm('گروه «<?= e($g['name']) ?>» با همه‌ی کتاب‌ها و کلمه‌هایش حذف شود؟')">
                    <input type="hidden" name="action" value="delete_group"><input type="hidden" name="id" value="<?= (int)$g['id'] ?>">
                    <button type="submit" class="text-[11px] text-red-500">حذف این گروه</button>
                </form>
            </div>
        </details>
        <?php endforeach; ?>
        <?php if (!$groups): ?><p class="text-xs text-zinc-400 text-center py-4">هنوز گروهی نساخته‌اید؛ از بالا یک گروه اضافه کنید.</p><?php endif; ?>
    </section>

    <?php if ($book): ?>
    <!-- ===================== کلمه‌های کتاب انتخاب‌شده ===================== -->
    <section class="space-y-4">
        <h2 class="text-sm font-medium text-zinc-900 dark:text-white" dir="auto">کلمه‌های «<?= e($book['title']) ?>» <span class="text-[11px] text-zinc-400">— گروه <?= e($book['group_name']) ?></span></h2>

        <div class="leitner-upload-panel bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-2xl p-4 space-y-3">
            <p class="text-[11px] text-zinc-500 dark:text-zinc-400 leading-6">
                فایل اکسل با ستون‌های <b>کلمه، فونتیک، معنی، جمله، معنی جمله، درس، مترادف، متضاد، تعریف</b> (با سطر سرستون؛ ستون‌های مترادف/متضاد/تعریف اختیاری هستند و برای کلمه‌ی خالی آیکونش نمایش داده نمی‌شود).
                ستون «درس» مشخص می‌کند هر کلمه مربوط به کدام درس کتاب است. با آپلود، کلمه‌های این کتاب با فایل جایگزین (همگام) می‌شود:
                کلمه‌های تکراری به‌روز، جدیدها اضافه و کلمه‌هایی که در فایل نیستند حذف می‌شوند.
            </p>
            <a href="../assets/leitner_template.xlsx" download class="leitner-template-link inline-block text-xs text-blue-500 underline">دانلود نمونه‌ی فایل اکسل</a>
            <form method="POST" enctype="multipart/form-data" class="space-y-2"
                  onsubmit="return <?= $wordCount > 0 ? "confirm('کلمه‌های فعلی این کتاب با فایل جدید جایگزین می‌شود. ادامه می‌دهید؟')" : 'true' ?>;">
                <input type="hidden" name="action" value="upload"><input type="hidden" name="book_id" value="<?= (int)$book['id'] ?>">
                <input type="file" name="words_file" accept=".xlsx,.csv" required class="block w-full text-xs text-zinc-600 dark:text-zinc-300">
                <button type="submit" class="<?= UI_BTN ?>">آپلود و ساخت جعبه لایتنر</button>
            </form>
        </div>

        <form method="POST" class="leitner-word-form bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-2xl p-4 space-y-2" id="wordForm">
            <h3 class="text-xs font-medium text-zinc-700 dark:text-zinc-200"><?= $editWord ? 'ویرایش کلمه' : 'افزودن تک‌کلمه' ?></h3>
            <input type="hidden" name="action" value="save_word"><input type="hidden" name="book_id" value="<?= (int)$book['id'] ?>">
            <input type="hidden" name="id" value="<?= $editWord ? (int)$editWord['id'] : 0 ?>">
            <div class="grid grid-cols-2 gap-2">
                <input type="text" name="word" required placeholder="کلمه" dir="ltr" value="<?= e($editWord['word'] ?? '') ?>" class="<?= UI_INPUT ?>">
                <input type="text" name="phonetic" placeholder="فونتیک" dir="ltr" value="<?= e($editWord['phonetic'] ?? '') ?>" class="<?= UI_INPUT ?>">
            </div>
            <input type="text" name="meaning" required placeholder="معنی" dir="auto" value="<?= e($editWord['meaning'] ?? '') ?>" class="<?= UI_INPUT ?>">
            <input type="text" name="sentence" placeholder="جمله‌ی مثال (انگلیسی)" dir="ltr" value="<?= e($editWord['sentence'] ?? '') ?>" class="<?= UI_INPUT ?>">
            <input type="text" name="sentence_fa" placeholder="معنی فارسی جمله" dir="auto" value="<?= e($editWord['sentence_fa'] ?? '') ?>" class="<?= UI_INPUT ?>">
            <input type="text" name="lesson" list="lessonList" placeholder="درس (مثلاً Lesson 3 یا ۳)" dir="auto" value="<?= e($editWord['lesson'] ?? '') ?>" class="<?= UI_INPUT ?>">
            <input type="text" name="synonym" placeholder="مترادف — Synonym (اختیاری؛ فقط اگر پر شود آیکونش نمایش داده می‌شود)" dir="ltr" value="<?= e($editWord['synonym'] ?? '') ?>" class="<?= UI_INPUT ?>">
            <input type="text" name="antonym" placeholder="متضاد — Antonym (اختیاری)" dir="ltr" value="<?= e($editWord['antonym'] ?? '') ?>" class="<?= UI_INPUT ?>">
            <textarea name="definition" rows="2" placeholder="تعریف — Definition (اختیاری)" dir="ltr" maxlength="2000" class="<?= UI_INPUT ?>"><?= e($editWord['definition'] ?? '') ?></textarea>
            <datalist id="lessonList"><?php foreach ($lessons as $l): ?><option value="<?= e($l['lesson']) ?>"><?php endforeach; ?></datalist>
            <div class="flex gap-2">
                <button type="submit" class="flex-1 bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-2.5 text-sm font-medium">ذخیره‌ی کلمه</button>
                <?php if ($editWord): ?><a href="?book_id=<?= (int)$book['id'] ?>" class="px-4 py-2.5 text-xs text-zinc-500 border border-zinc-300 dark:border-zinc-600 rounded-xl">انصراف</a><?php endif; ?>
            </div>
        </form>

        <div class="space-y-2">
            <div class="flex items-center justify-between">
                <h3 class="text-xs font-medium text-zinc-500 dark:text-zinc-400">کلمه‌ها (<?= $wordCount ?>)</h3>
                <?php if ($wordCount > 0): ?>
                <form method="POST" onsubmit="return confirm('همه‌ی کلمه‌ها و پیشرفت دانش‌آموزان در این کتاب حذف شود؟')">
                    <input type="hidden" name="action" value="clear"><input type="hidden" name="book_id" value="<?= (int)$book['id'] ?>">
                    <button type="submit" class="text-[11px] text-red-500">حذف همه‌ی کلمه‌ها</button>
                </form>
                <?php endif; ?>
            </div>
            <?php if ($lessons): ?>
            <div class="flex gap-1.5 overflow-x-auto pb-1">
                <a href="?book_id=<?= (int)$book['id'] ?>" class="shrink-0 text-[11px] px-3 py-1.5 rounded-full <?= $filterLesson === null ? 'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900' : 'bg-zinc-100 dark:bg-zinc-800 text-zinc-600 dark:text-zinc-300' ?>">همه</a>
                <?php foreach ($lessons as $l): ?>
                <a href="?book_id=<?= (int)$book['id'] ?>&lesson=<?= urlencode($l['lesson']) ?>" dir="auto" class="shrink-0 text-[11px] px-3 py-1.5 rounded-full <?= $filterLesson === $l['lesson'] ? 'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900' : 'bg-zinc-100 dark:bg-zinc-800 text-zinc-600 dark:text-zinc-300' ?>"><?= e($l['lesson']) ?> (<?= (int)$l['c'] ?>)</a>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <?php foreach ($words as $w): ?>
            <div class="leitner-word-entry bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5">
                <div class="flex items-baseline justify-between gap-2">
                    <span class="text-sm font-medium text-zinc-900 dark:text-white" dir="ltr"><?= e($w['word']) ?></span>
                    <span class="flex items-center gap-2">
                        <?php if (!empty($w['lesson'])): ?><span class="text-[10px] bg-orange-50 dark:bg-orange-900/20 text-orange-600 dark:text-orange-400 px-2 py-0.5 rounded-full" dir="auto"><?= e($w['lesson']) ?></span><?php endif; ?>
                        <span class="text-[11px] text-zinc-400" dir="ltr"><?= e($w['phonetic'] ?? '') ?></span>
                    </span>
                </div>
                <p class="text-xs text-zinc-600 dark:text-zinc-300"><?= e($w['meaning']) ?></p>
                <?php if (!empty($w['sentence'])): ?><p class="text-[11px] text-zinc-400 mt-0.5" dir="ltr"><?= e($w['sentence']) ?></p><?php endif; ?>
                <?php if (!empty($w['sentence_fa'])): ?><p class="text-[11px] text-zinc-400"><?= e($w['sentence_fa']) ?></p><?php endif; ?>
                <?php if (!empty($w['synonym'])): ?><p class="text-[11px] text-emerald-600" dir="ltr">≈ <?= e($w['synonym']) ?></p><?php endif; ?>
                <?php if (!empty($w['antonym'])): ?><p class="text-[11px] text-rose-500" dir="ltr">≠ <?= e($w['antonym']) ?></p><?php endif; ?>
                <?php if (!empty($w['definition'])): ?><p class="text-[11px] text-sky-600" dir="ltr">“<?= e($w['definition']) ?>”</p><?php endif; ?>
                <div class="flex items-center gap-3 mt-1.5">
                    <a href="?book_id=<?= (int)$book['id'] ?>&edit_word=<?= (int)$w['id'] ?>#wordForm" class="text-[11px] text-blue-500">ویرایش</a>
                    <form method="POST" onsubmit="return confirm('این کلمه حذف شود؟')">
                        <input type="hidden" name="action" value="delete_word"><input type="hidden" name="book_id" value="<?= (int)$book['id'] ?>"><input type="hidden" name="id" value="<?= (int)$w['id'] ?>">
                        <button type="submit" class="text-[11px] text-red-500">حذف</button>
                    </form>
                </div>
            </div>
            <?php endforeach; ?>
            <?php if (!$words): ?><p class="text-xs text-zinc-400 text-center py-6">کلمه‌ای برای نمایش نیست.</p><?php endif; ?>
        </div>
    </section>
    <?php endif; ?>
    </div>
    <?php
    ui_page_end();
}
