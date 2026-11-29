<?php
require_once __DIR__ . '/../config.php';
require_role(['admin', 'secretary']);

$settings = get_settings();
$appName  = $settings['app_name'] ?? 'آموزشگاه زبان';

$flash = ''; $errors = [];

$avatarUploadDir = __DIR__ . '/../assets/avatars/students/';
$avatarUploadUrl = '../assets/avatars/students/'; // مسیر نمایش در HTML

// =====================================================
// ایجاد / ویرایش دانش‌آموز (+ آپلود آواتار)
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_student') {
    $id          = (int)($_POST['id'] ?? 0);
    $isNewStudent = ($id === 0);
    $fullName    = trim($_POST['full_name'] ?? '');
    $firstNameEn = trim($_POST['first_name_en'] ?? '');
    $lastNameEn  = trim($_POST['last_name_en'] ?? '');
    $nationalCode= trim($_POST['national_code'] ?? '');
    $birthDate   = $_POST['birth_date'] ?: null;
    $studentPhone= trim($_POST['student_phone'] ?? '');
    $homePhone   = preg_replace('/\D+/', '', strtr((string)($_POST['home_phone'] ?? ''), ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9']));   // تلفن ثابت (فقط رقم)
    $removeAvatar= ($_POST['remove_avatar'] ?? '0') === '1';

    $parentName     = trim($_POST['parent_full_name'] ?? '');
    $fatherPhone    = trim($_POST['father_phone'] ?? '');
    $motherPhone    = trim($_POST['mother_phone'] ?? '');
    $parentUsername = trim($_POST['parent_username'] ?? '');
    $parentPassword = trim($_POST['parent_password'] ?? '123456');
    if ($parentPassword === '') $parentPassword = '123456';
    // شناسه‌ی ولیِ از قبل مرتبط با این دانش‌آموز (اگر ویرایش است و ولی
    // داشته) — از یک فیلد مخفی در فرم می‌آید. رفع باگ: پیش از این، ولیِ
    // موجود همیشه بر اساس «نام کاربری تایپ‌شده‌ی جدید» جستجو می‌شد؛ اگر
    // مدیر نام کاربری ولی را تغییر می‌داد، هیچ رکوردی با آن username پیدا
    // نمی‌شد و به‌جای بروزرسانی، یک حساب ولیِ کاملاً جدید ساخته می‌شد (که
    // باعث می‌شد دانش‌آموز انگار یک ولی/رکورد تکراری جدید پیدا کند). حالا
    // به‌جای جستجو بر اساس username، مستقیماً از همین شناسه استفاده می‌شود.
    $existingParentUserId = (int)($_POST['existing_parent_user_id'] ?? 0);

    // --- Validation (همه چیز قبل از هر عملیات DB) ---
    if ($fullName === '') {
        $errors[] = 'نام دانش‌آموز الزامی است.';
    }
    if (!$birthDate) {
        $errors[] = 'تاریخ تولد دانش‌آموز الزامی است.';
    }

    // اگر یکی از فیلدهای ولی پر شده، هر دو الزامی هستند
    $hasParentData = ($parentName !== '' || $parentUsername !== '');
    if ($hasParentData) {
        if ($parentName === '') {
            $errors[] = 'نام ولی الزامی است.';
        }
        if ($parentUsername === '') {
            $errors[] = 'نام کاربری ولی الزامی است.';
        } elseif (!ctype_digit($parentUsername)) {
            $errors[] = 'نام کاربری ولی باید فقط عدد باشد (مثلاً شماره موبایل).';
        } else {
            // بررسی یکتا بودن نام کاربری با در نظر گرفتن حالت خواهر/برادر:
            // اگر این نام کاربری قبلاً برای یک «ولی» دیگر ثبت شده باشد،
            // دیگر خطا نمی‌دهیم — چون این دقیقاً همان سناریوی معمول است
            // که مدیر می‌خواهد چند فرزند را زیر یک حساب ولی (با یک نام
            // کاربری مشترک) ثبت کند. در این حالت حساب ولیِ موجود به‌جای
            // خطا، به همین دانش‌آموز هم متصل می‌شود (پایین‌تر در بخش
            // ذخیره‌سازی). خطا فقط زمانی داده می‌شود که این نام کاربری
            // متعلق به یک نقش غیر از «ولی» باشد (مثلاً مدیر یا معلم)،
            // چون آنجا واقعاً یک تداخل واقعی است.
            $dupStmt = $pdo->prepare("SELECT id, role FROM users WHERE username=? LIMIT 1");
            $dupStmt->execute([$parentUsername]);
            $dupUser = $dupStmt->fetch();
            if ($dupUser && (int)$dupUser['id'] !== $existingParentUserId && $dupUser['role'] !== 'parent') {
                $errors[] = 'این نام کاربری قبلاً برای یک کاربر غیرِ ولی (مدیر/معلم/منشی) ثبت شده است.';
            }
        }
    }

    // آواتار فعلی
    $currentAvatar = null;
    if ($id > 0) {
        $stmt = $pdo->prepare("SELECT avatar FROM students WHERE id=?");
        $stmt->execute([$id]);
        $currentAvatar = $stmt->fetchColumn() ?: null;
    }
    $avatar = $currentAvatar;

    if ($removeAvatar) {
        $avatar = null;
    }

    // آپلود فایل
    if (!$errors && !empty($_FILES['avatar_file']['name']) && $_FILES['avatar_file']['error'] !== UPLOAD_ERR_NO_FILE) {
        $file = $_FILES['avatar_file'];
        if ($file['error'] !== UPLOAD_ERR_OK) {
            $errors[] = 'خطا در آپلود تصویر آواتار.';
        } elseif ($file['size'] > 2 * 1024 * 1024) {
            $errors[] = 'حجم تصویر آواتار نباید بیشتر از ۲ مگابایت باشد.';
        } else {
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            $allowedExt  = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
            $allowedMime = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime  = finfo_file($finfo, $file['tmp_name']);
            finfo_close($finfo);
            if (!in_array($ext, $allowedExt, true) || !in_array($mime, $allowedMime, true)) {
                $errors[] = 'فرمت تصویر مجاز نیست. (jpg, png, webp, gif)';
            } else {
                if (!is_dir($avatarUploadDir)) mkdir($avatarUploadDir, 0755, true);
                $newFileName = 'avatar_' . bin2hex(random_bytes(8)) . '.' . $ext;
                if (move_uploaded_file($file['tmp_name'], $avatarUploadDir . $newFileName)) {
                    if ($currentAvatar && is_file($avatarUploadDir . $currentAvatar)) {
                        @unlink($avatarUploadDir . $currentAvatar);
                    }
                    $avatar = $newFileName;
                } else {
                    $errors[] = 'ذخیره‌سازی فایل آواتار با خطا مواجه شد.';
                }
            }
        }
    } elseif ($removeAvatar && $currentAvatar && is_file($avatarUploadDir . $currentAvatar)) {
        @unlink($avatarUploadDir . $currentAvatar);
    }

    if (!$errors) {
        try {
            $pdo->beginTransaction();

            // ذخیره دانش‌آموز
            if ($id > 0) {
                $pdo->prepare("UPDATE students SET full_name=?, first_name_en=?, last_name_en=?, national_code=?, birth_date=?, phone=?, avatar=? WHERE id=?")
                    ->execute([$fullName, $firstNameEn ?: null, $lastNameEn ?: null, $nationalCode ?: null, $birthDate, $studentPhone ?: null, $avatar, $id]);
                $studentId = $id;
            } else {
                $pdo->prepare("INSERT INTO students (full_name, first_name_en, last_name_en, national_code, birth_date, phone, avatar) VALUES (?,?,?,?,?,?,?)")
                    ->execute([$fullName, $firstNameEn ?: null, $lastNameEn ?: null, $nationalCode ?: null, $birthDate, $studentPhone ?: null, $avatar]);
                $studentId = (int)$pdo->lastInsertId();
            }
            // تلفن ثابت (ستون home_phone با migration 9 ساخته می‌شود؛ قبل از آن ذخیره‌ی بقیه‌ی فیلدها را خراب نکند)
            try {
                $pdo->prepare("UPDATE students SET home_phone=? WHERE id=?")->execute([$homePhone !== '' ? mb_substr($homePhone, 0, 20) : null, $studentId]);
            } catch (Throwable $e) { /* migration 9 هنوز اجرا نشده */ }

            // ذخیره ولی (اگر اطلاعات کامل داده شده)
            //
            // رفع باگ «تغییر نام کاربری ولی باعث ساخته‌شدن دانش‌آموز/ولی
            // تکراری می‌شد»: به‌جای جستجوی ولیِ موجود بر اساس نام کاربریِ
            // تازه‌تایپ‌شده (که وقتی نام کاربری عوض می‌شد چیزی پیدا
            // نمی‌کرد)، ابتدا از شناسه‌ی واقعی ولیِ از پیش مرتبط با همین
            // دانش‌آموز (existing_parent_user_id، که از فرم می‌آید) استفاده
            // می‌شود. فقط وقتی چنین شناسه‌ای در کار نباشد (یعنی این
            // دانش‌آموز واقعاً ولیِ ثبت‌شده‌ای نداشته)، جستجوی احتیاطی بر
            // اساس username انجام می‌شود تا از ساخت حساب کاملاً تکراری
            // جلوگیری شود؛ در غیر این صورت حساب ولیِ جدید ساخته می‌شود.
            if ($hasParentData) {
                $existing = null;
                if ($existingParentUserId > 0) {
                    $stmt = $pdo->prepare("SELECT id, username FROM users WHERE id=? AND role='parent'");
                    $stmt->execute([$existingParentUserId]);
                    $existing = $stmt->fetch();
                }

                // رفع باگ «ادغام خواهر/برادر هنگام ویرایش»: اگر این دانش‌آموز از
                // قبل ولیِ خودش را داشت (existing پیدا شد)، ولی مدیر الان یک
                // نام کاربریِ متفاوت تایپ کرده — یعنی می‌خواهد این دانش‌آموز را
                // به یک حساب ولیِ دیگر (مثلاً حساب برادر/خواهرش) وصل/ادغام کند.
                // در این حالت نباید سعی کنیم نام کاربریِ رکورد قدیمیِ خودش را
                // به نام کاربریِ تازه تغییر دهیم (چون اگر آن نام کاربری قبلاً
                // متعلق به یک ولیِ دیگر باشد، این تغییر نام باعث خطای
                // «Duplicate entry ... for key users.username» می‌شود). به‌جای
                // آن، باید ببینیم آیا نام کاربریِ تازه از قبل متعلق به یک ولیِ
                // دیگر است؛ اگر بله، همان ولی را به‌عنوان ولیِ این دانش‌آموز
                // انتخاب می‌کنیم (ادغام) و رکورد ولیِ قدیمیِ این دانش‌آموز دست‌
                // نخورده باقی می‌ماند (اگر فرزند دیگری هم به آن وصل باشد).
                if ($existing && $existing['username'] !== $parentUsername) {
                    $existing = null;
                }

                if (!$existing) {
                    $stmt = $pdo->prepare("SELECT id, username FROM users WHERE username=? AND role='parent'");
                    $stmt->execute([$parentUsername]);
                    $existing = $stmt->fetch();
                }

                $linkedToExistingParent = (bool)$existing;

                if ($existing) {
                    $parentUserId = (int)$existing['id'];
                    // نام کاربری هم به‌روزرسانی می‌شود (چون یکتا بودنش از قبل
                    // در بخش اعتبارسنجی بررسی شده است)؛ رمز عبور از این
                    // فرم تغییر نمی‌کند — برای آن دکمه‌های اختصاصی «بازنشانی
                    // رمز» / «تعیین رمز دلخواه» در همین صفحه استفاده می‌شود.
                    $pdo->prepare("UPDATE users SET full_name=?, username=?, father_phone=?, mother_phone=? WHERE id=?")
                        ->execute([$parentName, $parentUsername, $fatherPhone ?: null, $motherPhone ?: null, $parentUserId]);
                } else {
                    $pdo->prepare("INSERT INTO users (role, full_name, username, password_hash, phone, father_phone, mother_phone) VALUES ('parent',?,?,?,?,?,?)")
                        ->execute([$parentName, $parentUsername, hash_password($parentPassword), $parentUsername, $fatherPhone ?: null, $motherPhone ?: null]);
                    $parentUserId = (int)$pdo->lastInsertId();
                }

                // اگر این دانش‌آموز قبلاً به یک ولیِ دیگر (متفاوت از ولیِ تازه
                // انتخاب‌شده) وصل بوده — یعنی همین سناریوی ادغام خواهر/برادر —
                // آن پیوند قدیمی حذف می‌شود تا این دانش‌آموز فقط به یک ولی
                // (ولیِ تازه) وصل باشد، نه هم‌زمان به هر دو.
                if ($existingParentUserId > 0 && $existingParentUserId !== $parentUserId) {
                    $pdo->prepare("DELETE FROM student_parent WHERE student_id=? AND parent_user_id=?")
                        ->execute([$studentId, $existingParentUserId]);
                }

                $stmt = $pdo->prepare("SELECT id FROM student_parent WHERE student_id=? AND parent_user_id=?");
                $stmt->execute([$studentId, $parentUserId]);
                if (!$stmt->fetch()) {
                    $pdo->prepare("INSERT INTO student_parent (student_id, parent_user_id) VALUES (?,?)")
                        ->execute([$studentId, $parentUserId]);
                }
            }

            $pdo->commit();
            if ($hasParentData && $isNewStudent && !empty($linkedToExistingParent)) {
                $flash = 'دانش‌آموز جدید ثبت و به حساب ولیِ موجود (خواهر/برادر) متصل شد.';
            } else {
                $flash = $hasParentData
                    ? 'دانش‌آموز و حساب ولی با موفقیت ذخیره شدند.'
                    : 'دانش‌آموز با موفقیت ذخیره شد.';
            }

        } catch (\Exception $e) {
            $pdo->rollBack();
            $errors[] = 'خطا در ذخیره‌سازی: ' . $e->getMessage();
        }
    }
}


// بازنشانی رمز عبور ولی (چون رمزها دیگر هش شده و قابل نمایش نیستند)
//
// رفع باگ «بازنشانی موفق نمایش داده می‌شود ولی ولی هنوز نمی‌تواند وارد شود»:
// قبلاً این بخش صرفاً execute() را صدا می‌زد و بدون هیچ تاییدی پیام موفقیت
// نشان می‌داد؛ اگر به هر دلیلی ردیف مطابقتی برای UPDATE پیدا نمی‌شد (مثلاً
// چون یک ولی می‌تواند مالک بیش از یک دانش‌آموز باشد و parent_user_id درست
// نبود، یا نقش/شناسه به‌درستی منطبق نمی‌شد)، صفحه همچنان پیام موفقیت
// می‌داد در حالی که هیچ رمزی تغییر نکرده بود. اکنون بعد از UPDATE، همان
// ردیف را دوباره می‌خوانیم و با verify_password() تأیید می‌کنیم که رمز
// جدید واقعاً روی همان ردیفی نشسته که کاربر با آن وارد می‌شود؛ در غیر این
// صورت پیام خطای واقعی (نه یک موفقیت دروغین) نشان داده می‌شود.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reset_parent_password') {
    $parentUserId = (int)($_POST['parent_user_id'] ?? 0);
    // اگر مدیر رمز دلخواهی وارد کرده باشد از همان استفاده می‌شود؛ در غیر
    // این صورت مثل قبل به «123456» بازنشانی می‌شود (بازنشانی سریع)
    $customPassword = trim($_POST['custom_password'] ?? '');
    $newParentPassword = $customPassword !== '' ? $customPassword : '123456';

    if ($parentUserId <= 0) {
        $errors[] = 'شناسه‌ی ولی نامعتبر است؛ رمز عبور تغییر نکرد.';
    } elseif (mb_strlen($newParentPassword) < 4) {
        $errors[] = 'رمز عبور باید حداقل ۴ کاراکتر باشد.';
    } else {
        // ابتدا مطمئن می‌شویم چنین کاربری با نقش parent واقعاً وجود دارد
        $chk = $pdo->prepare("SELECT id, username, is_active FROM users WHERE id=? AND role='parent' LIMIT 1");
        $chk->execute([$parentUserId]);
        $targetUser = $chk->fetch();

        if (!$targetUser) {
            $errors[] = 'کاربری با این شناسه و نقش «ولی» پیدا نشد؛ رمز عبور تغییر نکرد. (شناسه: ' . $parentUserId . ')';
        } else {
            $newHash = hash_password($newParentPassword);
            $upd = $pdo->prepare("UPDATE users SET password_hash=? WHERE id=? AND role='parent'");
            $upd->execute([$newHash, $parentUserId]);

            if ($upd->rowCount() === 0) {
                // rowCount می‌تواند صفر باشد چون MySQL تغییری در مقدار نمی‌بیند
                // (نادر، ولی برای اطمینان کامل، مقدار را دوباره می‌خوانیم)
                $recheck = $pdo->prepare("SELECT password_hash FROM users WHERE id=?");
                $recheck->execute([$parentUserId]);
                $afterHash = $recheck->fetch()['password_hash'] ?? null;
                if (!$afterHash || !verify_password($newParentPassword, $afterHash)) {
                    $errors[] = 'رمز عبور به‌روزرسانی نشد. لطفاً دوباره تلاش کنید یا این مورد را به توسعه‌دهنده گزارش دهید. (شناسه: ' . $parentUserId . ')';
                } else {
                    $flash = 'رمز عبور ولی «' . e($targetUser['username']) . '» به «' . e($newParentPassword) . '» بازنشانی شد و تأیید گردید.';
                }
            } else {
                // تأیید نهایی: دوباره از دیتابیس می‌خوانیم و با رمز جدید verify می‌کنیم
                // تا مطمئن شویم دقیقاً همان چیزی که کاربر در ورود تایپ می‌کند کار می‌کند
                $recheck = $pdo->prepare("SELECT password_hash FROM users WHERE id=?");
                $recheck->execute([$parentUserId]);
                $afterHash = $recheck->fetch()['password_hash'] ?? null;

                if ($afterHash && verify_password($newParentPassword, $afterHash)) {
                    $flash = 'رمز عبور ولی «' . e($targetUser['username']) . '» به «' . e($newParentPassword) . '» بازنشانی شد و تأیید گردید. ' .
                             ($targetUser['is_active'] ? '' : 'توجه: حساب این ولی غیرفعال است؛ حتی با رمز درست نمی‌تواند وارد شود — ابتدا آن را از بخش ویرایش فعال کنید.');
                } else {
                    $errors[] = 'رمز به‌روزرسانی شد ولی تأیید نهایی (verify_password) ناموفق بود؛ این یک وضعیت غیرمنتظره است. (شناسه: ' . $parentUserId . ')';
                }
            }
        }
    }
}

