<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/leitner.php';
require_once __DIR__ . '/../includes/quiz.php';
require_once __DIR__ . '/../includes/podcast_functions.php';
require_once __DIR__ . '/../includes/export_xlsx.php';
require_role(['admin']);

function content_export_error(string $message, int $status): void
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=UTF-8');
    exit($message);
}

function content_export_podcast_asset(string $relativePath, array $allowedExtensions): array
{
    $prefix = 'assets/uploads/podcast/';
    if (!str_starts_with($relativePath, $prefix) || str_contains($relativePath, '..')) {
        throw new RuntimeException('مسیر یکی از فایل‌های پادکست معتبر نیست.');
    }

    $root = realpath(podcast_root() . '/assets/uploads/podcast');
    $absolutePath = realpath(podcast_root() . '/' . $relativePath);
    if ($root === false || $absolutePath === false
        || !str_starts_with($absolutePath, $root . DIRECTORY_SEPARATOR)
        || !is_file($absolutePath) || !is_readable($absolutePath)) {
        throw new RuntimeException('یکی از فایل‌های ثبت‌شده‌ی پادکست در دسترس نیست؛ خروجی ناقص ساخته نشد.');
    }

    $extension = strtolower(pathinfo($absolutePath, PATHINFO_EXTENSION));
    if (!isset($allowedExtensions[$extension])) {
        throw new RuntimeException('پسوند یکی از فایل‌های پادکست پشتیبانی نمی‌شود.');
    }

    return [$absolutePath, $extension];
}

function content_export_csv_text(array $rows): string
{
    $stream = fopen('php://temp', 'w+');
    if ($stream === false) {
        throw new RuntimeException('ساخت فهرست محتوای پادکست ناموفق بود.');
    }

    fwrite($stream, "\xEF\xBB\xBF");
    foreach ($rows as $row) {
        foreach ($row as &$value) {
            if (is_string($value) && preg_match('/^\s*[=+\-@]/u', $value)) {
                $value = "'" . $value;
            }
        }
        unset($value);
        if (fputcsv($stream, $row) === false) {
            fclose($stream);
            throw new RuntimeException('ساخت فهرست محتوای پادکست ناموفق بود.');
        }
    }
    rewind($stream);
    $csv = stream_get_contents($stream);
    fclose($stream);
    if ($csv === false) {
        throw new RuntimeException('ساخت فهرست محتوای پادکست ناموفق بود.');
    }
    return $csv;
}

