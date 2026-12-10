<?php
// =====================================================================
// includes/shad.php — لینک گروه‌های «شاد» (جایگزین گفتگوی گروهی قدیمی)
//   مدیر برای هر کلاس (و در صورت نیاز برای هر دانش‌آموز) لینک گروه شاد را ثبت می‌کند.
//   با زدن آیکون «گروه شاد»، دانش‌آموز مستقیم وارد گروه خودش در اپلیکیشن شاد می‌شود.
// =====================================================================
require_once __DIR__ . '/ui.php';
require_once __DIR__ . '/student_avatar.php';

/** فقط لینک http(s) معتبر؛ در غیر این صورت رشته‌ی خالی */
function shad_clean_url(?string $u): string
{
    $u = trim((string)$u);
    if ($u === '' || mb_strlen($u) > 500) return '';
    if (!preg_match('#^https?://[^\s<>"\']+$#i', $u)) return '';
    return $u;
}

/** لینک‌های گروه شاد یک دانش‌آموز: [['title'=>..., 'url'=>...], ...] (اول لینک اختصاصی، بعد لینک کلاس‌ها) */
function shad_links_for_student(PDO $pdo, int $studentId, string $studentName = ''): array
{
    $out = [];
    try {
        $st = $pdo->prepare("SELECT shad_link FROM students WHERE id = ?");
        $st->execute([$studentId]);
        if ($u = shad_clean_url($st->fetchColumn() ?: '')) $out[] = ['title' => 'گروه شاد ' . ($studentName ?: 'دانش‌آموز'), 'url' => $u];
        $st = $pdo->prepare("SELECT c.name, c.shad_link FROM class_students cs JOIN classes c ON c.id = cs.class_id
                             WHERE cs.student_id = ? AND cs.is_active = 1 AND c.is_active = 1 AND c.shad_link IS NOT NULL AND c.shad_link <> '' ORDER BY c.name");
        $st->execute([$studentId]);
        foreach ($st->fetchAll() as $c) {
            $u = shad_clean_url($c['shad_link']);
            if ($u && !in_array($u, array_column($out, 'url'), true)) $out[] = ['title' => 'گروه شاد کلاس ' . ui_class_number((string)$c['name']), 'url' => $u];
        }
    } catch (Throwable $e) { /* migration 11 هنوز اجرا نشده */ }
    return $out;
}

function shad_open_page(string $heading, array $links, string $backHref, string $emptyText, ?string $studentName = null, ?string $studentAvatar = null): void
{
    ui_page_start('گروه شاد', $backHref, '../');
    ?>
    <div class="px-5 py-6 space-y-3">
        <h2 class="text-sm font-medium text-zinc-900 dark:text-white">
            <?php if ($studentName !== null): ?>
            <span class="inline-flex items-center gap-2"><?= student_avatar_badge_html($studentAvatar, $studentName, 'sm') ?>گروه شاد <?= e($studentName) ?></span>
            <?php else: ?>
            <?= e($heading) ?>
            <?php endif; ?>
        </h2>
        <?php foreach ($links as $l): ?>
        <a href="<?= e($l['url']) ?>" target="_blank" rel="noopener noreferrer"
           class="flex items-center justify-between bg-white dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-2xl px-5 py-4 active:scale-[.98] transition">
            <span class="flex items-center gap-3">
                <span class="w-10 h-10 rounded-xl bg-indigo-500 flex items-center justify-center text-white">💬</span>
                <span class="text-sm font-medium text-zinc-900 dark:text-white" dir="auto"><?= e($l['title']) ?></span>
            </span>
            <span class="text-[11px] text-indigo-600 dark:text-indigo-400">ورود به شاد ←</span>
        </a>
        <?php endforeach; ?>
        <?php if (!$links): ?><p class="text-sm text-zinc-400 text-center py-12 leading-7"><?= e($emptyText) ?></p><?php endif; ?>
        <?php if ($links): ?><p class="text-[10px] text-zinc-400 text-center leading-5">اگر اپلیکیشن شاد باز نشد، مطمئن شوید روی گوشی نصب است.</p><?php endif; ?>
    </div>
    <?php
    ui_page_end();
}