// =====================================================
// تغییر وضعیت دانش‌آموز: فعال <-> ترک تحصیل
// اگر دانش‌آموز هنگام ترک تحصیل بدهی داشته باشد، به‌طور خودکار در لیست
// «بدهکاران انصرافی» (همراه با اطلاعات تماس) قرار می‌گیرد.
// =====================================================
require_once __DIR__ . '/../includes/Accounting.php';
$acc = new Accounting($pdo);
$user = current_user();
$canManage = !is_secretary(); // مطابق الگوی سایر صفحات مالی (tuitions.php، charges.php): فقط مدیر مجاز به تغییرات مالی/وضعیتی است، منشی فقط می‌بیند

if (isset($_GET['mark_withdrawn'])) {
    if (!$canManage) { redirect('admin/students.php'); }
    $acc->markStudentWithdrawn((int)$_GET['mark_withdrawn'], $user['id']);
    redirect('admin/students.php?status=withdrawn');
}
if (isset($_GET['mark_active'])) {
    if (!$canManage) { redirect('admin/students.php'); }
    $acc->markStudentActive((int)$_GET['mark_active'], $user['id']);
    redirect('admin/students.php');
}

// نکته: «حذف» قدیمی (که فقط is_active را صفر می‌کرد) اکنون همان مسیر
// «ترک تحصیل» بالا است. حذف کامل و دائمی دانش‌آموز اکنون فقط پس از تسویه‌ی
// بدهی و از صفحه‌ی «بدهکاران انصرافی» (admin/withdrawn_debtors.php) ممکن است.

