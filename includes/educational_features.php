<?php

function educational_features_ready(PDO $pdo): bool
{
    try {
        $count = (int)$pdo->query(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME IN ('virtual_class_links','educational_video_categories','educational_videos')"
        )->fetchColumn();
        return $count === 3;
    } catch (Throwable $e) {
        return false;
    }
}

function educational_video_catalog_ready(PDO $pdo): bool
{
    try {
        $count = (int)$pdo->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'educational_video_categories'
               AND COLUMN_NAME IN ('group_name', 'chapter_count')"
        )->fetchColumn();
        return $count === 2;
    } catch (Throwable $e) {
        return false;
    }
}

function educational_video_uploads_ready(PDO $pdo): bool
{
    try {
        $count = (int)$pdo->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'educational_videos'
               AND COLUMN_NAME IN ('video_path', 'video_mime', 'file_size')"
        )->fetchColumn();
        return $count === 3;
    } catch (Throwable $e) {
        return false;
    }
}

function educational_video_covers_ready(PDO $pdo): bool
{
    try {
        $count = (int)$pdo->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND ((TABLE_NAME = 'educational_video_categories' AND COLUMN_NAME = 'cover_path')
                 OR (TABLE_NAME = 'educational_videos' AND COLUMN_NAME = 'cover_path'))"
        )->fetchColumn();
        return $count === 2;
    } catch (Throwable $e) {
        return false;
    }
}

function educational_video_save_upload(array $file): array
{
    $fail = static fn(string $message): array => ['ok' => false, 'path' => '', 'mime' => '', 'size' => 0, 'error' => $message];
    $error = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error !== UPLOAD_ERR_OK) {
        return $fail(match ($error) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'حجم فایل از سقف آپلود سرور بیشتر است.',
            UPLOAD_ERR_PARTIAL => 'آپلود ویدیو کامل نشد؛ دوباره تلاش کنید.',
            UPLOAD_ERR_NO_FILE => 'فایلی انتخاب نشده است.',
            default => 'خطا در آپلود ویدیو (کد ' . $error . ').',
        });
    }
    if (!is_uploaded_file((string)($file['tmp_name'] ?? ''))) return $fail('فایل آپلودشده معتبر نیست.');

    $types = [
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
        'ogv' => 'video/ogg',
    ];
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0) return $fail('فایل ویدیو خالی است.');
    if ($size > 500 * 1024 * 1024) return $fail('حجم ویدیو نباید بیشتر از ۵۰۰ مگابایت باشد.');
    $extension = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    if (!isset($types[$extension])) return $fail('فرمت ویدیو مجاز نیست؛ فقط mp4، webm و ogv پشتیبانی می‌شوند.');

    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = $finfo ? (string)finfo_file($finfo, (string)$file['tmp_name']) : '';
        if ($finfo) finfo_close($finfo);
        if ($mime !== $types[$extension]) return $fail('محتوای فایل با فرمت ویدیوی انتخاب‌شده مطابقت ندارد.');
    }

    $relativeDirectory = 'assets/uploads/educational-videos';
    $absoluteDirectory = dirname(__DIR__) . '/' . $relativeDirectory;
    if (!is_dir($absoluteDirectory) && !@mkdir($absoluteDirectory, 0755, true) && !is_dir($absoluteDirectory)) {
        return $fail('پوشهٔ ذخیره‌سازی ویدیو ساخته نشد.');
    }
    if (!is_writable($absoluteDirectory)) return $fail('پوشهٔ ذخیره‌سازی ویدیو قابل نوشتن نیست.');

    $name = 'video_' . date('Ymd_His') . '_' . bin2hex(random_bytes(8)) . '.' . $extension;
    if (!move_uploaded_file((string)$file['tmp_name'], $absoluteDirectory . '/' . $name)) {
        return $fail('ذخیرهٔ ویدیو روی سرور ناموفق بود.');
    }
    return ['ok' => true, 'path' => $relativeDirectory . '/' . $name, 'mime' => $types[$extension], 'size' => $size, 'error' => ''];
}

