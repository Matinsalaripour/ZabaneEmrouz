<?php
// parent/quiz.php — آزمون چهارگزینه‌ای برای تمرین: گروه ← کتاب ← درس (یا محدوده‌ی صفحه) ← آزمون
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/quiz.php';
require_role(['parent']);

$user = current_user();
if (is_shared_student_user()) {
    $children = [['id' => 0, 'full_name' => 'دانش‌آموز مهمان']];
} else {
    $st = $pdo->prepare("SELECT s.id, s.full_name FROM student_parent sp JOIN students s ON s.id = sp.student_id
                         WHERE sp.parent_user_id = ? AND s.is_active = 1 ORDER BY s.full_name");
    $st->execute([$user['id']]);
    $children = $st->fetchAll();
    if (!$children) redirect('parent/dashboard.php');
}
$child = $children[0];
foreach ($children as $c) if ((int)$c['id'] === (int)($_GET['child_id'] ?? $_POST['child_id'] ?? 0)) $child = $c;
$studentId = (int)$child['id'];
$ready = quiz_ready($pdo) && leitner_ready($pdo);

// ------------------------- API (JSON) -------------------------
if (isset($_GET['api'])) {
    header('Content-Type: application/json; charset=utf-8');
    $isJson = stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') === 0;
    if (!$ready || $_SERVER['REQUEST_METHOD'] !== 'POST' || !$isJson) { http_response_code(400); echo '{"error":"bad_request"}'; exit; }
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    if ($_GET['api'] === 'start') {
        $bookId = (int)($in['book_id'] ?? 0);
        if (is_shared_student_user() && !shared_student_is_school_book($pdo, $bookId)) {
            http_response_code(404); echo json_encode(['error' => 'no_book']); exit;
        }
        $lesson = isset($in['lesson']) && $in['lesson'] !== '' ? (string)$in['lesson'] : null;
        $pf = (int)($in['page_from'] ?? 0) ?: null; $pt = (int)($in['page_to'] ?? 0) ?: null;
        if (is_shared_student_user()) {
            $sql = "SELECT id, lesson, page, question, opt1, opt2, opt3, opt4, correct, explanation
                    FROM quiz_questions WHERE book_id = ?";
            $args = [$bookId];
            if ($lesson !== null) { $sql .= " AND lesson = ?"; $args[] = $lesson; }
            if ($pf) { $sql .= " AND page >= ?"; $args[] = $pf; }
            if ($pt) { $sql .= " AND page <= ?"; $args[] = $pt; }
            $sql .= " ORDER BY RAND() LIMIT " . QUIZ_QUESTIONS_PER_ATTEMPT;
            $st = $pdo->prepare($sql);
            $st->execute($args);
            $rows = $st->fetchAll();
            $r = null;
            if ($rows) {
                $attemptId = bin2hex(random_bytes(12));
                $answers = [];
                $questions = [];
                foreach ($rows as $row) {
                    $questionId = (int)$row['id'];
                    $answers[(string)$questionId] = [
                        'correct' => (int)$row['correct'],
                        'explanation' => $row['explanation'],
                    ];
                    $questions[] = [
                        'id' => $questionId,
                        'lesson' => $row['lesson'],
                        'page' => $row['page'] ? (int)$row['page'] : null,
                        'question' => $row['question'],
                        'options' => [$row['opt1'], $row['opt2'], $row['opt3'], $row['opt4']],
                    ];
                }
                $_SESSION['shared_student_quiz_attempts'] = [
                    $attemptId => ['answers' => $answers, 'submitted' => [], 'score' => 0],
                ];
                $r = ['attempt_id' => $attemptId, 'questions' => $questions];
            }
        } else {
            $r = quiz_start($pdo, (int)$user['id'], $studentId, $bookId, $lesson, $pf, $pt);
        }
        echo json_encode($r ?: ['error' => 'no_questions'], JSON_UNESCAPED_UNICODE); exit;
    }
    if ($_GET['api'] === 'answer') {
        if (is_shared_student_user()) {
            $attemptId = is_string($in['attempt_id'] ?? null) ? $in['attempt_id'] : '';
            $questionId = (int)($in['question_id'] ?? 0);
            $choice = (int)($in['choice'] ?? 0);
            $attempts = $_SESSION['shared_student_quiz_attempts'] ?? [];
            $attempt = $attempts[$attemptId] ?? null;
            $questionKey = (string)$questionId;
            $question = is_array($attempt) ? ($attempt['answers'][$questionKey] ?? null) : null;
            $r = null;
            if ($question && $choice >= 1 && $choice <= 4 && !isset($attempt['submitted'][$questionKey])) {
                $right = (int)$question['correct'] === $choice;
                $attempt['submitted'][$questionKey] = $choice;
                $attempt['score'] += $right ? 1 : 0;
                $done = count($attempt['submitted']) >= count($attempt['answers']);
                $attempts[$attemptId] = $attempt;
                $_SESSION['shared_student_quiz_attempts'] = $attempts;
                $r = [
                    'is_right' => $right,
                    'correct_choice' => (int)$question['correct'],
                    'explanation' => $question['explanation'],
                    'done' => $done,
                    'score' => $attempt['score'],
                    'total' => count($attempt['answers']),
                ];
            }
        } else {
            $r = quiz_answer($pdo, (int)$user['id'], (int)($in['attempt_id'] ?? 0), (int)($in['question_id'] ?? 0), (int)($in['choice'] ?? 0));
        }
        if (!$r) { http_response_code(400); echo '{"error":"bad_answer"}'; exit; }
        echo json_encode($r, JSON_UNESCAPED_UNICODE); exit;
    }
    http_response_code(400); echo '{"error":"bad_request"}'; exit;
}

$groups = $books = $lessons = $history = []; $group = $book = null;
$childQ = count($children) > 1 ? '&child_id=' . $studentId : '';
if ($ready) {
    if (!empty($_GET['book_id'])) {
        $st = $pdo->prepare("SELECT b.*, g.name AS group_name FROM leitner_books b JOIN leitner_groups g ON g.id=b.group_id
                             WHERE b.id=? AND EXISTS (SELECT 1 FROM quiz_questions q WHERE q.book_id=b.id)"
                             . (is_shared_student_user() ? " AND LOWER(g.name) LIKE '%مدرسه%'" : ""));
        $st->execute([(int)$_GET['book_id']]); $book = $st->fetch() ?: null;
        if ($book) {
            $lessons = quiz_lessons($pdo, (int)$book['id']);
            $st = $pdo->prepare("SELECT COUNT(*) FROM quiz_questions WHERE book_id=?"); $st->execute([$book['id']]); $book['qcount'] = (int)$st->fetchColumn();
            if (!is_shared_student_user()) {
                $st = $pdo->prepare("SELECT lesson, correct, total, finished_at FROM quiz_attempts WHERE student_id=? AND book_id=? AND finished_at IS NOT NULL ORDER BY finished_at DESC LIMIT 5");
                $st->execute([$studentId, $book['id']]); $history = $st->fetchAll();
            }
        }
    } elseif (isset($_GET['group'])) {
        $st = $pdo->prepare("SELECT * FROM leitner_groups WHERE id=?"
                            . (is_shared_student_user() ? " AND LOWER(name) LIKE '%مدرسه%'" : ""));
        $st->execute([(int)$_GET['group']]); $group = $st->fetch() ?: null;
        if ($group) {
            $st = $pdo->prepare("SELECT b.id, b.title, COUNT(q.id) qc FROM leitner_books b JOIN quiz_questions q ON q.book_id=b.id WHERE b.group_id=? GROUP BY b.id, b.title ORDER BY b.sort_order, b.title");
            $st->execute([$group['id']]); $books = $st->fetchAll();
        }
    }
    if (!$book && !$group) {
        $groups = $pdo->query("SELECT g.id, g.name, COUNT(DISTINCT b.id) bc, COUNT(q.id) qc FROM leitner_groups g JOIN leitner_books b ON b.group_id=g.id
                               JOIN quiz_questions q ON q.book_id=b.id "
                               . (is_shared_student_user() ? "WHERE LOWER(g.name) LIKE '%مدرسه%' " : "")
                               . "GROUP BY g.id, g.name ORDER BY g.sort_order, g.id")->fetchAll();
    }
}
$back = $book ? 'quiz.php?group=' . (int)$book['group_id'] . $childQ : ($group ? 'quiz.php' . ($childQ ? '?' . ltrim($childQ, '&') : '') : 'dashboard.php');

require_once __DIR__ . '/../includes/ui.php';
ui_page_start('آزمون تستی', $back, '../');
?>
<div class="px-5 py-5">
<?php if (!$ready): ?>
    <p class="text-sm text-zinc-400 text-center py-10">آزمون تستی هنوز فعال نشده است.</p>

<?php elseif ($book): ?>
    <!-- ===== انتخاب درس و شروع ===== -->
    <div id="setup">
        <h2 class="text-sm font-medium text-zinc-900 dark:text-white mb-1" dir="auto"><?= e($book['title']) ?></h2>
        <p class="text-xs text-zinc-500 dark:text-zinc-400 mb-4">درس را انتخاب کنید یا برای همه‌ی درس‌ها آزمون بدهید. هر نوبت <?= ui_fa_digits((string)QUIZ_QUESTIONS_PER_ATTEMPT) ?> سؤال دارد.</p>
        <div class="space-y-2">
            <button type="button" onclick="startQuiz(null)" class="w-full flex items-center justify-between bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-2xl px-5 py-3.5 text-sm font-medium">
                <span>همه‌ی درس‌ها</span><span class="text-[11px] opacity-70"><?= ui_fa_digits((string)$book['qcount']) ?> سؤال</span></button>
            <?php foreach ($lessons as $l): ?>
            <button type="button" onclick='startQuiz(<?= json_encode($l['lesson'], JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'
                class="w-full flex items-center justify-between bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-2xl px-5 py-3.5 text-sm text-zinc-900 dark:text-white active:scale-[.98]">
                <span dir="auto"><?= e($l['lesson']) ?></span>
                <span class="text-[11px] text-zinc-400"><?= $l['p1'] ? 'صفحه ' . ui_fa_digits((string)(int)$l['p1']) . ($l['p2'] != $l['p1'] ? '–' . ui_fa_digits((string)(int)$l['p2']) : '') . ' · ' : '' ?><?= ui_fa_digits((string)(int)$l['c']) ?> سؤال</span>
            </button>
            <?php endforeach; ?>
        </div>
        <div class="mt-4 bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-2xl p-4">
            <p class="text-xs font-medium text-zinc-700 dark:text-zinc-200 mb-2">یا بر اساس محدوده‌ی صفحه‌ی کتاب</p>
            <div class="flex items-center gap-2">
                <input id="pf" type="number" min="1" placeholder="از صفحه" class="<?= UI_INPUT ?>"><input id="pt" type="number" min="1" placeholder="تا صفحه" class="<?= UI_INPUT ?>">
                <button type="button" onclick="startQuiz(null, true)" class="shrink-0 bg-blue-500 text-white rounded-xl px-4 py-2.5 text-xs font-medium">شروع</button>
            </div>
        </div>
        <?php if ($history): ?>
        <div class="mt-5"><p class="text-[11px] text-zinc-400 mb-1.5">آخرین نتیجه‌ها</p>
            <?php foreach ($history as $h): ?><div class="flex items-center justify-between text-xs py-1.5 border-b border-zinc-100 dark:border-zinc-800 text-zinc-600 dark:text-zinc-300">
                <span dir="auto"><?= e($h['lesson'] ?: 'همه‌ی درس‌ها') ?> · <?= e(ui_fa_digits(gregorianToJalali(date('Y-m-d', strtotime($h['finished_at']))))) ?></span>
                <b><?= ui_fa_digits((string)(int)$h['correct']) ?> از <?= ui_fa_digits((string)(int)$h['total']) ?></b></div><?php endforeach; ?></div>
        <?php endif; ?>
    </div>

    <!-- ===== خود آزمون ===== -->
    <div id="quiz" class="hidden">
        <div class="flex items-center justify-between mb-2"><span id="qProgress" class="text-xs text-zinc-500"></span><span id="qMeta" class="text-[11px] text-sky-600"></span></div>
        <div class="h-1.5 bg-zinc-200 dark:bg-zinc-700 rounded-full overflow-hidden mb-4"><div id="qBar" class="h-full bg-blue-500 transition-all" style="width:0%"></div></div>
        <p id="qText" dir="auto" class="text-base font-medium text-zinc-900 dark:text-white leading-8 mb-4"></p>
        <div id="qOpts" class="space-y-2"></div>
        <p id="qExplain" class="hidden mt-3 text-xs text-zinc-600 dark:text-zinc-300 bg-zinc-50 dark:bg-zinc-800 rounded-xl px-4 py-3 leading-6" dir="auto"></p>
        <button id="qNext" type="button" onclick="nextQ()" class="hidden mt-4 w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-3 text-sm font-medium">سؤال بعدی</button>
    </div>
    <div id="result" class="hidden text-center py-10">
        <div class="text-5xl mb-3" id="rEmoji">🎯</div>
        <p class="text-base font-bold text-zinc-900 dark:text-white" id="rText"></p>
        <div class="mt-5 flex gap-2 justify-center">
            <button type="button" onclick="location.reload()" class="bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl px-6 py-2.5 text-sm">آزمون دیگر</button>
        </div>
    </div>
    <script>
    const BOOK = <?= (int)$book['id'] ?>, CHILD = <?= $studentId ?>;
    const $ = id => document.getElementById(id);
    let attempt = null, qs = [], idx = 0, locked = false, score = 0;
    async function post(kind, body) {
        const r = await fetch('quiz.php?api=' + kind + '&child_id=' + CHILD, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
        return r.json();
    }
    async function startQuiz(lesson, byPage) {
        const body = { book_id: BOOK, lesson: lesson || '' };
        if (byPage) { body.page_from = $('pf').value; body.page_to = $('pt').value; if (!body.page_from && !body.page_to) { alert('محدوده‌ی صفحه را وارد کنید.'); return; } }
        const d = await post('start', body);
        if (!d.questions) { alert('سؤالی برای این انتخاب پیدا نشد.'); return; }
        attempt = d.attempt_id; qs = d.questions; idx = 0; score = 0;
        $('setup').classList.add('hidden'); $('quiz').classList.remove('hidden'); show();
    }
    function show() {
        const q = qs[idx]; locked = false;
        $('qProgress').textContent = 'سؤال ' + (idx + 1) + ' از ' + qs.length;
        $('qBar').style.width = (idx * 100 / qs.length) + '%';
        $('qMeta').textContent = [q.lesson, q.page ? 'صفحه ' + q.page : ''].filter(Boolean).join(' · ');
        $('qText').textContent = q.question;
        $('qExplain').classList.add('hidden'); $('qNext').classList.add('hidden');
        const box = $('qOpts'); box.innerHTML = '';
        q.options.forEach((o, i) => {
            const b = document.createElement('button'); b.type = 'button'; b.dir = 'auto';
            b.className = 'opt w-full text-right bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-2xl px-4 py-3 text-sm text-zinc-900 dark:text-white active:scale-[.99]';
            b.textContent = (i + 1) + ') ' + o; b.onclick = () => pick(i + 1, b);
            box.appendChild(b);
        });
    }
    async function pick(choice, btn) {
        if (locked) return; locked = true;
        const d = await post('answer', { attempt_id: attempt, question_id: qs[idx].id, choice });
        if (d.error) { locked = false; return; }
        const btns = [...document.querySelectorAll('.opt')];
        btns[d.correct_choice - 1].classList.add('!bg-green-100', '!border-green-500', '!text-green-800');
        if (!d.is_right) btn.classList.add('!bg-red-100', '!border-red-500', '!text-red-800'); else score++;
        if (d.explanation) { $('qExplain').textContent = d.explanation; $('qExplain').classList.remove('hidden'); }
        $('qNext').textContent = d.done ? 'مشاهده‌ی نتیجه' : 'سؤال بعدی'; $('qNext').classList.remove('hidden');
        if (d.done) { score = d.score; }
    }
    function nextQ() {
        idx++;
        if (idx >= qs.length) { $('quiz').classList.add('hidden'); $('result').classList.remove('hidden');
            $('rText').textContent = score + ' پاسخ درست از ' + qs.length + ' سؤال';
            $('rEmoji').textContent = score === qs.length ? '🏆' : (score >= qs.length / 2 ? '👏' : '💪'); return; }
        show();
    }
    </script>

<?php elseif ($group): ?>
    <h2 class="text-sm font-medium text-zinc-900 dark:text-white mb-1" dir="auto">گروه: <?= e($group['name']) ?></h2>
    <p class="text-xs text-zinc-500 dark:text-zinc-400 mb-4">کتاب را انتخاب کنید.</p>
    <div class="space-y-3">
        <?php foreach ($books as $b): ?>
        <a href="quiz.php?book_id=<?= (int)$b['id'] ?><?= $childQ ?>" class="flex items-center justify-between bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-2xl px-5 py-4 active:scale-[.98] transition">
            <span class="text-sm font-medium text-zinc-900 dark:text-white" dir="auto"><?= e($b['title']) ?></span>
            <span class="text-[11px] text-zinc-400"><?= ui_fa_digits((string)(int)$b['qc']) ?> سؤال</span></a>
        <?php endforeach; ?>
    </div>

<?php else: ?>
    <?php if (count($children) > 1): ?>
    <form method="GET" class="mb-4"><select name="child_id" onchange="this.form.submit()" class="<?= UI_INPUT ?>">
        <?php foreach ($children as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (int)$c['id'] === $studentId ? 'selected' : '' ?>><?= e($c['full_name']) ?></option><?php endforeach; ?></select></form>
    <?php endif; ?>
    <h2 class="text-sm font-medium text-zinc-900 dark:text-white mb-1">آزمون تستی</h2>
    <p class="text-xs text-zinc-500 dark:text-zinc-400 mb-4">گروه را انتخاب کنید، بعد کتاب و درس.</p>
    <div class="grid grid-cols-2 gap-3">
        <?php foreach ($groups as $g): ?>
        <a href="quiz.php?group=<?= (int)$g['id'] ?><?= $childQ ?>" class="bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-2xl p-4 flex flex-col items-center gap-2 active:scale-95 transition">
            <div class="w-12 h-12 rounded-xl bg-blue-500 flex items-center justify-center text-white text-xl">📝</div>
            <span class="text-sm font-medium text-zinc-900 dark:text-white text-center" dir="auto"><?= e($g['name']) ?></span>
            <span class="text-[10px] text-zinc-400"><?= ui_fa_digits((string)(int)$g['bc']) ?> کتاب · <?= ui_fa_digits((string)(int)$g['qc']) ?> سؤال</span></a>
        <?php endforeach; ?>
    </div>
    <?php if (!$groups): ?><p class="text-sm text-zinc-400 text-center py-10">هنوز آزمونی ثبت نشده است.</p><?php endif; ?>
<?php endif; ?>
</div>
<?php ui_page_end(); ?>