// وضعیت نمایش‌داده‌شده: فعال (پیش‌فرض) یا ترک‌تحصیل‌کرده
$statusFilter = ($_GET['status'] ?? 'active') === 'withdrawn' ? 'withdrawn' : 'active';
$isActiveFilter = $statusFilter === 'active' ? 1 : 0;

// جستجو
$q = trim($_GET['q'] ?? '');

// فیلتر بر اساس کلاس (اختیاری) — برای دیدن سریع لیست دانش‌آموزان یک کلاس خاص
$classFilter = (int)($_GET['class_id'] ?? 0);
$classesForFilter = $pdo->query("SELECT id, name FROM classes WHERE is_active=1 ORDER BY name")->fetchAll();

// مرتب‌سازی: بر اساس نام (پیش‌فرض)، آخرین بازدید (آخرین باری که ولیِ
// دانش‌آموز وارد اپ شده)، یا کلاس — هرکدام صعودی یا نزولی
$sortBy = $_GET['sort'] ?? 'name';
if (!in_array($sortBy, ['name', 'last_seen', 'class'], true)) $sortBy = 'name';
$sortDir = ($_GET['dir'] ?? 'asc') === 'desc' ? 'desc' : 'asc';

if ($sortBy === 'last_seen') {
    // آخرین بازدیدِ هر دانش‌آموز = جدیدترین last_seen در میان همه‌ی
    // ولی‌های مرتبط با او (چون دانش‌آموز خودش لاگین نمی‌کند).
    // دانش‌آموزانی که هیچ‌وقت ولی‌شان وارد نشده (last_seen_at خالی) همیشه
    // ته لیست می‌مانند، صرف نظر از جهت مرتب‌سازی.
    $orderClause = "last_seen_at IS NULL, last_seen_at " . ($sortDir === 'desc' ? 'DESC' : 'ASC') . ", full_name";
} elseif ($sortBy === 'class') {
    // دانش‌آموزانی که در چند کلاس‌اند بر اساس اولین نام کلاس (الفبایی)
    // مرتب می‌شوند؛ دانش‌آموزان بدون کلاسِ فعال همیشه ته لیست می‌مانند.
    $orderClause = "class_name IS NULL, class_name " . ($sortDir === 'desc' ? 'DESC' : 'ASC') . ", full_name";
} else {
    $orderClause = "full_name " . ($sortDir === 'desc' ? 'DESC' : 'ASC');
}

