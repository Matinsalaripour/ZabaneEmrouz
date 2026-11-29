<?php
// =====================================================================
// includes/survey_retention.php — نگهداری نتایج نظرسنجی فقط ۳۰ روز
//
// پاسخ‌های (survey_answers) قدیمی‌تر از ۳۰ روز واقعاً حذف می‌شوند و در پنل مدیر و
// معلم هم دیده نمی‌شوند. خودِ ردیف «ثبت‌شدن نظرسنجی» (survey_submissions) نگه
// داشته می‌شود تا والدین بتوانند همان ترم دوباره نظرسنجی را پر کنند و کارنامه
// درست کار کند؛ اما در پنل‌ها نمایش داده نمی‌شود.
// حذف هنگام باز شدن صفحه‌های گزارش انجام می‌شود (نیازی به cron نیست).
// =====================================================================
const SURVEY_RETENTION_DAYS = 30;

function survey_purge_old(PDO $pdo): void
{
    try {
        $pdo->exec("
            DELETE sa FROM survey_answers sa
            JOIN survey_submissions ss ON ss.id = sa.submission_id
            WHERE ss.submitted_at < DATE_SUB(NOW(), INTERVAL " . SURVEY_RETENTION_DAYS . " DAY)
        ");
    } catch (Throwable $e) { /* بدون اثر روی نمایش صفحه */ }
}
