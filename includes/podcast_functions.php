<?php
// =====================================================================
// includes/podcast_functions.php
// منطق مشترک پادکست: آماده‌بودن جداول، آپلود امن صوت/کاور، پخش (stream) با
// پشتیبانی از Range (لازم برای جلو/عقب‌کردن در پلیر و iOS)، و کمک‌تابع‌ها.
// =====================================================================

const PODCAST_AUDIO_DIR = 'assets/uploads/podcast/audio';
const PODCAST_COVER_DIR = 'assets/uploads/podcast/covers';

/** حداکثر حجم فایل صوتی (بایت). هاست شما ممکن است کمتر مجاز کند؛ راهنمای README را ببینید. */
const PODCAST_MAX_AUDIO_BYTES = 200 * 1024 * 1024;
const PODCAST_MAX_COVER_BYTES = 5 * 1024 * 1024;

/** پسوند مجاز ← MIME نهایی که برای پخش ارسال می‌شود */
const PODCAST_AUDIO_TYPES = [
    'mp3'  => 'audio/mpeg',
    'm4a'  => 'audio/mp4',
    'aac'  => 'audio/aac',
    'wav'  => 'audio/wav',
    'ogg'  => 'audio/ogg',
    'oga'  => 'audio/ogg',
    'opus' => 'audio/ogg',
    'flac' => 'audio/flac',
];
const PODCAST_COVER_TYPES = [
    'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
];

/** آیا جدول‌های پادکست ساخته شده‌اند؟ (بعد از اجرای migration شماره‌ی ۸) */
function podcast_ready(PDO $pdo): bool
{
    static $ready = null;
    if ($ready !== null) return $ready;
    try {
        $n = (int)$pdo->query(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('podcast_categories','podcast_episodes')"
        )->fetchColumn();
        $ready = ($n === 2);
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}

function podcast_plus_ready(PDO $pdo): bool
{
    static $ready = null;
    if ($ready !== null) return $ready;
    try {
        $st = $pdo->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'podcast_episodes'
               AND COLUMN_NAME IN ('is_plus', 'plus_level')"
        );
        $ready = (int)$st->fetchColumn() === 2;
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}

function podcast_chapters_ready(PDO $pdo): bool
{
    static $ready = null;
    if ($ready !== null) return $ready;
    try {
        $st = $pdo->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND ((TABLE_NAME = 'podcast_categories' AND COLUMN_NAME = 'chapter_count')
                 OR (TABLE_NAME = 'podcast_episodes' AND COLUMN_NAME = 'chapter_number'))"
        );
        $ready = (int)$st->fetchColumn() === 2;
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}

/** مسیر فیزیکی ریشه‌ی سایت (پوشه‌ی بالاتر از includes) */
function podcast_root(): string
{
    return realpath(__DIR__ . '/..') ?: (__DIR__ . '/..');
}

/** پوشه را (در صورت نبود) می‌سازد و یک .htaccess امن داخلش می‌گذارد */
function podcast_ensure_dir(string $relDir): string
{
    $abs = podcast_root() . '/' . $relDir;
    if (!is_dir($abs)) {
        @mkdir($abs, 0755, true);
    }
    return $abs;
}

/**
 * ذخیره‌ی یک فایل آپلودشده با اعتبارسنجی «واقعی» (پسوند + محتوا).
 * @param array  $file       عنصر $_FILES[...]
 * @param string $kind       'audio' | 'cover'
 * @return array ['ok'=>bool, 'path'=>string(relative), 'size'=>int, 'error'=>string]
 */
function podcast_save_upload(array $file, string $kind): array
{
    $fail = fn(string $m) => ['ok' => false, 'path' => '', 'size' => 0, 'error' => $m];

    $err = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($err !== UPLOAD_ERR_OK) {
        return $fail(match ($err) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'حجم فایل از حد مجاز سرور بیشتر است. (سقف آپلود هاست را در MultiPHP INI Editor افزایش دهید: upload_max_filesize و post_max_size)',
            UPLOAD_ERR_PARTIAL   => 'آپلود ناقص انجام شد؛ دوباره تلاش کنید.',
            UPLOAD_ERR_NO_FILE   => 'فایلی انتخاب نشده است.',
            default              => 'خطا در آپلود فایل (کد ' . (int)$err . ').',
        });
    }
    if (!is_uploaded_file($file['tmp_name'])) {
        return $fail('فایل آپلودشده معتبر نیست.');
    }

    $isAudio = ($kind === 'audio');
    $types   = $isAudio ? PODCAST_AUDIO_TYPES : PODCAST_COVER_TYPES;
    $maxSize = $isAudio ? PODCAST_MAX_AUDIO_BYTES : PODCAST_MAX_COVER_BYTES;
    $relDir  = $isAudio ? PODCAST_AUDIO_DIR : PODCAST_COVER_DIR;

    $size = (int)($file['size'] ?? 0);
    if ($size <= 0) return $fail('فایل خالی است.');
    if ($size > $maxSize) {
        return $fail('حجم فایل بیش از حد مجاز است (حداکثر ' . round($maxSize / 1048576) . ' مگابایت).');
    }

    $ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    if (!isset($types[$ext])) {
        return $fail($isAudio
            ? 'فرمت صوتی مجاز نیست. فرمت‌های مجاز: ' . implode('، ', array_keys(PODCAST_AUDIO_TYPES))
            : 'فرمت تصویر مجاز نیست. فرمت‌های مجاز: jpg، png، webp');
    }

    // بررسی محتوای واقعی فایل (نه فقط پسوند)
    if (function_exists('finfo_open')) {
        $fi   = finfo_open(FILEINFO_MIME_TYPE);
        $mime = $fi ? (string)finfo_file($fi, $file['tmp_name']) : '';
        if ($fi) finfo_close($fi);
        if ($isAudio) {
            // finfo برای صوت‌ها بسته به نسخه‌ی libmagic اسم‌های متفاوتی برمی‌گرداند
            $okMime = str_starts_with($mime, 'audio/') || in_array($mime, ['video/mp4', 'video/x-m4a', 'application/ogg', 'video/ogg', 'application/octet-stream'], true);
            if (!$okMime) return $fail('محتوای فایل، صوتی نیست.');
        } else {
            if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
                return $fail('محتوای فایل، تصویر معتبر نیست.');
            }
            if (@getimagesize($file['tmp_name']) === false) {
                return $fail('تصویر معتبر نیست یا آسیب دیده است.');
            }
        }
    }

    $absDir = podcast_ensure_dir($relDir);
    if (!is_dir($absDir) || !is_writable($absDir)) {
        return $fail('پوشه‌ی ذخیره‌سازی قابل نوشتن نیست: ' . $relDir . ' (سطح دسترسی را روی 755 یا 775 بگذارید).');
    }

    $name = ($isAudio ? 'ep_' : 'cv_') . date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $absDir . '/' . $name)) {
        return $fail('ذخیره‌ی فایل روی سرور ناموفق بود.');
    }

    return ['ok' => true, 'path' => $relDir . '/' . $name, 'size' => $size, 'error' => ''];
}