function educational_video_save_cover_upload(array $file): array
{
    $fail = static fn(string $message): array => ['ok' => false, 'path' => '', 'size' => 0, 'error' => $message];
    $error = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error !== UPLOAD_ERR_OK) {
        return $fail(match ($error) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'حجم تصویر از سقف آپلود سرور بیشتر است.',
            UPLOAD_ERR_PARTIAL => 'آپلود تصویر کامل نشد؛ دوباره تلاش کنید.',
            UPLOAD_ERR_NO_FILE => 'تصویری انتخاب نشده است.',
            default => 'خطا در آپلود تصویر (کد ' . $error . ').',
        });
    }
    $temporaryPath = (string)($file['tmp_name'] ?? '');
    if ($temporaryPath === '' || !is_uploaded_file($temporaryPath)) return $fail('تصویر آپلودشده معتبر نیست.');

    $types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
    $extension = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    if (!isset($types[$extension])) return $fail('فرمت تصویر مجاز نیست؛ فقط jpg، png و webp پشتیبانی می‌شوند.');
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0) return $fail('فایل تصویر خالی است.');
    if ($size > 5 * 1024 * 1024) return $fail('حجم تصویر نباید بیشتر از ۵ مگابایت باشد.');

    $imageInfo = @getimagesize($temporaryPath);
    if ($imageInfo === false || ($imageInfo['mime'] ?? '') !== $types[$extension]) {
        return $fail('تصویر معتبر نیست یا محتوای آن با پسوند فایل مطابقت ندارد.');
    }
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = $finfo ? (string)finfo_file($finfo, $temporaryPath) : '';
        if ($finfo) finfo_close($finfo);
        if ($mime !== $types[$extension]) {
            return $fail('محتوای فایل، تصویر معتبری با فرمت انتخاب‌شده نیست.');
        }
    }

    $relativeDirectory = 'assets/uploads/educational-videos/covers';
    $absoluteDirectory = dirname(__DIR__) . '/' . $relativeDirectory;
    if (!is_dir($absoluteDirectory) && !@mkdir($absoluteDirectory, 0755, true) && !is_dir($absoluteDirectory)) {
        return $fail('پوشهٔ ذخیره‌سازی کاور ساخته نشد.');
    }
    if (!is_writable($absoluteDirectory)) return $fail('پوشهٔ ذخیره‌سازی کاور قابل نوشتن نیست.');

    $name = 'cover_' . date('Ymd_His') . '_' . bin2hex(random_bytes(8)) . '.' . $extension;
    if (!move_uploaded_file($temporaryPath, $absoluteDirectory . '/' . $name)) {
        return $fail('ذخیرهٔ کاور روی سرور ناموفق بود.');
    }
    return ['ok' => true, 'path' => $relativeDirectory . '/' . $name, 'size' => $size, 'error' => ''];
}

function educational_video_delete_file(?string $relativePath): void
{
    if (!$relativePath || !str_starts_with($relativePath, 'assets/uploads/educational-videos/') || str_contains($relativePath, '..')) return;
    $absolutePath = dirname(__DIR__) . '/' . $relativePath;
    if (is_file($absolutePath)) @unlink($absolutePath);
}