$sortJoin = "LEFT JOIN (
        SELECT sp.student_id, MAX(u.last_seen) AS last_seen_at
        FROM student_parent sp
        JOIN users u ON u.id = sp.parent_user_id
        GROUP BY sp.student_id
    ) lsq ON lsq.student_id = s.id
    LEFT JOIN (
        SELECT cs.student_id, MIN(c.name) AS class_name
        FROM class_students cs
        JOIN classes c ON c.id = cs.class_id
        WHERE cs.is_active = 1
        GROUP BY cs.student_id
    ) clq ON clq.student_id = s.id";

$conditions = ["s.is_active = ?"];
$params = [$isActiveFilter];

if ($q !== '') {
    $conditions[] = "(s.full_name LIKE ? OR s.national_code LIKE ?)";
    $params[] = "%$q%";
    $params[] = "%$q%";
}
if ($classFilter > 0) {
    $conditions[] = "s.id IN (SELECT student_id FROM class_students WHERE class_id = ? AND is_active = 1)";
    $params[] = $classFilter;
}

$stmt = $pdo->prepare("
    SELECT s.*, lsq.last_seen_at, clq.class_name FROM students s
    $sortJoin
    WHERE " . implode(' AND ', $conditions) . "
    ORDER BY $orderClause
");
$stmt->execute($params);
$students = $stmt->fetchAll();

// کلاس‌های فعلی هر دانش‌آموز (برای نمایش)
$classMap = [];
foreach ($pdo->query("
    SELECT cs.student_id, c.name FROM class_students cs JOIN classes c ON c.id = cs.class_id WHERE cs.is_active=1
") as $row) {
    $classMap[$row['student_id']][] = $row['name'];
}

// والدین هر دانش‌آموز
$parentMap = [];
foreach ($pdo->query("
    SELECT sp.student_id, u.id as user_id, u.full_name, u.username, u.password_hash, u.father_phone, u.mother_phone
    FROM student_parent sp JOIN users u ON u.id = sp.parent_user_id
") as $row) {
    $parentMap[$row['student_id']][] = $row;
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" class="<?= html_theme_class() ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>مدیریت دانش‌آموزان | <?= e($appName) ?></title>
    <link rel="manifest" href="<?= BASE_URL ?>/manifest.php">
    <link href="../assets/css/style.css" rel="stylesheet">
    <link href="../assets/css/admin-desktop-scale.css" rel="stylesheet">
    <script src="../assets/js/tailwind.js"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
</head>
<body class="bg-zinc-100 dark:bg-zinc-950">
    <div class="max-w-md mx-auto min-h-screen bg-white dark:bg-zinc-900 pb-24">

        <header class="bg-zinc-900 dark:bg-zinc-950 px-5 pt-12 pb-5 flex items-center gap-3 sticky top-0 z-10">
            <a href="<?= is_secretary() ? '../secretary/dashboard.php' : 'dashboard.php' ?>" class="text-zinc-400">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
            </a>
            <h1 class="text-white text-base font-medium flex-1">دانش‌آموزان</h1>
            <a href="withdrawn_debtors.php" title="بدهکاران انصرافی" class="w-9 h-9 rounded-full bg-zinc-800 flex items-center justify-center text-amber-400">
                <svg class="w-4.5 h-4.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
            </a>
            <a href="high_balance_debtors.php" title="بدهکاران با بدهی بالا" class="w-9 h-9 rounded-full bg-zinc-800 flex items-center justify-center text-red-400">
                <svg class="w-4.5 h-4.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a4 4 0 00-8 0v2m-2 0h12a2 2 0 012 2v7a2 2 0 01-2 2H7a2 2 0 01-2-2v-7a2 2 0 012-2z"/></svg>
            </a>
            <button onclick="document.getElementById('studentModal').classList.remove('hidden')" class="w-9 h-9 rounded-full bg-green-500 flex items-center justify-center text-white">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
            </button>
        </header>

        <!-- تب فعال / ترک تحصیل -->
        <div class="px-5 pt-4 flex gap-2 bg-zinc-100 dark:bg-zinc-800 rounded-xl p-1 mx-5" style="margin-top:1rem;">
            <a href="?status=active" class="flex-1 text-center text-xs rounded-lg py-2 <?= $statusFilter === 'active' ? 'bg-white dark:bg-zinc-700 font-medium text-zinc-900 dark:text-white' : 'text-zinc-500 dark:text-zinc-400' ?>">فعال</a>
            <a href="?status=withdrawn" class="flex-1 text-center text-xs rounded-lg py-2 <?= $statusFilter === 'withdrawn' ? 'bg-white dark:bg-zinc-700 font-medium text-zinc-900 dark:text-white' : 'text-zinc-500 dark:text-zinc-400' ?>">ترک تحصیل</a>
        </div>

        <div class="px-5 pt-4">
            <form method="GET" class="relative">
                <input type="hidden" name="status" value="<?= e($statusFilter) ?>">
                <input type="hidden" name="sort" value="<?= e($sortBy) ?>">
                <input type="hidden" name="dir" value="<?= e($sortDir) ?>">
                <input type="hidden" name="class_id" value="<?= (int)$classFilter ?>">
                <input type="text" name="q" value="<?= e($q) ?>" placeholder="جستجوی نام یا کد ملی..."
                    class="w-full bg-zinc-100 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl pr-10 pl-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                <svg class="w-4 h-4 text-zinc-400 absolute right-3 top-1/2 -translate-y-1/2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
            </form>
            <!-- فیلتر بر اساس کلاس -->
            <form method="GET" class="mt-2">
                <input type="hidden" name="status" value="<?= e($statusFilter) ?>">
                <input type="hidden" name="q" value="<?= e($q) ?>">
                <input type="hidden" name="sort" value="<?= e($sortBy) ?>">
                <input type="hidden" name="dir" value="<?= e($sortDir) ?>">
                <select name="class_id" onchange="this.form.submit()" class="w-full bg-zinc-100 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-3 py-2 text-xs text-zinc-700 dark:text-zinc-300 outline-none">
                    <option value="0">همه‌ی کلاس‌ها</option>
                    <?php foreach ($classesForFilter as $c): ?>
                    <option value="<?= (int)$c['id'] ?>" <?= $classFilter === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </form>
            <!-- مرتب‌سازی: بر اساس نام، آخرین بازدید یا کلاس، صعودی یا نزولی -->
            <form method="GET" class="flex items-center gap-2 mt-2">
                <input type="hidden" name="status" value="<?= e($statusFilter) ?>">
                <input type="hidden" name="q" value="<?= e($q) ?>">
                <input type="hidden" name="class_id" value="<?= (int)$classFilter ?>">
                <select name="sort" onchange="this.form.submit()" class="flex-1 bg-zinc-100 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-3 py-2 text-xs text-zinc-700 dark:text-zinc-300 outline-none">
                    <option value="name" <?= $sortBy === 'name' ? 'selected' : '' ?>>مرتب‌سازی بر اساس نام</option>
                    <option value="last_seen" <?= $sortBy === 'last_seen' ? 'selected' : '' ?>>مرتب‌سازی بر اساس آخرین بازدید</option>
                    <option value="class" <?= $sortBy === 'class' ? 'selected' : '' ?>>مرتب‌سازی بر اساس کلاس</option>
                </select>
                <select name="dir" onchange="this.form.submit()" class="bg-zinc-100 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-3 py-2 text-xs text-zinc-700 dark:text-zinc-300 outline-none">
                    <option value="asc" <?= $sortDir === 'asc' ? 'selected' : '' ?>>صعودی</option>
                    <option value="desc" <?= $sortDir === 'desc' ? 'selected' : '' ?>>نزولی</option>
                </select>
            </form>
        </div>

        <?php if ($flash): ?>
        <div class="mx-5 mt-4 bg-green-50 dark:bg-green-900/20 text-green-600 dark:text-green-400 text-xs rounded-xl px-4 py-3"><?= e($flash) ?></div>
        <?php endif; ?>
        <?php if ($errors): ?>
        <div class="mx-5 mt-4 bg-red-50 dark:bg-red-900/20 text-red-600 dark:text-red-400 text-xs rounded-xl px-4 py-3"><?= e(implode(' ', $errors)) ?></div>
        <?php endif; ?>

        <div class="px-5 py-5 space-y-3">
            <?php if (!$students): ?>
                <p class="text-center text-sm text-zinc-400 py-10">دانش‌آموزی یافت نشد.</p>
            <?php endif; ?>

            <?php foreach ($students as $s): ?>
            <div class="bg-white dark:bg-zinc-800 rounded-2xl border border-zinc-200 dark:border-zinc-700 p-4">
                <div class="flex items-start justify-between mb-2">
                    <div class="flex items-center gap-3">
                        <?php if (!empty($s['avatar'])): ?>
                        <div class="w-10 h-10 rounded-full overflow-hidden bg-zinc-100 dark:bg-zinc-700 flex-shrink-0">
                            <img src="<?= $avatarUploadUrl . e($s['avatar']) ?>" alt="" class="w-full h-full object-cover">
                        </div>
                        <?php else: ?>
                        <div class="w-10 h-10 rounded-full bg-gradient-to-br from-green-400 to-emerald-600 flex items-center justify-center text-white text-xs font-medium flex-shrink-0">
                            <?= e(mb_substr($s['full_name'],0,1)) ?>
                        </div>
                        <?php endif; ?>
                        <div>
                            <h3 class="text-sm font-medium text-zinc-900 dark:text-white"><?= e($s['full_name']) ?></h3>
                            <p class="text-[11px] text-zinc-500 dark:text-zinc-400"><?= e(implode('، ', $classMap[$s['id']] ?? []) ?: 'بدون کلاس') ?></p>
                            <?php if ($s['phone']): ?>
                            <p class="text-[11px] text-zinc-400">موبایل: <?= e($s['phone']) ?></p>
                            <?php endif; ?>
                            <?php if (!empty($s['home_phone'])): ?>
                            <p class="text-[11px] text-zinc-400">تلفن ثابت: <span dir="ltr"><?= e($s['home_phone']) ?></span></p>
                            <?php endif; ?>
                            <?php if ($sortBy === 'last_seen'): ?>
                            <p class="text-[10px] text-zinc-400 mt-0.5">
                                آخرین بازدید: <?= !empty($s['last_seen_at']) ? gregorianToJalali($s['last_seen_at'], true) : 'بدون بازدید' ?>
                            </p>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="flex items-center gap-1">
                        <button onclick='openEdit(<?= json_encode(['student' => $s,'parent'  => $parentMap[$s['id']][0] ?? null], JSON_UNESCAPED_UNICODE) ?>)' class="w-7 h-7 rounded-lg bg-zinc-100 dark:bg-zinc-700 flex items-center justify-center text-zinc-500">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
                        </button>
                        <?php if ($canManage): ?>
                        <?php if ($statusFilter === 'active'): ?>
                        <a href="?status=active&mark_withdrawn=<?= $s['id'] ?>" onclick="return confirm('این دانش‌آموز به وضعیت «ترک تحصیل» منتقل شود؟ اگر بدهی داشته باشد، در لیست بدهکاران انصرافی نمایش داده خواهد شد.')"
                           title="ترک تحصیل" class="w-7 h-7 rounded-lg bg-amber-50 dark:bg-amber-900/20 flex items-center justify-center text-amber-500">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/></svg>
                        </a>
                        <?php else: ?>
                        <a href="?status=withdrawn&mark_active=<?= $s['id'] ?>" onclick="return confirm('این دانش‌آموز دوباره «فعال» شود؟')"
                           title="بازگرداندن به فعال" class="w-7 h-7 rounded-lg bg-green-50 dark:bg-green-900/20 flex items-center justify-center text-green-500">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 7l4 4m0 0l-4 4m4-4H17m-6-4v-1a3 3 0 013-3h4a3 3 0 013 3v10a3 3 0 01-3 3h-4a3 3 0 01-3-3v-1"/></svg>
                        </a>
                        <?php endif; ?>
                        <?php endif; ?>
                    </div>
                </div>
                <?php if (!empty($parentMap[$s['id']])): ?>
                <div class="border-t border-zinc-100 dark:border-zinc-700 pt-2 mt-2 space-y-1">
                    <?php foreach ($parentMap[$s['id']] as $p): ?>
                    <p class="text-[11px] text-zinc-400">ولی: <?= e($p['full_name']) ?> (<?= e($p['username']) ?>)</p>
                    <?php if ($p['father_phone']): ?>
                    <p class="text-[11px] text-zinc-400">پدر: <?= e($p['father_phone']) ?></p>
                    <?php endif; ?>
                    <?php if ($p['mother_phone']): ?>
                    <p class="text-[11px] text-zinc-400">مادر: <?= e($p['mother_phone']) ?></p>
                    <?php endif; ?>
                    <?php if ($canManage): ?>
                    <a href="impersonate_parent.php?parent_user_id=<?= (int)$p['user_id'] ?>&student_id=<?= (int)$s['id'] ?>"
                        class="inline-flex items-center gap-1 text-[11px] text-violet-500">
                        ورود به پنل دانش‌آموز ←
                    </a>
                    <?php endif; ?>
                    <div class="mt-1.5 space-y-1.5">
                        <span class="text-[11px] text-zinc-400">رمز: •••••• (محرمانه)</span>
                        <div class="flex items-center gap-1.5">
                            <!-- بازنشانی سریع به رمز پیش‌فرض 123456 -->
                            <form method="POST" onsubmit="return confirm('رمز عبور این ولی به «123456» بازنشانی شود؟');" class="inline">
                                <input type="hidden" name="action" value="reset_parent_password">
                                <input type="hidden" name="parent_user_id" value="<?= (int)$p['user_id'] ?>">
                                <button type="submit" class="text-zinc-400 hover:text-red-500 dark:hover:text-red-400 text-[11px] underline underline-offset-2" title="بازنشانی رمز به مقدار پیش‌فرض">
                                    بازنشانی به 123456
                                </button>
                            </form>
                            <span class="text-zinc-300 dark:text-zinc-600">·</span>
                            <button type="button" onclick="var f=document.getElementById('customPwForm<?= (int)$p['user_id'] ?>'); f.classList.toggle('hidden'); f.classList.toggle('flex');"
                                class="text-zinc-400 hover:text-blue-500 dark:hover:text-blue-400 text-[11px] underline underline-offset-2">
                                تعیین رمز دلخواه
                            </button>
                        </div>
                        <!-- فرم رمز دلخواه: پیش‌فرض مخفی، با کلیک روی «تعیین رمز دلخواه» نمایش داده می‌شود -->
                        <form id="customPwForm<?= (int)$p['user_id'] ?>" method="POST"
                            onsubmit="return confirm('رمز عبور این ولی تغییر کند؟');"
                            class="hidden items-center gap-1.5 mt-1">
                            <input type="hidden" name="action" value="reset_parent_password">
                            <input type="hidden" name="parent_user_id" value="<?= (int)$p['user_id'] ?>">
                            <input type="text" name="custom_password" required minlength="4" dir="ltr" placeholder="رمز عبور جدید"
                                class="flex-1 bg-zinc-50 dark:bg-zinc-700 border border-zinc-200 dark:border-zinc-600 rounded-lg px-2.5 py-1.5 text-[11px] text-zinc-900 dark:text-white outline-none">
                            <button type="submit" class="shrink-0 bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-lg px-2.5 py-1.5 text-[11px] font-medium">
                                ثبت
                            </button>
                        </form>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- مودال ایجاد/ویرایش دانش‌آموز -->
    <div id="studentModal" class="hidden fixed inset-0 bg-black/50 z-50 flex items-end sm:items-center justify-center">
        <div class="bg-white dark:bg-zinc-900 w-full max-w-md rounded-t-3xl sm:rounded-3xl p-5 max-h-[90vh] overflow-y-auto">
            <div class="flex items-center justify-between mb-4">
                <h2 id="modalTitle" class="text-sm font-medium text-zinc-900 dark:text-white">دانش‌آموز جدید</h2>
                <button onclick="closeModal()" class="text-zinc-400">✕</button>
            </div>
            <form method="POST" enctype="multipart/form-data" class="space-y-3">
                <input type="hidden" name="action" value="save_student">
                <input type="hidden" name="id" id="f_id" value="">
                <input type="hidden" name="remove_avatar" id="f_remove_avatar" value="0">
                <!-- شناسه‌ی ولیِ از پیش مرتبط با این دانش‌آموز (اگر باشد)؛
                     برای رفع باگ «تغییر نام کاربری ولی = ساخت ولی جدید» -->
                <input type="hidden" name="existing_parent_user_id" id="f_existing_parent_user_id" value="">

                <!-- آپلود آواتار -->
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-2">آواتار دانش‌آموز</label>
                    <div class="flex items-center gap-3">
                        <div id="avatarPreview" class="w-16 h-16 rounded-full bg-gradient-to-br from-green-400 to-emerald-600 flex items-center justify-center text-white text-lg font-medium overflow-hidden flex-shrink-0">
                            ؟
                        </div>
                        <div class="flex-1 space-y-1.5">
                            <input type="file" name="avatar_file" id="f_avatar_file" accept="image/png,image/jpeg,image/webp,image/gif"
                                onchange="previewAvatarFile(this)"
                                class="w-full text-[11px] text-zinc-500 dark:text-zinc-400 file:ml-2 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:text-[11px] file:bg-zinc-100 dark:file:bg-zinc-700 file:text-zinc-700 dark:file:text-zinc-200">
                            <button type="button" id="removeAvatarBtn" onclick="removeAvatarSelection()" class="hidden text-[11px] text-red-500 underline">حذف آواتار فعلی</button>
                            <p class="text-[10px] text-zinc-400">حداکثر ۲ مگابایت — jpg, png, webp, gif</p>
                        </div>
                    </div>
                </div>

                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">نام و نام خانوادگی *</label>
                    <input type="text" name="full_name" id="f_name" required
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">نام (انگلیسی)</label>
                        <input type="text" name="first_name_en" id="f_first_name_en" dir="ltr" placeholder="First name"
                            class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                    </div>
                    <div>
                        <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">نام خانوادگی (انگلیسی)</label>
                        <input type="text" name="last_name_en" id="f_last_name_en" dir="ltr" placeholder="Last name"
                            class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                    </div>
                </div>
                <p class="text-[10px] text-zinc-400 -mt-2">برای چاپ لیست کلاس به انگلیسی استفاده می‌شود (بخش «چاپ لیست انگلیسی» در صفحه‌ی کلاس‌ها).</p>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">کد ملی</label>
                        <input type="text" name="national_code" id="f_nc" maxlength="10"
                            class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                    </div>
                    <div>
                        <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">تاریخ تولد *</label>
                        <input type="date" name="birth_date" id="f_bd" required
                            class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                    </div>
                </div>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">شماره موبایل دانش‌آموز</label>
                    <input type="text" name="student_phone" id="f_student_phone" maxlength="11"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>
                <div>
                    <label class="block text-xs text-zinc-500 dark:text-zinc-400 mb-1.5">تلفن ثابت منزل (با کد شهر، مثلاً ۰۲۱۶۵۴۴۹۰۹۲)</label>
                    <input type="text" name="home_phone" id="f_home_phone" maxlength="14" inputmode="numeric" dir="ltr"
                        class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                </div>

                <div class="border-t border-zinc-100 dark:border-zinc-700 pt-3 mt-1">
                    <p class="text-xs text-zinc-500 dark:text-zinc-400 mb-2">اطلاعات ولی (اختیاری — برای ساخت حساب کاربری والد)</p>
                    <div class="space-y-3">
                        <input type="text" name="parent_full_name" id="f_parent_name" placeholder="نام ولی"
                            class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                        <input type="text" name="parent_username" id="f_parent_username" placeholder="نام کاربری ولی (فقط عدد - مثلا 09123456789)" maxlength="11"
                            class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                        <div class="relative">
                            <input type="text" name="parent_password" id="f_parent_password" placeholder="رمز عبور ولی" value="123456" maxlength="32"
                                class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none font-mono">
                        </div>
                        <input type="text" name="father_phone" id="f_father_phone" placeholder="شماره موبایل پدر" maxlength="11"
                            class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                        <input type="text" name="mother_phone" id="f_mother_phone" placeholder="شماره موبایل مادر" maxlength="11"
                            class="w-full bg-zinc-50 dark:bg-zinc-800 border border-zinc-200 dark:border-zinc-700 rounded-xl px-4 py-2.5 text-sm text-zinc-900 dark:text-white outline-none">
                        <p class="text-[10px] text-zinc-400">نام کاربری باید فقط عدد باشد (مثلا شماره موبایل). رمز پیش‌فرض: 123456</p>
                    </div>
                </div>

                <button type="submit" class="w-full bg-zinc-900 dark:bg-white text-white dark:text-zinc-900 rounded-xl py-3 text-sm font-medium mt-2">ذخیره</button>
            </form>
        </div>
    </div>

    <?= theme_toggle_script() ?>
    <script>
        const AVATAR_URL_BASE = '<?= $avatarUploadUrl ?>';

        function closeModal() {
            document.getElementById('studentModal').classList.add('hidden');
            document.getElementById('modalTitle').textContent = 'دانش‌آموز جدید';
            document.querySelector('#studentModal form').reset();
            document.getElementById('f_id').value = '';
            document.getElementById('f_existing_parent_user_id').value = '';
            document.getElementById('f_parent_password').value = '123456';
            resetAvatarUI();
        }

        function resetAvatarUI() {
            document.getElementById('f_remove_avatar').value = '0';
            document.getElementById('f_avatar_file').value = '';
            document.getElementById('avatarPreview').innerHTML = '؟';
            document.getElementById('removeAvatarBtn').classList.add('hidden');
        }

        // پیش‌نمایش فایل انتخاب‌شده قبل از آپلود
        function previewAvatarFile(input) {
            document.getElementById('f_remove_avatar').value = '0';
            const preview = document.getElementById('avatarPreview');
            if (input.files && input.files[0]) {
                const reader = new FileReader();
                reader.onload = e => {
                    preview.innerHTML = `<img src="${e.target.result}" class="w-full h-full object-cover">`;
                };
                reader.readAsDataURL(input.files[0]);
                document.getElementById('removeAvatarBtn').classList.remove('hidden');
            }
        }

        // علامت زدن آواتار برای حذف (چه فایل موجود، چه فایل تازه انتخاب‌شده)
        function removeAvatarSelection() {
            document.getElementById('f_avatar_file').value = '';
            document.getElementById('f_remove_avatar').value = '1';
            document.getElementById('avatarPreview').innerHTML = '؟';
            document.getElementById('removeAvatarBtn').classList.add('hidden');
        }

function openEdit(data) {
    const s = data.student;
    const p = data.parent || {};
    
    document.getElementById('modalTitle').textContent = 'ویرایش دانش‌آموز';
    document.getElementById('f_id').value = s.id;
    document.getElementById('f_name').value = s.full_name;
    document.getElementById('f_first_name_en').value = s.first_name_en || '';
    document.getElementById('f_last_name_en').value = s.last_name_en || '';
    document.getElementById('f_nc').value = s.national_code || '';
    document.getElementById('f_student_phone').value = s.phone || '';
    document.getElementById('f_home_phone').value = s.home_phone || '';
    document.getElementById('f_parent_password').value = '123456';

    // تاریخ تولد
    const bdHidden = document.getElementById('f_bd');
    bdHidden.value = s.birth_date || '';
    if (s.birth_date && window._jdp) {
        const wrapper = bdHidden.closest('div');
        const display = wrapper && wrapper.querySelector('input[type="text"]');
        if (display) display.value = window._jdp.gregorianToJalaali(s.birth_date);
    }

    // والد
    document.getElementById('f_parent_name').value = p.full_name || '';
    document.getElementById('f_parent_username').value = p.username || '';
    document.getElementById('f_father_phone').value = p.father_phone || '';
    document.getElementById('f_mother_phone').value = p.mother_phone || '';
    // شناسه‌ی واقعی ولیِ موجود (اگر باشد) — تا تغییر نام کاربری باعث
    // ساخت یک ولیِ جدید نشود و همان رکورد قبلی به‌روزرسانی شود
    document.getElementById('f_existing_parent_user_id').value = p.user_id || '';

    // آواتار
    document.getElementById('f_remove_avatar').value = '0';
    document.getElementById('f_avatar_file').value = '';
    const preview = document.getElementById('avatarPreview');
    const removeBtn = document.getElementById('removeAvatarBtn');
    if (s.avatar) {
        preview.innerHTML = `<img src="${AVATAR_URL_BASE}${s.avatar}" class="w-full h-full object-cover">`;
        removeBtn.classList.remove('hidden');
    } else {
        preview.innerHTML = (s.full_name || '؟').charAt(0);
        removeBtn.classList.add('hidden');
    }

    document.getElementById('studentModal').classList.remove('hidden');
}

    </script>
    <script src="../assets/js/date-picker.js?v=1.5"></script>

</body>
</html>