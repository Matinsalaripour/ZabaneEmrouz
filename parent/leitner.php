<?php
// parent/leitner.php — جعبه‌ی لایتنر برای والدین/دانش‌آموزان
//   مرحله ۱: انتخاب گروه  ←  مرحله ۲: انتخاب کتاب  ←  مرحله ۳: کارت کلمه (با فیلتر درس)
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/leitner.php';
require_once __DIR__ . '/../includes/ui.php';
require_once __DIR__ . '/../includes/usage.php';
require_once __DIR__ . '/../includes/student_avatar.php';

// این صفحه برای پنل معلم هم استفاده می‌شود (teacher/leitner_box.php این دو متغیر را تنظیم می‌کند):
//   $LEITNER_ROLE = 'teacher' ← پیشرفت مرور به نام خود معلم ذخیره می‌شود (شناسه‌ی منفی = -user_id تا با دانش‌آموزان قاطی نشود)
//   $LEITNER_SELF = نام فایل صفحه برای لینک‌ها
$leitnerRole = $LEITNER_ROLE ?? 'parent';
$self        = $LEITNER_SELF ?? 'leitner.php';
require_role([$leitnerRole]);

$user = current_user();
if ($leitnerRole === 'teacher') {
    $children = [['id' => -(int)$user['id'], 'full_name' => $user['full_name'] ?? 'معلم']];
} elseif (is_shared_student_user()) {
    $children = [['id' => 0, 'full_name' => 'دانش‌آموز مهمان']];
} else {
    $stmt = $pdo->prepare("
        SELECT s.* FROM student_parent sp JOIN students s ON s.id = sp.student_id
        WHERE sp.parent_user_id = ? AND s.is_active = 1 ORDER BY s.full_name
    ");
    $stmt->execute([$user['id']]);
    $children = $stmt->fetchAll();
    if (!$children) redirect('parent/dashboard.php');
}

$selectedChild = $children[0];
foreach ($children as $c) if ((int)$c['id'] === (int)($_GET['child_id'] ?? $_POST['child_id'] ?? 0)) $selectedChild = $c;
$studentId = (int)$selectedChild['id'];
$personalMode = $leitnerRole === 'parent' && !is_shared_student_user()
    && isset($_GET['personal']) && leitner_personal_ready($pdo);
$personalCount = $personalMode || ($leitnerRole === 'parent' && !is_shared_student_user())
    ? leitner_personal_count($pdo, $studentId)
    : 0;

// ثبت «سر زدن به جعبه لایتنر» (فقط اولیا، فقط باز شدن صفحه — نه درخواست‌های API)
if ($leitnerRole === 'parent' && !is_shared_student_user() && !isset($_GET['api'])) usage_track($pdo, (int)$user['id'], $studentId, 'leitner', 0, true);

$lessonParam = isset($_GET['lesson']) && $_GET['lesson'] !== '' ? (string)$_GET['lesson'] : null;

// ---------------------------------------------------------------------
// API (JSON) — فقط با fetch و Content-Type: application/json (جلوگیری از CSRF فرم‌های ساده)
// ---------------------------------------------------------------------
if (isset($_GET['api'])) {
    header('Content-Type: application/json; charset=utf-8');
    if (isset($_GET['personal'])) {
        if ($leitnerRole !== 'parent' || is_shared_student_user() || !leitner_personal_ready($pdo)) {
            http_response_code(404); echo json_encode(['error' => 'not_found']); exit;
        }
        $count = leitner_personal_count($pdo, $studentId);
        $index = $count > 0 ? max(0, min((int)($_GET['index'] ?? 0), $count - 1)) : 0;
        $st = $pdo->prepare("SELECT * FROM leitner_personal_words WHERE student_id=? ORDER BY id LIMIT 1 OFFSET ?");
        $st->bindValue(1, $studentId, PDO::PARAM_INT);
        $st->bindValue(2, $index, PDO::PARAM_INT);
        $st->execute();
        $w = $st->fetch() ?: null;
        echo json_encode([
            'word' => $w ? ['id' => (int)$w['id'], 'word' => $w['word'], 'phonetic' => $w['phonetic'], 'meaning' => $w['meaning'],
                            'sentence' => $w['sentence'], 'sentence_fa' => $w['sentence_fa'], 'lesson' => $w['lesson'],
                            'synonym' => $w['synonym'], 'antonym' => $w['antonym'], 'definition' => $w['definition']] : null,
            'stats' => ['total' => $count, 'known' => $index + ($w ? 1 : 0)],
            'index' => $index,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!leitner_ready($pdo)) { echo json_encode(['error' => 'not_ready']); exit; }
    $bookId = (int)($_GET['book_id'] ?? 0);
    if (is_shared_student_user() && !shared_student_is_school_book($pdo, $bookId)) {
        http_response_code(404); echo json_encode(['error' => 'no_book']); exit;
    }
    $st = $pdo->prepare("SELECT COUNT(*) FROM leitner_books WHERE id=?"); $st->execute([$bookId]);
    if (!$st->fetchColumn()) { http_response_code(404); echo json_encode(['error' => 'no_book']); exit; }

    if (in_array($_GET['api'], ['answer', 'reset'], true)) {
        $isJson = stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') === 0;
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !$isJson) { http_response_code(400); echo json_encode(['error' => 'bad_request']); exit; }
        $in = json_decode(file_get_contents('php://input'), true) ?: [];
        if ($_GET['api'] === 'answer') {
            if (is_shared_student_user()) {
                $wordStmt = $pdo->prepare("SELECT COUNT(*) FROM leitner_words WHERE id = ? AND book_id = ?");
                $wordStmt->execute([(int)($in['word_id'] ?? 0), $bookId]);
                $answerValid = (int)$wordStmt->fetchColumn() > 0;
            } else {
                $answerValid = leitner_answer($pdo, $studentId, $bookId, (int)($in['word_id'] ?? 0), !empty($in['known']));
            }
            if (!$answerValid) {
                http_response_code(400); echo json_encode(['error' => 'bad_word']); exit;
            }
        } elseif (!is_shared_student_user()) {
            leitner_reset($pdo, $studentId, $bookId, $lessonParam);   // «مرور از ابتدا»
        }
    }
    $w = leitner_next_word($pdo, $studentId, $bookId, $lessonParam);
    echo json_encode([
        'word'  => $w ? ['id' => (int)$w['id'], 'word' => $w['word'], 'phonetic' => $w['phonetic'], 'meaning' => $w['meaning'],
                         'sentence' => $w['sentence'], 'sentence_fa' => $w['sentence_fa'], 'lesson' => $w['lesson'],
                         'synonym' => $w['synonym'] ?? null, 'antonym' => $w['antonym'] ?? null, 'definition' => $w['definition'] ?? null] : null,
        'stats' => leitner_stats($pdo, $studentId, $bookId, $lessonParam),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$ready  = leitner_ready($pdo);
$groups = []; $books = []; $book = null; $group = null; $lessons = [];

if ($ready) {
    if ($personalMode) {
        $book = ['id' => 0, 'title' => 'لایتنر شخصی', 'group_id' => 0];
    } else {
        $bookId = (int)($_GET['book_id'] ?? 0);
        if ($bookId) {
            $st = $pdo->prepare("SELECT b.*, g.name AS group_name FROM leitner_books b JOIN leitner_groups g ON g.id=b.group_id
                                 WHERE b.id=? AND EXISTS (SELECT 1 FROM leitner_words w WHERE w.book_id=b.id)"
                                 . (is_shared_student_user() ? " AND LOWER(g.name) LIKE '%مدرسه%'" : ""));
            $st->execute([$bookId]);
            $book = $st->fetch() ?: null;
        }
        if ($book) {
            $lessons = leitner_lessons($pdo, (int)$book['id']);
            if ($lessonParam !== null && !in_array($lessonParam, array_column($lessons, 'lesson'), true)) $lessonParam = null;
        } elseif (isset($_GET['group'])) {
            $st = $pdo->prepare("SELECT * FROM leitner_groups WHERE id=?"
                                . (is_shared_student_user() ? " AND LOWER(name) LIKE '%مدرسه%'" : ""));
            $st->execute([(int)$_GET['group']]);
            $group = $st->fetch() ?: null;
            if ($group) {
                $st = $pdo->prepare("
                    SELECT b.id, b.title, COUNT(w.id) AS word_count,
                           (SELECT COUNT(*) FROM leitner_progress p WHERE p.student_id=? AND p.book_id=b.id AND p.status='known') AS known_count
                    FROM leitner_books b JOIN leitner_words w ON w.book_id = b.id
                    WHERE b.group_id = ? GROUP BY b.id, b.title ORDER BY b.sort_order, b.title
                ");
                $st->execute([$studentId, $group['id']]);
                $books = $st->fetchAll();
            }
        }
        if (!$book && !$group) {
            $groups = $pdo->query("
                SELECT g.id, g.name, COUNT(DISTINCT b.id) AS book_count, COUNT(w.id) AS word_count
                FROM leitner_groups g JOIN leitner_books b ON b.group_id = g.id JOIN leitner_words w ON w.book_id = b.id
                " . (is_shared_student_user() ? "WHERE LOWER(g.name) LIKE '%مدرسه%' " : "") . "
                GROUP BY g.id, g.name ORDER BY g.sort_order, g.id
            ")->fetchAll();
        }
    }
}

$childQ = count($children) > 1 ? '&child_id=' . $studentId : '';
$back = $personalMode ? $self . ($childQ ? '?' . ltrim($childQ, '&') : '')
      : ($book ? $self . '?group=' . (int)$book['group_id'] . $childQ
      : ($group ? $self . ($childQ ? '?' . ltrim($childQ, '&') : '') : 'dashboard.php'));

ui_page_start('جعبه لایتنر', $back, '../', false, '<link rel="stylesheet" href="../assets/css/leitner.css?v=1">');
?>
<?php if ($leitnerRole === 'parent' && !is_shared_student_user()): ?>
<div class="px-5 pt-4 text-sm text-zinc-700 dark:text-zinc-200"><?= student_identity_html($selectedChild['avatar'] ?? null, $selectedChild['full_name'], 'sm') ?></div>
<?php endif; ?>
<div class="px-5 py-5 leitner-page">
<?php if (!$ready): ?>
    <div class="leitner-empty-state">
        <span aria-hidden="true">✨</span>
        <p class="text-sm text-zinc-500 dark:text-zinc-300 text-center py-10">جعبه لایتنر هنوز فعال نشده است.</p>
    </div>

<?php elseif ($book): ?>
    <!-- ================= مرحله ۳: کارت کلمه ================= -->
    <div class="leitner-intro flex items-center justify-between mb-3">
        <div>
            <span class="leitner-eyebrow"><?= $personalMode ? 'واژه‌هایی که برای مرور نگه داشته‌ای ✨' : 'وقت یک مرور کوتاهه ✨' ?></span>
            <h2 class="text-lg font-bold text-zinc-900 dark:text-white" dir="auto"><?= e($book['title']) ?></h2>
        </div>
        <span id="progressText" class="text-[11px] text-zinc-400"></span>
    </div>

    <?php if (!$personalMode && $lessons): ?>
    <div class="flex gap-1.5 overflow-x-auto pb-2 mb-2">
        <a href="<?= $self ?>?book_id=<?= (int)$book['id'] ?><?= $childQ ?>" class="shrink-0 text-[11px] px-3 py-1.5 rounded-full <?= $lessonParam === null ? 'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900' : 'bg-zinc-100 dark:bg-zinc-800 text-zinc-600 dark:text-zinc-300' ?>">همه‌ی درس‌ها</a>
        <?php foreach ($lessons as $l): ?>
        <a href="<?= $self ?>?book_id=<?= (int)$book['id'] ?>&lesson=<?= urlencode($l['lesson']) ?><?= $childQ ?>" dir="auto"
           class="shrink-0 text-[11px] px-3 py-1.5 rounded-full <?= $lessonParam === $l['lesson'] ? 'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900' : 'bg-zinc-100 dark:bg-zinc-800 text-zinc-600 dark:text-zinc-300' ?>"><?= e($l['lesson']) ?></a>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <div class="leitner-progress-track h-2 rounded-full overflow-hidden mb-5">
        <div id="progressBar" class="h-full transition-all" style="width:0%"></div>
    </div>

    <div id="cardWrap">
        <div id="card" class="leitner-word-card rounded-3xl p-6 text-center shadow-lg text-white">
            <div class="leitner-card-glow" aria-hidden="true"></div>
            <div class="leitner-sparks" id="leitnerSparks" aria-hidden="true"></div>
            <span class="leitner-card-kicker"><?= $personalMode ? 'کارت لایتنر شخصی' : 'کلمه‌ی بعدی شما' ?></span>
            <span id="wLesson" dir="auto" class="hidden inline-block mb-3 text-[10px] bg-white/20 rounded-full px-3 py-1"></span>
            <div class="flex items-center justify-center gap-3">
                <h3 id="wWord" dir="ltr" class="text-3xl font-bold break-words"></h3>
                <button type="button" onclick="speak('word')" aria-label="خواندن کلمه" class="leitner-audio-button shrink-0 w-10 h-10 rounded-full bg-white/20 flex items-center justify-center active:scale-90">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.536 8.464a5 5 0 010 7.072M18.364 5.636a9 9 0 010 12.728M5.586 15H4a1 1 0 01-1-1v-4a1 1 0 011-1h1.586l4.707-4.707C10.923 3.663 12 4.109 12 5v14c0 .891-1.077 1.337-1.707.707L5.586 15z"/></svg>
                </button>
            </div>
            <p id="wPhonetic" dir="ltr" class="text-base text-white/80 mt-2"></p>

            <button type="button" id="showBtn" onclick="showMeaning()" class="leitner-reveal-button mt-5 bg-white text-violet-700 rounded-xl px-6 py-2.5 text-sm font-bold active:scale-95">نمایش معنی</button>
            <p id="wMeaning" dir="auto" class="hidden mt-3 text-xl font-bold"></p>

            <!-- مترادف / متضاد / تعریف: فقط برای کلمه‌هایی که مدیر پر کرده آیکون نمایش داده می‌شود -->
            <div id="extrasRow" class="hidden mt-3 flex items-center justify-center gap-2">
                <button type="button" id="exSynonym" onclick="toggleExtra('synonym')" class="hidden px-3 py-1.5 rounded-full bg-white/20 text-xs font-bold active:scale-95" title="Synonym — مترادف">≈ Synonym</button>
                <button type="button" id="exAntonym" onclick="toggleExtra('antonym')" class="hidden px-3 py-1.5 rounded-full bg-white/20 text-xs font-bold active:scale-95" title="Antonym — متضاد">≠ Antonym</button>
                <button type="button" id="exDefinition" onclick="toggleExtra('definition')" class="hidden px-3 py-1.5 rounded-full bg-white/20 text-xs font-bold active:scale-95" title="Definition — تعریف">📖 Definition</button>
            </div>
            <div id="extraPanel" class="hidden mt-3 bg-white/15 rounded-2xl px-4 py-3 text-left">
                <p id="extraTitle" class="text-[10px] uppercase tracking-wider text-white/70 mb-1"></p>
                <p id="extraText" dir="ltr" class="text-base leading-7 font-medium"></p>
            </div>

            <div id="sentBox" class="leitner-sentence mt-5 bg-white/10 rounded-2xl px-4 py-3">
                <div class="flex items-start justify-center gap-2">
                    <p id="wSentence" dir="ltr" class="text-sm leading-7 flex-1 text-left"></p>
                    <button type="button" onclick="speak('sentence')" aria-label="خواندن جمله" class="leitner-audio-button shrink-0 w-9 h-9 rounded-full bg-white/20 flex items-center justify-center active:scale-90">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.536 8.464a5 5 0 010 7.072M18.364 5.636a9 9 0 010 12.728M5.586 15H4a1 1 0 01-1-1v-4a1 1 0 011-1h1.586l4.707-4.707C10.923 3.663 12 4.109 12 5v14c0 .891-1.077 1.337-1.707.707L5.586 15z"/></svg>
                    </button>
                </div>
                <button type="button" id="sentFaBtn" onclick="showSentFa()" class="hidden mt-3 text-sm font-medium underline text-white/90">نمایش معنی جمله</button>
                <p id="wSentFa" dir="auto" class="hidden mt-3 text-lg font-bold leading-9 text-white"></p>
            </div>
        </div>

        <div id="answerActions" class="grid grid-cols-2 gap-3 mt-5 leitner-answer-actions <?= $personalMode ? 'hidden' : '' ?>">
            <button type="button" onclick="answer(false)" class="leitner-answer leitner-answer-learning bg-red-500 text-white rounded-2xl py-3.5 text-sm font-bold active:scale-95"><span aria-hidden="true">↻</span> بلد نبودم</button>
            <button type="button" onclick="answer(true)" class="leitner-answer leitner-answer-known bg-green-500 text-white rounded-2xl py-3.5 text-sm font-bold active:scale-95"><span aria-hidden="true">✓</span> بلد بودم</button>
        </div>
        <?php if ($personalMode): ?>
        <div class="grid grid-cols-2 gap-3 mt-5">
            <button type="button" onclick="stepPersonal(-1)" class="border border-zinc-300 dark:border-zinc-600 text-zinc-700 dark:text-zinc-200 rounded-2xl py-3 text-sm font-bold">کارت قبلی</button>
            <button type="button" onclick="stepPersonal(1)" class="bg-violet-600 text-white rounded-2xl py-3 text-sm font-bold">کارت بعدی</button>
        </div>
        <p class="text-[10px] text-zinc-400 text-center mt-3 leading-5">این واژه‌ها در لایتنر شخصی می‌مانند و از این بخش حذف نمی‌شوند.</p>
        <?php else: ?>
        <p class="text-[10px] text-zinc-400 text-center mt-3 leading-5"><?= is_shared_student_user() ? 'پاسخ‌های این حساب ذخیره نمی‌شود.' : '«بلد بودم» کلمه را بایگانی می‌کند. «بلد نبودم» کلمه را بعد از ۱۰ کلمه‌ی بعدی دوباره نشان می‌دهد و به لایتنر شخصی اضافه می‌کند.' ?></p>
        <?php endif; ?>
    </div>

    <div id="doneBox" class="hidden leitner-done-state text-center py-12">
        <div class="leitner-done-icon text-5xl mb-3">🎉</div>
        <p class="text-base font-bold text-zinc-900 dark:text-white"><?= $personalMode ? 'هنوز واژه‌ای به لایتنر شخصی اضافه نشده است.' : 'آفرین! همه‌ی کلمه‌های این بخش را یاد گرفتی.' ?></p>
        <p class="text-xs text-zinc-500 dark:text-zinc-400 mt-2">یک قدم بزرگ به سوی تسلط! 🌟</p>
    </div>

    <!-- مرور از ابتدا: پایین هر بخش -->
    <?php if (!$personalMode): ?>
    <div class="mt-6 pt-4 border-t border-zinc-200 dark:border-zinc-700 text-center">
        <button type="button" onclick="resetSection()" class="border border-zinc-300 dark:border-zinc-600 text-zinc-700 dark:text-zinc-200 rounded-xl px-6 py-2.5 text-sm font-medium active:scale-95">
            🔄 مرور از ابتدا
        </button>
        <p class="text-[10px] text-zinc-400 mt-2"><?= $lessonParam !== null ? 'فقط این درس از اول شروع می‌شود.' : 'همه‌ی کلمه‌های این کتاب دوباره نمایش داده می‌شود.' ?></p>
    </div>
    <?php endif; ?>

    <script>
    const API = '<?= $self ?>?api=';
    const PERSONAL = <?= $personalMode ? 'true' : 'false' ?>;
    let personalIndex = 0;
    const Q = PERSONAL
        ? 'personal=1&child_id=<?= $studentId ?>&index='
        : 'book_id=<?= (int)$book['id'] ?>&child_id=<?= $studentId ?><?= $lessonParam !== null ? '&lesson=' . urlencode($lessonParam) : '' ?>';
    let cur = null, busy = false;
    const $ = id => document.getElementById(id);

    // ---------- تلفظ طبیعی ----------
    // کلمه‌ی تکی: ضبط صدای واقعی انسان از دیکشنری آنلاین (dictionaryapi.dev)، و اگر نبود بهترین صدای دستگاه.
    // جمله: بهترین صدای انگلیسیِ موجود روی دستگاه (صدای «Natural/Neural/Google» را به صدای روباتیک ترجیح می‌دهد).
    const audioCache = {};
    function dictAudioUrl(word) {
        const w = (word || '').trim().toLowerCase();
        if (!/^[a-z][a-z'’-]*$/.test(w)) return Promise.resolve(null);           // فقط کلمه‌ی تکی
        if (audioCache[w]) return audioCache[w];
        audioCache[w] = new Promise(resolve => {
            const ctl = new AbortController(), t = setTimeout(() => { ctl.abort(); resolve(null); }, 3500);
            fetch('https://api.dictionaryapi.dev/api/v2/entries/en/' + encodeURIComponent(w), { signal: ctl.signal })
                .then(r => r.ok ? r.json() : null)
                .then(j => {
                    clearTimeout(t);
                    if (!Array.isArray(j)) return resolve(null);
                    const urls = [];
                    j.forEach(e => (e.phonetics || []).forEach(p => { if (p.audio) urls.push(p.audio.startsWith('//') ? 'https:' + p.audio : p.audio); }));
                    resolve(urls.find(u => /-us\./.test(u)) || urls[0] || null);
                })
                .catch(() => { clearTimeout(t); resolve(null); });
        });
        return audioCache[w];
    }
    let bestVoice = null;
    function pickVoice() {
        if (!('speechSynthesis' in window)) return null;
        const vs = window.speechSynthesis.getVoices().filter(v => /^en([-_]|$)/i.test(v.lang));
        if (!vs.length) return null;
        const score = v => (/natural|neural|online/i.test(v.name) ? 60 : 0) + (/google/i.test(v.name) ? 45 : 0) + (/premium|enhanced|siri|samantha|aria|jenny|guy/i.test(v.name) ? 30 : 0)
            + (/en[-_]US/i.test(v.lang) ? 20 : 0) + (/en[-_]GB/i.test(v.lang) ? 10 : 0) - (/espeak|compact|robot/i.test(v.name) ? 40 : 0);
        return vs.sort((a, b) => score(b) - score(a))[0];
    }
    if ('speechSynthesis' in window) {
        bestVoice = pickVoice();
        window.speechSynthesis.onvoiceschanged = () => { bestVoice = pickVoice(); };
    }
    function speakTTS(text) {
        if (!('speechSynthesis' in window)) { alert('مرورگر شما خواندن صوتی را پشتیبانی نمی‌کند.'); return; }
        window.speechSynthesis.cancel();
        const u = new SpeechSynthesisUtterance(text);
        const v = bestVoice || pickVoice();
        if (v) { u.voice = v; u.lang = v.lang; } else { u.lang = 'en-US'; }
        u.rate = 0.9; u.pitch = 1;
        window.speechSynthesis.speak(u);
    }
    let currentAudio = null;
    async function speak(kind) {
        if (!cur) return;
        if (kind === 'sentence') { speakTTS(cur.sentence || cur.word); return; }
        const url = await dictAudioUrl(cur.word);
        if (url) {
            try {
                if (currentAudio) currentAudio.pause();
                currentAudio = new Audio(url);
                await currentAudio.play();
                return;
            } catch (e) { /* ادامه با صدای دستگاه */ }
        }
        speakTTS(cur.word);
    }

    // ---------- مترادف / متضاد / تعریف ----------
    const EXTRA_LABELS = { synonym: 'Synonym — مترادف', antonym: 'Antonym — متضاد', definition: 'Definition — تعریف' };
    let openExtra = null;
    function toggleExtra(kind) {
        if (!cur || !cur[kind]) return;
        if (openExtra === kind) { closeExtra(); return; }
        openExtra = kind;
        $('extraTitle').textContent = EXTRA_LABELS[kind];
        $('extraText').textContent = cur[kind];
        $('extraPanel').classList.remove('hidden');
    }
    function closeExtra() { openExtra = null; $('extraPanel').classList.add('hidden'); }
    function showMeaning() { $('wMeaning').classList.remove('hidden'); $('showBtn').classList.add('hidden'); }
    function showSentFa() { $('wSentFa').classList.remove('hidden'); $('sentFaBtn').classList.add('hidden'); }

    // جمله را می‌نویسد و کلمه‌ی اصلی (و صورت‌های رایجش: s / es / ed / ing) را پررنگ و رنگی می‌کند.
    // با ساخت گره‌های متنی (نه innerHTML) تا هیچ کدی اجرا نشود.
    function renderSentence(sentence, word) {
        const box = $('wSentence'); box.textContent = '';
        if (!sentence) return;
        const esc = s => s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        const base = esc(word.trim());
        const alts = [base + '[a-z]{0,3}'];
        if (/e$/i.test(word)) alts.push(esc(word.trim().slice(0, -1)) + '(?:ing|ed)');
        if (/y$/i.test(word)) alts.push(esc(word.trim().slice(0, -1)) + '(?:ies|ied)');
        let re;
        try { re = new RegExp('\\b(?:' + alts.join('|') + ')\\b', 'gi'); } catch (e) { re = null; }
        let last = 0, m;
        if (re) {
            while ((m = re.exec(sentence)) !== null) {
                if (m.index > last) box.appendChild(document.createTextNode(sentence.slice(last, m.index)));
                const sp = document.createElement('span');
                sp.className = 'font-extrabold text-yellow-300 underline decoration-yellow-300/60 underline-offset-4';
                sp.textContent = m[0];
                box.appendChild(sp);
                last = m.index + m[0].length;
                if (m[0].length === 0) re.lastIndex++;
            }
        }
        if (last < sentence.length) box.appendChild(document.createTextNode(sentence.slice(last)));
    }

    function render(data) {
        const s = data.stats;
        if (PERSONAL) {
            personalIndex = data.index || 0;
            $('progressText').textContent = s.total ? (personalIndex + 1) + ' از ' + s.total + ' کارت' : '۰ کارت';
        } else {
            $('progressText').textContent = s.known + ' از ' + s.total + ' کلمه یاد گرفته شد';
        }
        $('progressBar').style.width = (s.total ? Math.round((PERSONAL ? personalIndex + 1 : s.known) * 100 / s.total) : 0) + '%';
        cur = data.word;
        if (!cur) { $('cardWrap').classList.add('hidden'); $('doneBox').classList.remove('hidden'); return; }
        $('cardWrap').classList.remove('hidden'); $('doneBox').classList.add('hidden');
        const card = $('card');
        card.classList.remove('leitner-card-enter');
        void card.offsetWidth;
        card.classList.add('leitner-card-enter');
        $('wWord').textContent = cur.word;
        $('wPhonetic').textContent = cur.phonetic || '';
        closeExtra();
        let anyExtra = false;
        ['synonym', 'antonym', 'definition'].forEach(k => {
            const has = !!(cur[k] && String(cur[k]).trim());
            $('ex' + k.charAt(0).toUpperCase() + k.slice(1)).classList.toggle('hidden', !has);
            anyExtra = anyExtra || has;
        });
        $('extrasRow').classList.toggle('hidden', !anyExtra);
        dictAudioUrl(cur.word);            // پیش‌بارگذاری صدای کلمه تا با زدن دکمه فوراً پخش شود
        renderSentence(cur.sentence || '', cur.word);
        $('sentBox').classList.toggle('hidden', !cur.sentence);
        $('wSentFa').textContent = cur.sentence_fa || '';
        $('wSentFa').classList.add('hidden');
        $('sentFaBtn').classList.toggle('hidden', !cur.sentence_fa);
        $('wLesson').textContent = cur.lesson || '';
        $('wLesson').classList.toggle('hidden', !cur.lesson);
        $('wMeaning').textContent = cur.meaning;
        $('wMeaning').classList.add('hidden');
        $('showBtn').classList.remove('hidden');
    }
    async function load() {
        const url = API + 'next&' + (PERSONAL ? Q + personalIndex : Q);
        const response = await fetch(url);
        if (!response.ok) throw new Error('کارت‌ها بارگذاری نشدند.');
        render(await response.json());
    }
    async function stepPersonal(delta) {
        if (!PERSONAL || busy) return;
        const total = <?= (int)$personalCount ?>;
        if (!total) return;
        personalIndex = (personalIndex + delta + total) % total;
        await load();
    }
    async function answer(known) {
        if (PERSONAL || !cur || busy) return;
        busy = true;
        try {
            const r = await fetch(API + 'answer&' + Q, { method: 'POST', headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ word_id: cur.id, known }) });
            const data = await r.json();
            if (known) celebrateAnswer();
            render(data);
        } finally { busy = false; }
    }
    function celebrateAnswer() {
        const box = $('leitnerSparks');
        const colors = ['#fde047', '#86efac', '#f9a8d4', '#a5b4fc', '#ffffff'];
        for (let i = 0; i < 12; i++) {
            const spark = document.createElement('span');
            spark.className = 'leitner-spark';
            spark.style.setProperty('--spark-color', colors[i % colors.length]);
            spark.style.setProperty('--spark-x', (Math.random() * 180 - 90) + 'px');
            spark.style.setProperty('--spark-y', (Math.random() * 100 - 50) + 'px');
            box.appendChild(spark);
            setTimeout(() => spark.remove(), 900);
        }
    }
    async function resetSection() {
        if (!confirm('پیشرفت این بخش پاک شود و همه‌ی کلمه‌ها از اول نمایش داده شوند؟')) return;
        const r = await fetch(API + 'reset&' + Q, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: '{}' });
        render(await r.json());
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }
    load();
    </script>

<?php elseif ($group): ?>
    <!-- ================= مرحله ۲: انتخاب کتاب ================= -->
    <div class="leitner-intro mb-4">
        <span class="leitner-eyebrow">انتخاب مرحله‌ی بعد</span>
        <h2 class="text-lg font-bold text-zinc-900 dark:text-white mb-1" dir="auto">گروه: <?= e($group['name']) ?></h2>
        <p class="text-xs text-zinc-500 dark:text-zinc-400">یکی از کتاب‌ها را انتخاب کنید و مسیر یادگیری‌تان را ادامه دهید.</p>
    </div>
    <div class="space-y-3">
        <?php foreach ($books as $bookIndex => $b): $pct = $b['word_count'] ? round($b['known_count'] * 100 / $b['word_count']) : 0; ?>
        <div class="leitner-book-choice bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-2xl p-4" style="--card-index:<?= (int)$bookIndex ?>">
            <a href="<?= $self ?>?book_id=<?= (int)$b['id'] ?><?= $childQ ?>" class="block active:scale-[.98] transition">
                <div class="flex items-center justify-between mb-2">
                    <span class="flex items-center gap-2 text-sm font-medium text-zinc-900 dark:text-white" dir="auto"><span class="leitner-book-icon" aria-hidden="true">📘</span><?= e($b['title']) ?></span>
                    <span class="text-[11px] text-zinc-400"><?= (int)$b['known_count'] ?>/<?= (int)$b['word_count'] ?> کلمه</span>
                </div>
                <div class="leitner-book-progress h-2 rounded-full overflow-hidden"><div style="width:<?= $pct ?>%"></div></div>
                <p class="text-[10px] text-zinc-400 mt-2"><?= $pct ? 'ادامه بده؛ عالی پیش می‌ری!' : 'آماده‌ای اولین واژه را یاد بگیری؟' ?></p>
            </a>
            <?php if ((int)$b['known_count'] > 0): ?>
            <button type="button" onclick="resetBook(<?= (int)$b['id'] ?>)" class="mt-3 text-[11px] text-zinc-500 dark:text-zinc-400 border border-zinc-200 dark:border-zinc-600 rounded-lg px-3 py-1.5">🔄 مرور از ابتدا</button>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
        <?php if (!$books): ?><p class="text-sm text-zinc-400 text-center py-10">کتابی با کلمه در این گروه نیست.</p><?php endif; ?>
    </div>
    <script>
    async function resetBook(id) {
        if (!confirm('پیشرفت این کتاب پاک شود و همه‌ی کلمه‌ها از اول نمایش داده شوند؟')) return;
        await fetch('<?= $self ?>?api=reset&book_id=' + id + '&child_id=<?= $studentId ?>', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: '{}' });
        location.reload();
    }
    </script>

<?php else: ?>
    <!-- ================= مرحله ۱: انتخاب گروه ================= -->
    <?php if (count($children) > 1): ?>
    <form method="GET" class="mb-4">
        <select name="child_id" onchange="this.form.submit()" class="<?= UI_INPUT ?>">
            <?php foreach ($children as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (int)$c['id'] === $studentId ? 'selected' : '' ?>><?= e($c['full_name']) ?></option><?php endforeach; ?>
        </select>
    </form>
    <?php endif; ?>
    <div class="leitner-hero mb-5">
        <div class="leitner-hero-orb leitner-hero-orb-one"></div>
        <div class="leitner-hero-orb leitner-hero-orb-two"></div>
        <span class="leitner-hero-icon" aria-hidden="true">🧠</span>
        <p class="leitner-hero-label">یادگیری هوشمند، هر روز کمی بهتر</p>
        <h2 class="text-xl font-extrabold text-white mb-2">جعبه لایتنر</h2>
        <p class="text-xs text-white/85 leading-6">گروه را انتخاب کن، کتابت را باز کن و با مرورهای کوتاه واژه‌ها را برای همیشه به خاطر بسپار.</p>
        <div class="leitner-hero-foot"><span>✨ یادگیری با تکرار هوشمند</span><span>شروع کن ←</span></div>
    </div>
    <?php if ($leitnerRole === 'parent' && !is_shared_student_user() && leitner_personal_ready($pdo)): ?>
    <a href="<?= $self ?>?personal=1<?= $childQ ?>" class="mb-4 flex items-center justify-between gap-3 rounded-2xl border border-violet-200 bg-white p-4 shadow-sm transition hover:border-violet-400 dark:border-violet-800 dark:bg-zinc-800">
        <span class="flex items-center gap-3">
            <span class="grid h-11 w-11 place-items-center rounded-xl bg-gradient-to-br from-violet-500 to-fuchsia-500 text-xl text-white">⭐</span>
            <span><strong class="block text-sm text-zinc-900 dark:text-white">لایتنر شخصی</strong><small class="text-[10px] text-zinc-500 dark:text-zinc-400">واژه‌هایی که بلد نبودی، همیشه اینجا می‌مانند</small></span>
        </span>
        <span class="text-xs font-bold text-violet-600 dark:text-violet-300"><?= ui_fa_digits((string)$personalCount) ?> واژه ←</span>
    </a>
    <?php endif; ?>
    <div class="grid grid-cols-2 gap-3 leitner-groups-grid">
        <?php foreach ($groups as $groupIndex => $g): ?>
        <a href="<?= $self ?>?group=<?= (int)$g['id'] ?><?= $childQ ?>" class="leitner-group-choice bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-2xl p-4 flex flex-col items-center gap-2 active:scale-95 transition" style="--card-index:<?= (int)$groupIndex ?>">
            <div class="leitner-group-icon w-12 h-12 rounded-xl flex items-center justify-center text-white text-xl">📦</div>
            <span class="text-sm font-medium text-zinc-900 dark:text-white text-center" dir="auto"><?= e($g['name']) ?></span>
            <span class="text-[10px] text-zinc-400"><?= (int)$g['book_count'] ?> کتاب · <?= (int)$g['word_count'] ?> کلمه</span>
            <span class="leitner-group-arrow" aria-hidden="true">←</span>
        </a>
        <?php endforeach; ?>
    </div>
    <?php if (!$groups): ?><p class="text-sm text-zinc-400 text-center py-10">هنوز کلمه‌ای برای جعبه لایتنر ثبت نشده است.</p><?php endif; ?>
<?php endif; ?>
</div>
<?= usage_heartbeat_js('leitner', $studentId) ?>
<?php ui_page_end(); ?>