function virtual_class_user_has_unlocked(PDO $pdo, string $role, int $userId, int $studentId = 0): bool
{
    if (!educational_features_ready($pdo)) return false;

    if ($role === 'parent' && $studentId > 0) {
        $st = $pdo->prepare("
            SELECT COUNT(*)
            FROM class_students cs
            JOIN classes c ON c.id=cs.class_id AND c.is_active=1
            JOIN virtual_class_links v ON v.class_id=c.id AND v.is_unlocked=1
            WHERE cs.student_id=? AND cs.is_active=1
        ");
        $st->execute([$studentId]);
        return (int)$st->fetchColumn() > 0;
    }

    if ($role === 'teacher') {
        $st = $pdo->prepare("
            SELECT COUNT(*)
            FROM classes c
            JOIN teachers t ON t.id=c.teacher_id
            JOIN virtual_class_links v ON v.class_id=c.id AND v.is_unlocked=1
            WHERE c.is_active=1 AND t.user_id=?
        ");
        $st->execute([$userId]);
        return (int)$st->fetchColumn() > 0;
    }

    if ($role === 'secretary') {
        return (int)$pdo->query("
            SELECT COUNT(*)
            FROM classes c
            JOIN virtual_class_links v ON v.class_id=c.id AND v.is_unlocked=1
            WHERE c.is_active=1
        ")->fetchColumn() > 0;
    }

    return false;
}

function virtual_class_lock_badge(bool $locked): string
{
    if (!$locked) return '';

    return '<span class="virtual-class-lock-badge" aria-label="قفل است">'
        . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . '<rect x="5" y="10" width="14" height="11" rx="2"/><path d="M8 10V7a4 4 0 1 1 8 0v3"/>'
        . '</svg></span>';
}

function virtual_class_ui_assets(): string
{
    return <<<'HTML'
<style>
.virtual-class-lock-badge{position:absolute;z-index:5;top:-7px;left:-7px;width:25px;height:25px;display:grid;place-items:center;border:2px solid #fff;border-radius:50%;color:#fff;background:linear-gradient(145deg,#fb7185,#be123c);box-shadow:0 3px 10px #9f123966;pointer-events:none}
.virtual-class-lock-badge svg{width:12px;height:12px}
.teacher-shortcut-links a[data-virtual-class-entry]{position:relative}
.teacher-shortcut-links a .virtual-class-lock-badge svg{width:12px;height:12px;flex:none;opacity:1}
.virtual-class-coming-soon-backdrop{position:fixed;inset:0;z-index:100;display:grid;place-items:center;padding:20px;background:rgba(15,23,42,.58);backdrop-filter:blur(7px);opacity:0;transition:opacity .22s}
.virtual-class-coming-soon-backdrop[hidden]{display:none}
.virtual-class-coming-soon-backdrop.is-open{opacity:1}
.virtual-class-coming-soon-card{width:min(100%,360px);padding:27px 24px 22px;border:1px solid rgba(255,255,255,.55);border-radius:28px;background:linear-gradient(145deg,#fff,#f8faff);box-shadow:0 24px 80px #11182755;text-align:center;transform:translateY(14px) scale(.96);transition:transform .28s cubic-bezier(.2,.8,.2,1)}
.virtual-class-coming-soon-backdrop.is-open .virtual-class-coming-soon-card{transform:translateY(0) scale(1)}
.virtual-class-coming-soon-icon{width:72px;height:72px;margin:0 auto 15px;display:grid;place-items:center;border-radius:24px;color:#fff;background:linear-gradient(145deg,#34d399,#059669);box-shadow:0 12px 26px #10b98144}
.virtual-class-coming-soon-icon svg{width:35px;height:35px}
html.dark .virtual-class-coming-soon-card{border-color:#3f3f46;background:linear-gradient(145deg,#27272a,#18181b)}
@media(prefers-reduced-motion:reduce){.virtual-class-coming-soon-backdrop,.virtual-class-coming-soon-card{transition:none}}
</style>
<div id="virtualClassComingSoon" class="virtual-class-coming-soon-backdrop" hidden aria-hidden="true">
    <section class="virtual-class-coming-soon-card" role="dialog" aria-modal="true" aria-labelledby="virtualClassComingSoonTitle">
        <div class="virtual-class-coming-soon-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 8v4l2.5 2.5"/><circle cx="12" cy="12" r="9"/><path d="M5 3 3 5m16-2 2 2"/></svg>
        </div>
        <p class="text-xs font-bold text-emerald-600 mb-2">کلاس مجازی</p>
        <h2 id="virtualClassComingSoonTitle" class="text-xl font-black text-zinc-900 dark:text-white mb-2">بزودی...</h2>
        <p class="text-sm leading-7 text-zinc-500 dark:text-zinc-300 mb-5">این بخش هنوز فعال نشده است. به‌محض باز شدن دسترسی توسط مدیر، می‌توانید وارد کلاس شوید.</p>
        <button type="button" data-virtual-class-close class="w-full rounded-2xl bg-gradient-to-r from-emerald-500 to-teal-600 py-3 text-sm font-bold text-white shadow-lg shadow-emerald-500/20">متوجه شدم</button>
    </section>
</div>
<script>
(() => {
    const modal = document.getElementById('virtualClassComingSoon');
    if (!modal) return;
    let trigger = null;
    const open = element => {
        trigger = element;
        modal.hidden = false;
        requestAnimationFrame(() => modal.classList.add('is-open'));
        modal.setAttribute('aria-hidden', 'false');
        document.body.classList.add('overflow-hidden');
        modal.querySelector('[data-virtual-class-close]').focus();
    };
    const close = () => {
        modal.classList.remove('is-open');
        modal.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('overflow-hidden');
        window.setTimeout(() => { modal.hidden = true; }, 230);
        if (trigger) trigger.focus();
    };
    document.querySelectorAll('[data-virtual-class-entry][data-virtual-locked="1"]').forEach(link => {
        link.addEventListener('click', event => { event.preventDefault(); open(link); });
    });
    modal.addEventListener('click', event => {
        if (event.target === modal || event.target.closest('[data-virtual-class-close]')) close();
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && !modal.hidden) close();
    });
})();
</script>
HTML;
}

function aparat_embed_url(string $url): ?string
{
    $url = trim($url);
    if ($url === '') return null;

    if (strlen($url) > 4000) return null;
    if (strpos($url, '<') !== false) {
        if (!preg_match('~<script\b[^>]*\bsrc\s*=\s*(["\'])(.*?)\1[^>]*>~is', $url, $scriptMatch)) return null;
        $url = html_entity_decode($scriptMatch[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    $parts = parse_url($url);
    $host = strtolower(rtrim((string)($parts['host'] ?? ''), '.'));
    if (!in_array($host, ['aparat.com', 'www.aparat.com', 'aparat.ir', 'www.aparat.ir'], true)) return null;
    $path = (string)($parts['path'] ?? '');
    $hash = null;

    if (preg_match('#^/embed/([A-Za-z0-9_-]+)/?$#i', $path, $m)
        || preg_match('#^/video/video/embed/videohash/([A-Za-z0-9_-]+)(?:/vt/frame)?/?$#i', $path, $m)
        || preg_match('#^/v/([A-Za-z0-9_-]+)/?$#i', $path, $m)) {
        $hash = $m[1];
    }

    return $hash !== null
        ? 'https://www.aparat.com/video/video/embed/videohash/' . rawurlencode($hash) . '/vt/frame'
        : null;
}
