<?php
// parent/quiz.php — آزمون چهارگزینه‌ای برای تمرین: گروه ← کتاب ← درس (یا محدوده‌ی صفحه) ← آزمون
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/quiz.php';
require_once __DIR__ . '/../includes/student_avatar.php';
require_role(['parent']);

$user = current_user();
if (is_shared_student_user()) {
    $children = [['id' => 0, 'full_name' => 'دانش‌آموز مهمان']];
} else {
    $st = $pdo->prepare("SELECT s.id, s.full_name, s.avatar FROM student_parent sp JOIN students s ON s.id = sp.student_id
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
<style>
    .quiz-page {
        position: relative;
        isolation: isolate;
        min-height: calc(100vh - 88px);
        overflow: hidden;
        background:
            radial-gradient(ellipse at 100% 0, rgba(129, 140, 248, .16), transparent 34rem),
            radial-gradient(ellipse at 0 42%, rgba(45, 212, 191, .1), transparent 30rem);
    }
    .quiz-page::before,
    .quiz-page::after {
        position: absolute;
        z-index: -1;
        width: 15rem;
        height: 15rem;
        border-radius: 50%;
        content: "";
        pointer-events: none;
        filter: blur(2px);
        animation: quiz-orb-drift 12s ease-in-out infinite alternate;
    }
    .quiz-page::before { top: 20rem; left: -11rem; background: rgba(56, 189, 248, .09); }
    .quiz-page::after { top: 52rem; right: -12rem; background: rgba(167, 139, 250, .1); animation-delay: -5s; }
    .quiz-hero {
        position: relative;
        overflow: hidden;
        padding: 1.35rem;
        border: 1px solid rgba(255,255,255,.25);
        border-radius: 1.65rem;
        color: #fff;
        background: linear-gradient(132deg, #312e81 0%, #6d28d9 56%, #0284c7 100%);
        box-shadow: 0 18px 36px -20px rgba(79,70,229,.62);
        animation: quiz-rise-in .65s cubic-bezier(.2,.8,.2,1) both;
    }
    .quiz-hero::before,
    .quiz-hero::after {
        position: absolute;
        border: 1px solid rgba(255,255,255,.17);
        border-radius: 50%;
        content: "";
        pointer-events: none;
    }
    .quiz-hero::before { width: 12rem; height: 12rem; top: -7rem; left: -3rem; box-shadow: 0 0 0 1.5rem rgba(255,255,255,.035), 0 0 0 3rem rgba(255,255,255,.025); }
    .quiz-hero::after { width: 5rem; height: 5rem; bottom: -3rem; right: 30%; background: rgba(255,255,255,.06); }
    .quiz-hero-content { position: relative; z-index: 1; }
    .quiz-hero-kicker { display: inline-flex; align-items: center; gap: .4rem; margin-bottom: .65rem; color: rgba(255,255,255,.78); font-size: .68rem; }
    .quiz-hero h2 { margin: 0 0 .45rem; color: #fff !important; font-size: 1.18rem; font-weight: 900; }
    .quiz-hero p { margin: 0; color: rgba(255,255,255,.79) !important; font-size: .76rem; line-height: 1.8; }
    .quiz-hero-stats { display: flex; flex-wrap: wrap; gap: .5rem; margin-top: 1rem; }
    .quiz-hero-stats span { padding: .38rem .7rem; border: 1px solid rgba(255,255,255,.2); border-radius: 999px; color: rgba(255,255,255,.88); background: rgba(255,255,255,.1); font-size: .65rem; backdrop-filter: blur(8px); }
    .quiz-hero-stats b { color: #fff; font-weight: 800; }
    .quiz-orbit-icon { position: absolute; left: 1.35rem; bottom: 1.1rem; color: rgba(255,255,255,.62); font-size: 2rem; animation: quiz-float 3s ease-in-out infinite; }
    .quiz-step-title { margin: 0 0 .35rem; color: #18181b; font-size: .95rem; font-weight: 800; }
    .dark .quiz-step-title { color: #fafafa; }
    .quiz-step-copy { margin: 0 0 1rem; color: #71717a; font-size: .73rem; line-height: 1.8; }
    .dark .quiz-step-copy { color: #a1a1aa; }
    .quiz-cards > * { animation: quiz-rise-in .55s both; }
    .quiz-cards > *:nth-child(2) { animation-delay: .07s; }
    .quiz-cards > *:nth-child(3) { animation-delay: .14s; }
    .quiz-cards > *:nth-child(4) { animation-delay: .21s; }
    .quiz-cards > *:nth-child(5) { animation-delay: .28s; }
    .quiz-group-card,
    .quiz-book-card,
    .quiz-lesson-card {
        position: relative;
        overflow: hidden;
        transition: transform .24s ease, box-shadow .24s ease, border-color .24s ease, background-color .24s ease;
    }
    .quiz-group-card:hover,
    .quiz-book-card:hover,
    .quiz-lesson-card:hover {
        transform: translateY(-4px);
        border-color: rgba(99,102,241,.4);
        box-shadow: 0 14px 28px -19px rgba(79,70,229,.55);
    }
    .quiz-group-icon { background: linear-gradient(145deg, #6366f1, #8b5cf6 55%, #c084fc) !important; box-shadow: 0 8px 18px -8px rgba(99,102,241,.8); }
    .quiz-book-mark { display: grid; width: 2.7rem; height: 2.7rem; flex: 0 0 auto; place-items: center; border-radius: 1rem; color: #fff; background: linear-gradient(145deg, #0ea5e9, #6366f1); box-shadow: 0 8px 18px -8px rgba(14,165,233,.7); }
    .quiz-lesson-card { min-height: 3.65rem; }
    .quiz-all-choice { border: 0 !important; background: linear-gradient(115deg, #312e81, #6d28d9 55%, #2563eb) !important; box-shadow: 0 10px 24px -14px rgba(79,70,229,.8); }
    .quiz-page-range { position: relative; overflow: hidden; border-radius: 1.35rem; }
    .quiz-section-caption { display: flex; align-items: center; gap: .45rem; }
    .quiz-section-caption::before { width: .3rem; height: 1rem; border-radius: 99px; background: linear-gradient(#8b5cf6, #38bdf8); content: ""; }
    .quiz-history-row { animation: quiz-fade-in .45s both; }
    .quiz-session { animation: quiz-fade-in .4s ease both; }
    .quiz-progress-track { height: .55rem; overflow: hidden; border: 1px solid rgba(148,163,184,.12); border-radius: 999px; background: rgba(148,163,184,.2); }
    .quiz-progress-value { position: relative; overflow: hidden; border-radius: inherit; background: linear-gradient(90deg, #06b6d4, #6366f1 55%, #a855f7); box-shadow: 0 0 14px rgba(99,102,241,.42); transition: width .65s cubic-bezier(.22,1,.36,1); }
    .quiz-progress-value::after { position: absolute; inset: 0; background: linear-gradient(100deg, transparent 20%, rgba(255,255,255,.45) 50%, transparent 80%); content: ""; animation: quiz-shimmer 2.4s linear infinite; }
    .quiz-question-card { position: relative; overflow: hidden; padding: 1.15rem; border: 1px solid rgba(148,163,184,.2); border-radius: 1.5rem; background: rgba(255,255,255,.82); box-shadow: 0 14px 34px -26px rgba(30,41,59,.55); }
    .dark .quiz-question-card { border-color: rgba(63,63,70,.85); background: rgba(39,39,42,.78); }
    .quiz-question-card::before { position: absolute; top: 0; right: 0; left: 0; height: 3px; background: linear-gradient(90deg, #22d3ee, #818cf8, #c084fc); content: ""; }
    .quiz-question-enter { animation: quiz-question-in .42s cubic-bezier(.2,.8,.2,1) both; }
    .quiz-options .opt { position: relative; min-height: 3.25rem; border-radius: 1rem !important; text-align: right; transition: transform .2s ease, border-color .2s ease, background-color .2s ease, box-shadow .2s ease; }
    .quiz-options .opt:hover:not(:disabled) { transform: translateX(-3px); border-color: rgba(99,102,241,.55); box-shadow: 0 8px 18px -15px rgba(79,70,229,.8); }
    .quiz-options .opt:focus-visible,
    .quiz-next:focus-visible,
    .quiz-page-range button:focus-visible { outline: 3px solid rgba(99,102,241,.45); outline-offset: 3px; }
    .quiz-options .opt:disabled { cursor: default; }
    .quiz-options .opt.answer-right { border-color: #34d399 !important; color: #065f46 !important; background: #d1fae5 !important; animation: quiz-answer-pop .42s ease both; }
    .quiz-options .opt.answer-wrong { border-color: #fb7185 !important; color: #9f1239 !important; background: #ffe4e6 !important; animation: quiz-answer-shake .36s ease both; }
    .quiz-explanation { border: 1px solid rgba(99,102,241,.12); background: linear-gradient(120deg, rgba(224,231,255,.55), rgba(240,249,255,.7)) !important; animation: quiz-fade-in .3s ease both; }
    .dark .quiz-explanation { border-color: rgba(129,140,248,.18); background: linear-gradient(120deg, rgba(49,46,129,.25), rgba(8,47,73,.28)) !important; }
    .quiz-next { position: relative; overflow: hidden; background: linear-gradient(110deg, #312e81, #6d28d9 58%, #2563eb) !important; box-shadow: 0 10px 24px -14px rgba(79,70,229,.8); transition: transform .2s ease, box-shadow .2s ease; }
    .quiz-next:hover { transform: translateY(-2px); box-shadow: 0 14px 27px -14px rgba(79,70,229,.85); }
    .quiz-result { position: relative; overflow: hidden; margin-top: 1.5rem; padding: 2rem 1.25rem; border: 1px solid rgba(129,140,248,.2); border-radius: 1.8rem; background: radial-gradient(ellipse at 50% 0, rgba(196,181,253,.28), transparent 65%), linear-gradient(145deg, #fff, #f5f3ff 55%, #eff6ff); box-shadow: 0 20px 46px -30px rgba(79,70,229,.7); }
    .dark .quiz-result { border-color: rgba(129,140,248,.2); background: radial-gradient(ellipse at 50% 0, rgba(109,40,217,.2), transparent 65%), linear-gradient(145deg, #27272a, #1e1b4b 70%, #172554); }
    .quiz-result::before,
    .quiz-result::after { position: absolute; width: 6rem; height: 6rem; border: 1px solid rgba(129,140,248,.2); border-radius: 50%; content: ""; animation: quiz-float 4s ease-in-out infinite; }
    .quiz-result::before { top: -3rem; right: -2rem; }
    .quiz-result::after { bottom: -4rem; left: -2rem; animation-delay: -2s; }
    .quiz-result-pop { animation: quiz-result-pop .65s cubic-bezier(.16,1,.3,1) both; }
    .quiz-result-emoji { display: inline-grid; width: 5.3rem; height: 5.3rem; place-items: center; border: 1px solid rgba(255,255,255,.85); border-radius: 1.8rem; background: linear-gradient(145deg, #fff, #ede9fe); box-shadow: 0 14px 30px -14px rgba(99,102,241,.55); animation: quiz-float 2.7s ease-in-out infinite; }
    .dark .quiz-result-emoji { border-color: rgba(129,140,248,.25); background: linear-gradient(145deg, #3f3f46, #312e81); }
    .quiz-result-score { margin-top: .9rem; color: #312e81; font-size: 2.1rem; font-weight: 900; letter-spacing: -.04em; }
    .dark .quiz-result-score { color: #c4b5fd; }
    .quiz-result-track { width: min(100%, 15rem); height: .55rem; margin: 1rem auto 0; overflow: hidden; border-radius: 99px; background: rgba(129,140,248,.16); }
    .quiz-result-fill { height: 100%; border-radius: inherit; background: linear-gradient(90deg, #22d3ee, #6366f1, #a855f7); transition: width 1s cubic-bezier(.22,1,.36,1); }
    @keyframes quiz-rise-in { from { opacity: 0; transform: translateY(14px); } to { opacity: 1; transform: translateY(0); } }
    @keyframes quiz-fade-in { from { opacity: 0; } to { opacity: 1; } }
    @keyframes quiz-question-in { from { opacity: 0; transform: translateY(12px) scale(.99); } to { opacity: 1; transform: translateY(0) scale(1); } }
    @keyframes quiz-answer-pop { 0% { transform: scale(.98); } 65% { transform: scale(1.015); } 100% { transform: scale(1); } }
    @keyframes quiz-answer-shake { 25% { transform: translateX(4px); } 55% { transform: translateX(-4px); } 80% { transform: translateX(2px); } }
    @keyframes quiz-result-pop { from { opacity: 0; transform: translateY(18px) scale(.96); } to { opacity: 1; transform: translateY(0) scale(1); } }
    @keyframes quiz-float { 0%, 100% { transform: translateY(0) rotate(-2deg); } 50% { transform: translateY(-6px) rotate(2deg); } }
    @keyframes quiz-orb-drift { from { transform: translate3d(0,0,0) scale(.92); } to { transform: translate3d(12px,-16px,0) scale(1.08); } }
    @keyframes quiz-shimmer { from { transform: translateX(120%); } to { transform: translateX(-120%); } }
    @media (prefers-reduced-motion: reduce) {
        .quiz-page *,
        .quiz-page *::before,
        .quiz-page *::after { scroll-behavior: auto !important; animation-duration: .01ms !important; animation-iteration-count: 1 !important; transition-duration: .01ms !important; }
    }
</style>
<div class="quiz-page px-5 py-5">
<?php if (!$ready): ?>
    <div class="quiz-result text-center"><div class="quiz-result-emoji text-3xl mb-4">🧩</div><p class="text-sm text-zinc-500 dark:text-zinc-300">آزمون تستی هنوز فعال نشده است.</p></div>

<?php elseif ($book): ?>
    <!-- ===== انتخاب درس و شروع ===== -->
    <div id="setup">
        <div class="quiz-hero mb-5">
            <div class="quiz-hero-content">
                <span class="quiz-hero-kicker">✨ مسیر یادگیری تو</span>
                <h2 dir="auto"><?= e($book['title']) ?></h2>
                <p>یک درس را انتخاب کن یا همه‌ی آموخته‌هایت را به چالش بکش.</p>
                <div class="quiz-hero-stats"><span><b><?= ui_fa_digits((string)$book['qcount']) ?></b> سؤال برای تمرین</span><span>هر نوبت <b><?= ui_fa_digits((string)QUIZ_QUESTIONS_PER_ATTEMPT) ?></b> پرسش</span></div>
            </div>
            <span class="quiz-orbit-icon" aria-hidden="true">✦</span>
        </div>
        <h3 class="quiz-step-title">از کجا شروع کنیم؟</h3>
        <p class="quiz-step-copy">یک درس را انتخاب کن تا سؤال‌های همان بخش برایت نمایش داده شود.</p>
        <div class="quiz-cards space-y-2">
            <button type="button" onclick="startQuiz(null)" class="quiz-lesson-card quiz-all-choice w-full flex items-center justify-between text-white rounded-2xl px-5 py-3.5 text-sm font-medium">
                <span>همه‌ی درس‌ها</span><span class="text-[11px] opacity-70"><?= ui_fa_digits((string)$book['qcount']) ?> سؤال</span></button>
            <?php foreach ($lessons as $l): ?>
            <button type="button" onclick='startQuiz(<?= json_encode($l['lesson'], JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'
                class="quiz-lesson-card w-full flex items-center justify-between bg-white/80 dark:bg-zinc-800/90 border border-zinc-200 dark:border-zinc-700 rounded-2xl px-5 py-3.5 text-sm text-zinc-900 dark:text-white active:scale-[.98]">
                <span dir="auto"><?= e($l['lesson']) ?></span>
                <span class="text-[11px] text-zinc-400"><?= $l['p1'] ? 'صفحه ' . ui_fa_digits((string)(int)$l['p1']) . ($l['p2'] != $l['p1'] ? '–' . ui_fa_digits((string)(int)$l['p2']) : '') . ' · ' : '' ?><?= ui_fa_digits((string)(int)$l['c']) ?> سؤال</span>
            </button>
            <?php endforeach; ?>
        </div>
        <div class="quiz-page-range mt-4 bg-white/70 dark:bg-zinc-800/80 border border-indigo-100 dark:border-zinc-700 p-4 shadow-sm">
            <p class="quiz-section-caption text-xs font-medium text-zinc-700 dark:text-zinc-200 mb-3">یا بر اساس محدوده‌ی صفحه‌ی کتاب</p>
            <div class="flex items-center gap-2">
                <input id="pf" type="number" min="1" placeholder="از صفحه" class="<?= UI_INPUT ?>"><input id="pt" type="number" min="1" placeholder="تا صفحه" class="<?= UI_INPUT ?>">
                <button type="button" onclick="startQuiz(null, true)" class="shrink-0 bg-indigo-600 text-white rounded-xl px-4 py-2.5 text-xs font-medium shadow-md shadow-indigo-500/20 transition hover:-translate-y-0.5">شروع</button>
            </div>
        </div>
        <?php if ($history): ?>
        <div class="mt-6"><p class="quiz-section-caption text-[11px] text-zinc-500 dark:text-zinc-400 mb-2">آخرین نتیجه‌ها</p>
            <?php foreach ($history as $h): ?><div class="quiz-history-row flex items-center justify-between text-xs py-2.5 border-b border-zinc-100 dark:border-zinc-800 text-zinc-600 dark:text-zinc-300">
                <span dir="auto"><?= e($h['lesson'] ?: 'همه‌ی درس‌ها') ?> · <?= e(ui_fa_digits(gregorianToJalali(date('Y-m-d', strtotime($h['finished_at']))))) ?></span>
                <b><?= ui_fa_digits((string)(int)$h['correct']) ?> از <?= ui_fa_digits((string)(int)$h['total']) ?></b></div><?php endforeach; ?></div>
        <?php endif; ?>
    </div>

    <!-- ===== خود آزمون ===== -->
    <div id="quiz" class="quiz-session hidden">
        <div class="flex items-center justify-between mb-2"><span id="qProgress" class="text-xs text-zinc-500"></span><span id="qMeta" class="text-[11px] text-sky-600"></span></div>
        <div class="quiz-progress-track mb-5" role="progressbar" aria-label="پیشرفت آزمون"><div id="qBar" class="quiz-progress-value h-full" style="width:0%"></div></div>
        <div class="quiz-question-card">
            <span class="quiz-question-label text-[10px] font-medium text-indigo-600 dark:text-indigo-300">پرسش را با دقت بخوان 👀</span>
            <p id="qText" dir="auto" class="text-base font-medium text-zinc-900 dark:text-white leading-8 mt-2 mb-4"></p>
            <div id="qOpts" class="quiz-options space-y-2"></div>
            <p id="qExplain" class="quiz-explanation hidden mt-3 text-xs text-zinc-600 dark:text-zinc-300 rounded-xl px-4 py-3 leading-6" dir="auto"></p>
        </div>
        <button id="qNext" type="button" onclick="nextQ()" class="quiz-next hidden mt-4 w-full text-white rounded-xl py-3 text-sm font-medium">سؤال بعدی</button>
    </div>
    <div id="result" class="quiz-result hidden text-center">
        <div class="quiz-result-pop relative z-10">
            <div class="quiz-result-emoji text-4xl mb-2" id="rEmoji">🎯</div>
            <p class="quiz-result-score" id="rScore"></p>
            <p class="text-sm font-bold text-zinc-900 dark:text-white mt-1" id="rText"></p>
            <p class="text-xs text-zinc-500 dark:text-zinc-400 mt-2">هر تمرین، یک قدم به جلوست. ادامه بده!</p>
            <div class="quiz-result-track"><div id="rBar" class="quiz-result-fill" style="width:0%"></div></div>
            <div class="mt-6 flex gap-2 justify-center">
                <button type="button" onclick="location.reload()" class="quiz-next text-white rounded-xl px-6 py-2.5 text-sm font-medium">آزمون دیگر</button>
            </div>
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
        $('qBar').style.width = ((idx + 1) * 100 / qs.length) + '%';
        $('qMeta').textContent = [q.lesson, q.page ? 'صفحه ' + q.page : ''].filter(Boolean).join(' · ');
        $('qText').textContent = q.question;
        $('qText').parentElement.classList.remove('quiz-question-enter');
        void $('qText').parentElement.offsetWidth;
        $('qText').parentElement.classList.add('quiz-question-enter');
        $('qExplain').classList.add('hidden'); $('qNext').classList.add('hidden');
        const box = $('qOpts'); box.innerHTML = '';
        q.options.forEach((o, i) => {
            const b = document.createElement('button'); b.type = 'button'; b.dir = 'auto';
            b.className = 'opt w-full text-right bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-2xl px-4 py-3 text-sm text-zinc-900 dark:text-white active:scale-[.99]';
            b.textContent = (i + 1) + ') ' + o; b.onclick = () => pick(i + 1, b);
            b.style.animation = 'quiz-rise-in .35s both';
            b.style.animationDelay = (i * 55) + 'ms';
            box.appendChild(b);
        });
    }
    async function pick(choice, btn) {
        if (locked) return; locked = true;
        const d = await post('answer', { attempt_id: attempt, question_id: qs[idx].id, choice });
        if (d.error) { locked = false; return; }
        const btns = [...document.querySelectorAll('.opt')];
        btns[d.correct_choice - 1].classList.add('answer-right');
        btns.forEach(option => { option.disabled = true; });
        if (!d.is_right) btn.classList.add('answer-wrong'); else score++;
        if (d.explanation) { $('qExplain').textContent = d.explanation; $('qExplain').classList.remove('hidden'); }
        $('qNext').textContent = d.done ? 'مشاهده‌ی نتیجه' : 'سؤال بعدی'; $('qNext').classList.remove('hidden');
        if (d.done) { score = d.score; }
    }
    function nextQ() {
        idx++;
        if (idx >= qs.length) { $('quiz').classList.add('hidden'); $('result').classList.remove('hidden');
            const toFa = value => String(value).replace(/\d/g, digit => '۰۱۲۳۴۵۶۷۸۹'[digit]);
            $('rScore').textContent = toFa(score) + ' / ' + toFa(qs.length);
            $('rText').textContent = 'پاسخ درست';
            $('rBar').style.width = (score * 100 / qs.length) + '%';
            $('rEmoji').textContent = score === qs.length ? '🏆' : (score >= qs.length / 2 ? '👏' : '💪'); return; }
        show();
    }
    </script>

<?php elseif ($group): ?>
    <?php if (!is_shared_student_user()): ?><p class="mb-3 text-sm text-zinc-700 dark:text-zinc-200"><?= student_identity_html($child['avatar'] ?? null, $child['full_name'], 'sm') ?></p><?php endif; ?>
    <div class="quiz-hero mb-5">
        <div class="quiz-hero-content">
            <span class="quiz-hero-kicker">📚 قدم اول، انتخاب کتاب</span>
            <h2 dir="auto"><?= e($group['name']) ?></h2>
            <p>کتابت را انتخاب کن؛ ماجراجویی یادگیری از همین‌جا شروع می‌شود.</p>
            <div class="quiz-hero-stats"><span><b><?= ui_fa_digits((string)count($books)) ?></b> کتاب آماده</span><span>هر کتاب، یک مسیر تازه</span></div>
        </div>
        <span class="quiz-orbit-icon" aria-hidden="true">✦</span>
    </div>
    <div class="quiz-cards space-y-3">
        <?php foreach ($books as $b): ?>
        <a href="quiz.php?book_id=<?= (int)$b['id'] ?><?= $childQ ?>" class="quiz-book-card flex items-center gap-3 bg-white/80 dark:bg-zinc-800/90 border border-zinc-200 dark:border-zinc-700 rounded-2xl px-4 py-4 active:scale-[.98]">
            <span class="quiz-book-mark" aria-hidden="true">📖</span>
            <span class="min-w-0 flex-1"><span class="block text-sm font-medium text-zinc-900 dark:text-white" dir="auto"><?= e($b['title']) ?></span><span class="mt-1 block text-[11px] text-zinc-400"><?= ui_fa_digits((string)(int)$b['qc']) ?> سؤال برای تمرین</span></span>
            <span class="text-indigo-400" aria-hidden="true">←</span></a>
        <?php endforeach; ?>
    </div>

<?php else: ?>
    <?php if (count($children) > 1): ?>
    <form method="GET" class="mb-4"><select name="child_id" onchange="this.form.submit()" class="<?= UI_INPUT ?>">
        <?php foreach ($children as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (int)$c['id'] === $studentId ? 'selected' : '' ?>><?= e($c['full_name']) ?></option><?php endforeach; ?></select></form>
    <?php endif; ?>
    <?php if (!is_shared_student_user()): ?><p class="mb-3 text-sm text-zinc-700 dark:text-zinc-200"><?= student_identity_html($child['avatar'] ?? null, $child['full_name'], 'sm') ?></p><?php endif; ?>
    <div class="quiz-hero mb-5">
        <div class="quiz-hero-content">
            <span class="quiz-hero-kicker">✨ آماده‌ای خودت را بسنجی؟</span>
            <h2>وقت درخشیدنه!</h2>
            <p>یک گروه انتخاب کن و با چند سؤال کوتاه، دانسته‌هایت را محک بزن.</p>
            <div class="quiz-hero-stats"><span><b><?= ui_fa_digits((string)count($groups)) ?></b> گروه آموزشی</span><span>تمرین کن · پیشرفت کن · بدرخش</span></div>
        </div>
        <span class="quiz-orbit-icon" aria-hidden="true">✦</span>
    </div>
    <h3 class="quiz-step-title">از کدام گروه شروع می‌کنی؟</h3>
    <p class="quiz-step-copy">بعد از انتخاب گروه، کتاب و درس دلخواهت را پیدا کن.</p>
    <div class="quiz-cards grid grid-cols-2 gap-3">
        <?php foreach ($groups as $g): ?>
        <a href="quiz.php?group=<?= (int)$g['id'] ?><?= $childQ ?>" class="quiz-group-card bg-white/80 dark:bg-zinc-800/90 border border-zinc-200 dark:border-zinc-700 rounded-2xl p-4 flex flex-col items-center gap-2 active:scale-95">
            <div class="quiz-group-icon w-12 h-12 rounded-xl flex items-center justify-center text-white text-xl">📝</div>
            <span class="text-sm font-medium text-zinc-900 dark:text-white text-center" dir="auto"><?= e($g['name']) ?></span>
            <span class="text-[10px] text-zinc-400"><?= ui_fa_digits((string)(int)$g['bc']) ?> کتاب · <?= ui_fa_digits((string)(int)$g['qc']) ?> سؤال</span></a>
        <?php endforeach; ?>
    </div>
    <?php if (!$groups): ?><div class="quiz-result text-center"><div class="quiz-result-emoji text-3xl mb-4">🧩</div><p class="text-sm text-zinc-500 dark:text-zinc-300">هنوز آزمونی ثبت نشده است.</p></div><?php endif; ?>
<?php endif; ?>
</div>
<?php ui_page_end(); ?>