/** حذف امن یک فایل پادکست (فقط داخل پوشه‌های خودِ پادکست) */
function podcast_delete_file(?string $relPath): void
{
    if (!$relPath) return;
    if (!str_starts_with($relPath, 'assets/uploads/podcast/')) return; // محافظ در برابر مسیرهای دلخواه
    if (str_contains($relPath, '..')) return;
    $abs = podcast_root() . '/' . $relPath;
    if (is_file($abs)) @unlink($abs);
}

/** «۱۲:۰۵» یا «۱:۰۲:۰۵» از ثانیه */
function podcast_fmt_duration(int $sec): string
{
    if ($sec <= 0) return '—';
    $h = intdiv($sec, 3600);
    $m = intdiv($sec % 3600, 60);
    $s = $sec % 60;
    return $h > 0 ? sprintf('%d:%02d:%02d', $h, $m, $s) : sprintf('%d:%02d', $m, $s);
}

/** رنگ‌های گرادیان پیش‌فرض برای دسته/اپیزود بدون کاور (بر اساس id، ثابت و زیبا) */
function podcast_gradient(int $seed): string
{
    $g = [
        'from-violet-500 to-fuchsia-600', 'from-sky-500 to-indigo-600', 'from-emerald-500 to-teal-600',
        'from-orange-500 to-rose-600',    'from-pink-500 to-purple-600', 'from-amber-500 to-orange-600',
        'from-cyan-500 to-blue-600',      'from-lime-500 to-green-600',
    ];
    return $g[abs($seed) % count($g)];
}

/**
 * پخش فایل صوتی با پشتیبانی کامل از HTTP Range (لازم برای seek در مرورگرها و iOS).
 * فایل‌ها مستقیماً از URL باز نمی‌شوند؛ از طریق این تابع (بعد از چک نقش) پخش می‌شوند.
 */
function podcast_stream_file(string $absPath, string $mime, string $downloadName = ''): void
{
    if (!is_file($absPath) || !is_readable($absPath)) {
        http_response_code(404);
        exit('Not found');
    }
    // session lock را آزاد کن تا پخش طولانی، بقیه‌ی درخواست‌های کاربر را قفل نکند
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    while (ob_get_level() > 0) ob_end_clean();

    $size  = filesize($absPath);
    $start = 0;
    $end   = $size - 1;

    header('Content-Type: ' . $mime);
    header('Accept-Ranges: bytes');
    header('Cache-Control: private, max-age=3600');
    header('X-Content-Type-Options: nosniff');
    if ($downloadName !== '') {
        header('Content-Disposition: inline; filename="' . rawurlencode($downloadName) . '"');
    }

    if (isset($_SERVER['HTTP_RANGE'])) {
        if (!preg_match('/^bytes=(\d*)-(\d*)$/', trim($_SERVER['HTTP_RANGE']), $m) || ($m[1] === '' && $m[2] === '')) {
            http_response_code(416);
            header("Content-Range: bytes */$size");
            exit;
        }
        if ($m[1] === '') {                 // «آخرین N بایت»
            $start = max(0, $size - (int)$m[2]);
        } else {
            $start = (int)$m[1];
            if ($m[2] !== '') $end = min((int)$m[2], $size - 1);
        }
        if ($start > $end || $start >= $size) {
            http_response_code(416);
            header("Content-Range: bytes */$size");
            exit;
        }
        http_response_code(206);
        header("Content-Range: bytes $start-$end/$size");
    }

    $length = $end - $start + 1;
    header('Content-Length: ' . $length);

    $fp = fopen($absPath, 'rb');
    if ($fp === false) { http_response_code(500); exit; }
    fseek($fp, $start);
    $left = $length;
    while ($left > 0 && !feof($fp)) {
        $chunk = fread($fp, min(8192 * 16, $left));
        if ($chunk === false) break;
        echo $chunk;
        $left -= strlen($chunk);
        if (connection_aborted()) break;
    }
    fclose($fp);
    exit;
}
