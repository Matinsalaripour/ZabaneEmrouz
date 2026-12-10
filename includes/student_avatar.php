<?php

const STUDENT_AVATAR_MAX_BYTES = 500 * 1024;
const STUDENT_AVATAR_MAX_DIMENSION = 1200;

function student_avatar_badge_html(?string $avatar, string $fullName, string $size = 'md'): string
{
    $sizeClasses = [
        'sm' => 'h-7 w-7 text-[10px]',
        'md' => 'h-9 w-9 text-xs',
        'lg' => 'h-12 w-12 text-sm',
    ][$size] ?? 'h-9 w-9 text-xs';

    $content = $avatar
        ? '<img src="' . e(rtrim(BASE_URL, '/') . '/assets/avatars/students/' . rawurlencode($avatar)) . '" alt="" loading="lazy" decoding="async" class="h-full w-full object-cover">'
        : '<span class="flex h-full w-full items-center justify-center font-medium text-blue-700 dark:text-blue-200">' . e(mb_substr($fullName, 0, 1)) . '</span>';

    return '<span aria-hidden="true" class="inline-flex shrink-0 items-center justify-center overflow-hidden rounded-full border border-blue-100 bg-blue-50 dark:border-zinc-600 dark:bg-zinc-700 ' . $sizeClasses . '">' . $content . '</span>';
}

function student_identity_html(?string $avatar, string $fullName, string $size = 'sm'): string
{
    return '<span class="inline-flex min-w-0 items-center gap-2 align-middle">'
        . student_avatar_badge_html($avatar, $fullName, $size)
        . '<span class="min-w-0">' . e($fullName) . '</span></span>';
}

function store_student_avatar_upload(array $file, string $uploadDir): string
{
    $error = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
        throw new RuntimeException('حجم تصویر نباید بیشتر از ۵۰۰ کیلوبایت باشد.');
    }
    if ($error !== UPLOAD_ERR_OK) {
        throw new RuntimeException('بارگذاری تصویر با خطا مواجه شد.');
    }

    $temporaryPath = (string)($file['tmp_name'] ?? '');
    if ($temporaryPath === '' || !is_uploaded_file($temporaryPath)) {
        throw new RuntimeException('فایل بارگذاری‌شده معتبر نیست.');
    }

    $fileSize = filesize($temporaryPath);
    if ($fileSize === false || $fileSize === 0) {
        throw new RuntimeException('فایل تصویر خالی یا نامعتبر است.');
    }
    if ($fileSize > STUDENT_AVATAR_MAX_BYTES) {
        throw new RuntimeException('حجم تصویر نباید بیشتر از ۵۰۰ کیلوبایت باشد.');
    }

    $imageInfo = getimagesize($temporaryPath);
    if ($imageInfo === false) {
        throw new RuntimeException('فایل انتخاب‌شده تصویر معتبر نیست.');
    }

    $extensionsByMime = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];
    $mime = $imageInfo['mime'] ?? '';
    if (!isset($extensionsByMime[$mime])) {
        throw new RuntimeException('فرمت مجاز تصویر فقط JPG، PNG یا WebP است.');
    }

    $width = (int)($imageInfo[0] ?? 0);
    $height = (int)($imageInfo[1] ?? 0);
    if ($width < 1 || $height < 1 || $width > STUDENT_AVATAR_MAX_DIMENSION || $height > STUDENT_AVATAR_MAX_DIMENSION) {
        throw new RuntimeException('ابعاد تصویر نباید از ۱۲۰۰ در ۱۲۰۰ پیکسل بیشتر باشد.');
    }

    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
        throw new RuntimeException('ساخت پوشهٔ ذخیرهٔ تصویر با خطا مواجه شد.');
    }

    $fileName = 'avatar_' . bin2hex(random_bytes(16)) . '.' . $extensionsByMime[$mime];
    if (!move_uploaded_file($temporaryPath, $uploadDir . $fileName)) {
        throw new RuntimeException('ذخیره‌سازی تصویر با خطا مواجه شد.');
    }

    return $fileName;
}