function content_export_send_podcast_zip(PDO $pdo): void
{
    if (!podcast_ready($pdo)) {
        content_export_error('جداول پادکست روی پایگاه‌داده ساخته نشده‌اند.', 503);
    }
    if (!class_exists(ZipArchive::class)) {
        content_export_error('امکان ساخت فایل ZIP روی این سرور فعال نیست.', 503);
    }

    $categoryColumns = array_column($pdo->query('SHOW COLUMNS FROM podcast_categories')->fetchAll(), 'Field');
    $categoryFields = ['id', 'name', 'cover_path'];
    if (in_array('group_name', $categoryColumns, true)) {
        $categoryFields[] = 'group_name';
    }
    $categories = $pdo->query('SELECT ' . implode(', ', array_map(
        static fn(string $field): string => '`' . $field . '`',
        $categoryFields
    )) . ' FROM podcast_categories ORDER BY sort_order, name')->fetchAll();
    $episodeColumns = array_column($pdo->query('SHOW COLUMNS FROM podcast_episodes')->fetchAll(), 'Field');
    $episodeFields = ['id', 'category_id', 'title', 'description', 'audio_path', 'cover_path', 'duration_seconds'];
    foreach (['lyrics', 'chapter_number', 'is_plus', 'plus_level', 'is_published'] as $optionalField) {
        if (in_array($optionalField, $episodeColumns, true)) {
            $episodeFields[] = $optionalField;
        }
    }
    $episodeOrder = in_array('sort_order', $episodeColumns, true) ? 'e.sort_order, e.id' : 'e.id';
    $selectFields = array_map(static fn(string $field): string => 'e.`' . $field . '`', $episodeFields);
    $episodes = $pdo->query('SELECT ' . implode(', ', $selectFields)
        . ' FROM podcast_episodes e LEFT JOIN podcast_categories c ON c.id = e.category_id'
        . ' ORDER BY c.sort_order, c.name, ' . $episodeOrder)->fetchAll();
    $categoryById = [];
    foreach ($categories as $category) {
        $categoryById[(int)$category['id']] = $category;
    }

    $temporaryPath = tempnam(sys_get_temp_dir(), 'ze-podcast-');
    if ($temporaryPath === false) {
        content_export_error('ساخت فایل موقت خروجی پادکست ناموفق بود.', 500);
    }
    $zip = new ZipArchive();
    if ($zip->open($temporaryPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        @unlink($temporaryPath);
        content_export_error('ساخت فایل ZIP پادکست ناموفق بود.', 500);
    }

    $archiveOpen = true;
    $exportError = null;
    try {
        $catalog = [['شناسه', 'عنوان', 'دسته', 'گروه دسته', 'توضیحات', 'متن پادکست', 'مدت (ثانیه)', 'شماره درس', 'پادکست پلاس', 'سطح پلاس', 'منتشرشده', 'فایل صوتی', 'کاور اپیزود', 'کاور دسته']];
        $categoryCatalog = [['شناسه دسته', 'عنوان دسته', 'گروه', 'کاور']];
        $categoryCoverEntries = [];
        foreach ($categories as $category) {
            $categoryCoverEntry = '';
            if (!empty($category['cover_path'])) {
                [$coverPath, $coverExtension] = content_export_podcast_asset((string)$category['cover_path'], PODCAST_COVER_TYPES);
                $categoryCoverEntry = 'category-covers/' . (int)$category['id'] . '.' . $coverExtension;
                if (!$zip->addFile($coverPath, $categoryCoverEntry)) {
                    throw new RuntimeException('افزودن کاور دسته‌بندی به خروجی ناموفق بود.');
                }
            }
            $categoryCoverEntries[(int)$category['id']] = $categoryCoverEntry;
            $categoryCatalog[] = [
                (int)$category['id'],
                $category['name'],
                $category['group_name'] ?? '',
                $categoryCoverEntry,
            ];
        }

        foreach ($episodes as $episode) {
            $episodeId = (int)$episode['id'];
            [$audioPath, $audioExtension] = content_export_podcast_asset((string)$episode['audio_path'], PODCAST_AUDIO_TYPES);
            $audioEntry = 'audio/' . $episodeId . '.' . $audioExtension;
            if (!$zip->addFile($audioPath, $audioEntry)) {
                throw new RuntimeException('افزودن فایل صوتی به خروجی ناموفق بود.');
            }

            $episodeCoverEntry = '';
            if (!empty($episode['cover_path'])) {
                [$coverPath, $coverExtension] = content_export_podcast_asset((string)$episode['cover_path'], PODCAST_COVER_TYPES);
                $episodeCoverEntry = 'episode-covers/' . $episodeId . '.' . $coverExtension;
                if (!$zip->addFile($coverPath, $episodeCoverEntry)) {
                    throw new RuntimeException('افزودن کاور اپیزود به خروجی ناموفق بود.');
                }
            }

            $category = $categoryById[(int)($episode['category_id'] ?? 0)] ?? null;
            $categoryCoverEntry = $category ? ($categoryCoverEntries[(int)$category['id']] ?? '') : '';

            $catalog[] = [
                $episodeId,
                $episode['title'],
                $category['name'] ?? '',
                $category['group_name'] ?? '',
                $episode['description'] ?? '',
                $episode['lyrics'] ?? '',
                $episode['duration_seconds'] ?? 0,
                $episode['chapter_number'] ?? '',
                !empty($episode['is_plus']) ? 'بله' : 'خیر',
                $episode['plus_level'] ?? '',
                !isset($episode['is_published']) || !empty($episode['is_published']) ? 'بله' : 'خیر',
                $audioEntry,
                $episodeCoverEntry,
                $categoryCoverEntry,
            ];
        }

        if (!$zip->addFromString('catalog.csv', content_export_csv_text($catalog))) {
            throw new RuntimeException('افزودن فهرست پادکست‌ها به خروجی ناموفق بود.');
        }
        if (!$zip->addFromString('categories.csv', content_export_csv_text($categoryCatalog))) {
            throw new RuntimeException('افزودن فهرست دسته‌بندی پادکست‌ها به خروجی ناموفق بود.');
        }
        if (!$zip->close()) {
            $archiveOpen = false;
            throw new RuntimeException('ذخیره‌سازی فایل ZIP پادکست ناموفق بود.');
        }
        $archiveOpen = false;

        $size = filesize($temporaryPath);
        if ($size === false) {
            throw new RuntimeException('خواندن فایل ZIP ساخته‌شده ناموفق بود.');
        }
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="podcast_content_' . date('Ymd') . '.zip"');
        header('Content-Length: ' . $size);
        header('X-Content-Type-Options: nosniff');
        readfile($temporaryPath);
    } catch (RuntimeException $error) {
        if ($archiveOpen) {
            $zip->close();
            $archiveOpen = false;
        }
        $exportError = $error->getMessage();
    } finally {
        @unlink($temporaryPath);
    }

    if ($exportError !== null) {
        content_export_error($exportError, 500);
    }
    exit;
}

$type = (string)($_GET['type'] ?? '');
if (!in_array($type, ['leitner', 'quiz', 'podcast'], true)) {
    content_export_error('نوع خروجی معتبر نیست.', 400);
}

if ($type === 'podcast') {
    content_export_send_podcast_zip($pdo);
}

if ($type === 'leitner') {
    if (!leitner_ready($pdo)) {
        content_export_error('جدول محتوای جعبه‌ی لایتنر در دسترس نیست.', 503);
    }

    $availableColumns = array_column($pdo->query('SHOW COLUMNS FROM leitner_words')->fetchAll(), 'Field');
    $fields = [
        'word' => 'کلمه',
        'phonetic' => 'فونتیک',
        'meaning' => 'معنی',
        'sentence' => 'جمله',
        'sentence_fa' => 'معنی جمله',
        'lesson' => 'درس',
        'synonym' => 'مترادف',
        'antonym' => 'متضاد',
        'definition' => 'تعریف',
    ];
    foreach (array_keys($fields) as $field) {
        if (!in_array($field, $availableColumns, true)) {
            unset($fields[$field]);
        }
    }
    $selectFields = array_map(static fn(string $field): string => 'w.`' . $field . '`', array_keys($fields));
    $rows = [['گروه', 'کتاب', ...array_values($fields)]];
    $statement = $pdo->query('SELECT g.name AS group_name, b.title AS book_title, ' . implode(', ', $selectFields)
        . ' FROM leitner_words w JOIN leitner_books b ON b.id = w.book_id'
        . ' JOIN leitner_groups g ON g.id = b.group_id'
        . ' ORDER BY g.sort_order, g.name, b.sort_order, b.title, w.sort_order, w.id');
    foreach ($statement as $row) {
        $values = [$row['group_name'], $row['book_title']];
        foreach (array_keys($fields) as $field) {
            $values[] = $row[$field] ?? '';
        }
        $rows[] = $values;
    }

    try {
        export_xlsx_download('leitner_content_' . date('Ymd') . '.xlsx', 'Leitner', $rows);
    } catch (RuntimeException $error) {
        content_export_error($error->getMessage(), 500);
    }
}

if (!quiz_ready($pdo)) {
    content_export_error('جدول محتوای آزمون تستی در دسترس نیست.', 503);
}
$rows = [['گروه', 'کتاب', 'درس', 'صفحه', 'سؤال', 'گزینه ۱', 'گزینه ۲', 'گزینه ۳', 'گزینه ۴', 'پاسخ صحیح', 'توضیح']];
$statement = $pdo->query("
    SELECT g.name AS group_name, b.title AS book_title, q.lesson, q.page, q.question,
           q.opt1, q.opt2, q.opt3, q.opt4, q.correct, q.explanation
    FROM quiz_questions q
    JOIN leitner_books b ON b.id = q.book_id
    JOIN leitner_groups g ON g.id = b.group_id
    ORDER BY g.sort_order, g.name, b.sort_order, b.title, q.lesson, q.page, q.sort_order, q.id
");
foreach ($statement as $row) {
    $rows[] = [
        $row['group_name'], $row['book_title'], $row['lesson'] ?? '', $row['page'] ?? '',
        $row['question'], $row['opt1'], $row['opt2'], $row['opt3'], $row['opt4'],
        $row['correct'], $row['explanation'] ?? '',
    ];
}

try {
    export_xlsx_download('quiz_content_' . date('Ymd') . '.xlsx', 'Quiz', $rows);
} catch (RuntimeException $error) {
    content_export_error($error->getMessage(), 500);
}
