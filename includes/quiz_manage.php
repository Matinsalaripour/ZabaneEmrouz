<?php
// =====================================================================
// includes/quiz_manage.php — مدیریت سؤال‌های آزمون چهارگزینه‌ای (مدیر + معلمِ انتخاب‌شده برای جعبه‌ی لایتنر)
// =====================================================================
require_once __DIR__ . '/ui.php';
require_once __DIR__ . '/quiz.php';

function quiz_manage_page(string $role): void
{
    global $pdo;
    $user = current_user();
    $flash = ''; $errors = [];

    if ($role === 'teacher' && !teacher_has_leitner_access($pdo, (int)$user['id'])) redirect('teacher/dashboard.php');
    if (!quiz_ready($pdo) || !leitner_ready($pdo)) {
        ui_page_start('آزمون تستی', 'dashboard.php', '../', $role === 'admin');
        ui_flash('', ['ابتدا migrationهای 7، 8 و 11 (پوشه‌ی sql_migrations) را روی دیتابیس اجرا کنید.']);
        ui_page_end();
        return;
    }
    $A = $_POST['action'] ?? '';
    $bookId = (int)($_POST['book_id'] ?? $_GET['book_id'] ?? 0);
    $st = $pdo->prepare("SELECT b.*, g.name AS group_name FROM leitner_books b JOIN leitner_groups g ON g.id = b.group_id WHERE b.id = ?");
    $st->execute([$bookId]); $book = $st->fetch() ?: null;

    if ($book && $A === 'upload') {
        $f = $_FILES['q_file'] ?? null;
        if (!$f || $f['error'] !== UPLOAD_ERR_OK) $errors[] = 'فایل آپلود نشد.';
        elseif ($f['size'] > 5 * 1024 * 1024) $errors[] = 'حجم فایل بیش از ۵ مگابایت است.';
        else {
            $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
            try {
                if ($ext === 'xlsx') $rows = leitner_read_xlsx($f['tmp_name']);
                elseif (in_array($ext, ['csv', 'txt'], true)) $rows = leitner_read_csv($f['tmp_name']);
                else throw new RuntimeException('فقط فایل .xlsx یا .csv مجاز است.');
                $p = quiz_rows_to_questions($rows);
                if (!$p['questions']) throw new RuntimeException('هیچ سؤال معتبری در فایل پیدا نشد. ' . implode(' ', $p['errors']));
                [$added, $updated] = quiz_import($pdo, (int)$book['id'], $p['questions'], !empty($_POST['replace_all']));
                $flash = "آزمون «{$book['title']}»: {$added} سؤال جدید، {$updated} به‌روزرسانی" . ($p['skipped'] ? "، {$p['skipped']} ردیف نامعتبر نادیده گرفته شد" : '') . '.';
                foreach ($p['errors'] as $er) $errors[] = $er;
            } catch (Throwable $e) { $errors[] = $e instanceof RuntimeException ? $e->getMessage() : 'خواندن فایل ناموفق بود.'; }
        }
    }
    if ($book && $A === 'save_q') {
        $opts = [trim($_POST['opt1'] ?? ''), trim($_POST['opt2'] ?? ''), trim($_POST['opt3'] ?? ''), trim($_POST['opt4'] ?? '')];
        $qtext = trim($_POST['question'] ?? ''); $cor = (int)($_POST['correct'] ?? 0);
        if ($qtext === '' || in_array('', $opts, true) || $cor < 1 || $cor > 4) $errors[] = 'متن سؤال، هر چهار گزینه و پاسخ صحیح الزامی است.';
        else {
            $lesson = mb_substr(trim($_POST['lesson'] ?? ''), 0, 100) ?: null; $page = (int)ui_en_digits((string)($_POST['page'] ?? '0')) ?: null;
            $expl = mb_substr(trim($_POST['explanation'] ?? ''), 0, 500) ?: null; $qid = (int)($_POST['id'] ?? 0);
            if ($qid) {
                $pdo->prepare("UPDATE quiz_questions SET lesson=?, page=?, question=?, opt1=?, opt2=?, opt3=?, opt4=?, correct=?, explanation=? WHERE id=? AND book_id=?")
                    ->execute([$lesson, $page, $qtext, ...$opts, $cor, $expl, $qid, $book['id']]);
                $flash = 'سؤال ذخیره شد.';
            } else {
                $pdo->prepare("INSERT INTO quiz_questions (book_id, lesson, page, question, opt1, opt2, opt3, opt4, correct, explanation) VALUES (?,?,?,?,?,?,?,?,?,?)")
                    ->execute([$book['id'], $lesson, $page, $qtext, ...$opts, $cor, $expl]);
                $flash = 'سؤال اضافه شد.';
            }
        }
    }
    if ($book && $A === 'delete_q') {
        $pdo->prepare("DELETE FROM quiz_questions WHERE id=? AND book_id=?")->execute([(int)($_POST['id'] ?? 0), $book['id']]);
        $flash = 'سؤال حذف شد.';
    }
    if ($book && $A === 'clear_q') {
        $pdo->prepare("DELETE FROM quiz_questions WHERE book_id=?")->execute([$book['id']]);
        $flash = 'همه‌ی سؤال‌های این کتاب حذف شد.';
    }

    $books = $pdo->query("SELECT b.id, b.title, g.name AS grp, (SELECT COUNT(*) FROM quiz_questions q WHERE q.book_id=b.id) AS qc
                          FROM leitner_books b JOIN leitner_groups g ON g.id=b.group_id ORDER BY g.sort_order, g.id, b.sort_order, b.title")->fetchAll();
    $lessons = []; $questions = []; $filter = null; $edit = null; $total = 0;
    if ($book) {
        $lessons = quiz_lessons($pdo, (int)$book['id']);
        $filter = isset($_GET['lesson']) && $_GET['lesson'] !== '' ? (string)$_GET['lesson'] : null;
        $sql = "SELECT * FROM quiz_questions WHERE book_id=?" . ($filter !== null ? " AND lesson=?" : '') . " ORDER BY lesson, page, id LIMIT 300";
        $st = $pdo->prepare($sql); $st->execute($filter !== null ? [$book['id'], $filter] : [$book['id']]); $questions = $st->fetchAll();
        $st = $pdo->prepare("SELECT COUNT(*) FROM quiz_questions WHERE book_id=?"); $st->execute([$book['id']]); $total = (int)$st->fetchColumn();
        if (isset($_GET['edit'])) { $st = $pdo->prepare("SELECT * FROM quiz_questions WHERE id=? AND book_id=?"); $st->execute([(int)$_GET['edit'], $book['id']]); $edit = $st->fetch() ?: null; }
    }

    ui_page_start('آزمون تستی (چهارگزینه‌ای)', 'dashboard.php', '../', $role === 'admin');
    ui_flash($flash, $errors);
    ?>
    <div class="px-5 py-5 space-y-5">
        <form method="GET" class="space-y-2">
            <label class="block text-xs font-medium text-zinc-600 dark:text-zinc-300">کتاب</label>
            <select name="book_id" onchange="this.form.submit()" class="<?= UI_INPUT ?>">
                <option value="">انتخاب کتاب...</option>
                <?php $lastG = null; foreach ($books as $b):
                    if ($b['grp'] !== $lastG) { if ($lastG !== null) echo '</optgroup>'; echo '<optgroup label="' . e($b['grp']) . '">'; $lastG = $b['grp']; } ?>
                <option value="<?= (int)$b['id'] ?>" <?= $book && (int)$book['id'] === (int)$b['id'] ? 'selected' : '' ?>><?= e($b['title']) ?> (<?= ui_fa_digits((string)(int)$b['qc']) ?> سؤال)</option>
                <?php endforeach; if ($lastG !== null) echo '</optgroup>'; ?>
            </select>
            <p class="text-[10px] text-zinc-400">گروه و کتاب‌ها همان‌هایی هستند که در «جعبه لایتنر» ساخته‌اید.</p>
        </form>

        <?php if ($book): ?>
        <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-2xl p-4 space-y-3">
            <h2 class="text-sm font-medium text-zinc-900 dark:text-white" dir="auto">بارگذاری سؤال‌های «<?= e($book['title']) ?>» با اکسل</h2>
            <p class="text-[11px] text-zinc-500 dark:text-zinc-400 leading-6">ستون‌ها: <b>درس، صفحه، سؤال، گزینه ۱، گزینه ۲، گزینه ۳، گزینه ۴، پاسخ صحیح (۱ تا ۴ یا A تا D)، توضیح (اختیاری)</b>. هر سؤال با درس و صفحه‌ی کتاب مشخص می‌شود تا دانش‌آموز هدفمند تمرین کند. سؤال تکراری (همان متن) به‌روزرسانی می‌شود.</p>
            <a href="../assets/quiz_template.xlsx" download class="inline-block text-xs text-blue-500 underline">دانلود نمونه‌ی فایل اکسل</a>
            <form method="POST" enctype="multipart/form-data" class="space-y-2">
                <input type="hidden" name="action" value="upload"><input type="hidden" name="book_id" value="<?= (int)$book['id'] ?>">
                <input type="file" name="q_file" accept=".xlsx,.csv" required class="block w-full text-xs text-zinc-600 dark:text-zinc-300">
                <label class="flex items-center gap-2 text-[11px] text-zinc-600 dark:text-zinc-300"><input type="checkbox" name="replace_all" value="1"> قبل از بارگذاری، همه‌ی سؤال‌های قبلی این کتاب حذف شود</label>
                <button type="submit" class="<?= UI_BTN ?>">بارگذاری سؤال‌ها</button>
            </form>
        </div>

        <form method="POST" class="bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-2xl p-4 space-y-2">
            <h3 class="text-xs font-medium text-zinc-700 dark:text-zinc-200"><?= $edit ? 'ویرایش سؤال' : 'افزودن تک‌سؤال' ?></h3>
            <input type="hidden" name="action" value="save_q"><input type="hidden" name="book_id" value="<?= (int)$book['id'] ?>"><input type="hidden" name="id" value="<?= $edit ? (int)$edit['id'] : 0 ?>">
            <div class="grid grid-cols-2 gap-2">
                <input type="text" name="lesson" list="qLessons" placeholder="درس (مثلاً Lesson 3)" dir="auto" value="<?= e($edit['lesson'] ?? '') ?>" class="<?= UI_INPUT ?>">
                <input type="number" name="page" min="1" placeholder="صفحه‌ی کتاب" value="<?= e((string)($edit['page'] ?? '')) ?>" class="<?= UI_INPUT ?>">
            </div>
            <datalist id="qLessons"><?php foreach ($lessons as $l): ?><option value="<?= e($l['lesson']) ?>"><?php endforeach; ?></datalist>
            <textarea name="question" rows="2" required placeholder="متن سؤال" dir="auto" class="<?= UI_INPUT ?>"><?= e($edit['question'] ?? '') ?></textarea>
            <?php for ($i = 1; $i <= 4; $i++): ?>
            <input type="text" name="opt<?= $i ?>" required placeholder="گزینه <?= ui_fa_digits((string)$i) ?>" dir="auto" value="<?= e($edit['opt' . $i] ?? '') ?>" class="<?= UI_INPUT ?>">
            <?php endfor; ?>
            <select name="correct" required class="<?= UI_INPUT ?>"><option value="">پاسخ صحیح...</option>
                <?php for ($i = 1; $i <= 4; $i++): ?><option value="<?= $i ?>" <?= (int)($edit['correct'] ?? 0) === $i ? 'selected' : '' ?>>گزینه <?= ui_fa_digits((string)$i) ?></option><?php endfor; ?></select>
            <input type="text" name="explanation" placeholder="توضیح پاسخ (اختیاری)" dir="auto" value="<?= e($edit['explanation'] ?? '') ?>" class="<?= UI_INPUT ?>">
            <div class="flex gap-2"><button type="submit" class="flex-1 bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-2.5 text-sm font-medium">ذخیره‌ی سؤال</button>
                <?php if ($edit): ?><a href="?book_id=<?= (int)$book['id'] ?>" class="px-4 py-2.5 text-xs text-zinc-500 border border-zinc-300 dark:border-zinc-600 rounded-xl">انصراف</a><?php endif; ?></div>
        </form>

        <div class="space-y-2">
            <div class="flex items-center justify-between">
                <h3 class="text-xs font-medium text-zinc-500 dark:text-zinc-400">سؤال‌ها (<?= ui_fa_digits((string)$total) ?>)</h3>
                <?php if ($total): ?><form method="POST" onsubmit="return confirm('همه‌ی سؤال‌های این کتاب حذف شود؟')"><input type="hidden" name="action" value="clear_q"><input type="hidden" name="book_id" value="<?= (int)$book['id'] ?>"><button class="text-[11px] text-red-500">حذف همه</button></form><?php endif; ?>
            </div>
            <?php if ($lessons): ?>
            <div class="flex gap-1.5 overflow-x-auto pb-1">
                <a href="?book_id=<?= (int)$book['id'] ?>" class="shrink-0 text-[11px] px-3 py-1.5 rounded-full <?= $filter === null ? 'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900' : 'bg-zinc-100 dark:bg-zinc-800 text-zinc-600 dark:text-zinc-300' ?>">همه</a>
                <?php foreach ($lessons as $l): ?><a href="?book_id=<?= (int)$book['id'] ?>&lesson=<?= urlencode($l['lesson']) ?>" dir="auto" class="shrink-0 text-[11px] px-3 py-1.5 rounded-full <?= $filter === $l['lesson'] ? 'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900' : 'bg-zinc-100 dark:bg-zinc-800 text-zinc-600 dark:text-zinc-300' ?>"><?= e($l['lesson']) ?> (<?= ui_fa_digits((string)(int)$l['c']) ?>)</a><?php endforeach; ?>
            </div>
            <?php endif; ?>
            <?php foreach ($questions as $q): ?>
            <div class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl p-3">
                <div class="flex items-center gap-2 mb-1.5">
                    <?php if ($q['lesson']): ?><span class="text-[10px] bg-orange-50 dark:bg-orange-900/20 text-orange-600 px-2 py-0.5 rounded-full" dir="auto"><?= e($q['lesson']) ?></span><?php endif; ?>
                    <?php if ($q['page']): ?><span class="text-[10px] bg-sky-50 dark:bg-sky-900/20 text-sky-600 px-2 py-0.5 rounded-full">صفحه <?= ui_fa_digits((string)(int)$q['page']) ?></span><?php endif; ?>
                </div>
                <p class="text-sm text-zinc-900 dark:text-white leading-6" dir="auto"><?= e($q['question']) ?></p>
                <ol class="mt-1.5 space-y-0.5 text-xs">
                    <?php for ($i = 1; $i <= 4; $i++): ?><li class="<?= (int)$q['correct'] === $i ? 'text-green-600 font-bold' : 'text-zinc-500 dark:text-zinc-400' ?>" dir="auto"><?= ui_fa_digits((string)$i) ?>) <?= e($q['opt' . $i]) ?><?= (int)$q['correct'] === $i ? ' ✓' : '' ?></li><?php endfor; ?>
                </ol>
                <div class="flex items-center gap-3 mt-2">
                    <a href="?book_id=<?= (int)$book['id'] ?>&edit=<?= (int)$q['id'] ?>" class="text-[11px] text-blue-500">ویرایش</a>
                    <form method="POST" onsubmit="return confirm('این سؤال حذف شود؟')"><input type="hidden" name="action" value="delete_q"><input type="hidden" name="book_id" value="<?= (int)$book['id'] ?>"><input type="hidden" name="id" value="<?= (int)$q['id'] ?>"><button class="text-[11px] text-red-500">حذف</button></form>
                </div>
            </div>
            <?php endforeach; ?>
            <?php if (!$questions): ?><p class="text-xs text-zinc-400 text-center py-6">سؤالی برای نمایش نیست.</p><?php endif; ?>
        </div>
        <?php endif; ?>
    </div>
    <?php
    ui_page_end();
}
