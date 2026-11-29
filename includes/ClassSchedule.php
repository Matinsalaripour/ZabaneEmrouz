<?php
// =====================================================================
// includes/ClassSchedule.php
// ---------------------------------------------------------------------
// منطق مشترک «برنامه‌ی هفتگی کلاس‌ها» برای تمام پنل‌ها (مدیر، منشی،
// معلم، دانش‌آموز/ولی) — تا هیچ صفحه‌ای منطق خودش را جداگانه ننویسد و
// ناسازگاری بین پنل‌ها پیش نیاید.
//
// دو نوع برنامه وجود دارد:
//   - fixed    (ثابت): همان رفتار قبلی؛ هر روز هفته یک بازه‌ی ساعتی ثابت.
//   - rotating (چرخشی): هفته‌ها یک‌درمیان جابه‌جا می‌شوند؛
//        هفته‌ی «A» = هفته‌ی صبح   |   هفته‌ی «B» = هفته‌ی بعدازظهر
//     (برچسب‌ها فقط برای خوانایی‌اند؛ مدیر هر ساعتی را برای هر هفته
//     می‌تواند وارد کند، حتی برعکس.)
//
// تاریخ مرجع (rotation_anchor_date) + نوع هفته‌ی آن تاریخ
// (rotation_anchor_week) مشخص می‌کنند هر هفته‌ی تقویمی A است یا B.
// هفته‌ی ایرانی از «شنبه» شروع می‌شود.
// =====================================================================

class ClassSchedule
{
    /** نام روزهای هفته؛ کلید = date('w') (۰ = یکشنبه ... ۶ = شنبه) */
    public const WEEKDAYS = [
        0 => 'یکشنبه', 1 => 'دوشنبه', 2 => 'سه‌شنبه', 3 => 'چهارشنبه',
        4 => 'پنجشنبه', 5 => 'جمعه', 6 => 'شنبه',
    ];

    /** ترتیب نمایش روزها از شنبه تا جمعه (هفته‌ی ایرانی) */
    public const DISPLAY_ORDER = [6, 0, 1, 2, 3, 4, 5];

    public const WEEK_LABELS = ['A' => 'هفته‌ی صبح', 'B' => 'هفته‌ی بعدازظهر'];

    /**
     * آیا جداول لازم (ستون‌های چرخشی) روی دیتابیس وجود دارند؟
     * تا وقتی مدیر migration را اجرا نکرده، کل سایت مثل قبل (فقط ثابت)
     * کار می‌کند و هیچ صفحه‌ای خطا نمی‌دهد. نتیجه در متغیر static کش می‌شود.
     */
    public static function isReady(PDO $pdo): bool
    {
        static $ready = null;
        if ($ready !== null) return $ready;
        try {
            $c1 = (int)$pdo->query(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'class_days' AND COLUMN_NAME = 'week_type'"
            )->fetchColumn();
            $c2 = (int)$pdo->query(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND COLUMN_NAME = 'schedule_type'"
            )->fetchColumn();
            $ready = ($c1 > 0 && $c2 > 0);
        } catch (Throwable $e) {
            $ready = false;
        }
        return $ready;
    }

    /**
     * تاریخ «شنبه‌ی» هفته‌ای که $date در آن است (به‌صورت Y-m-d).
     * هفته‌ی ایرانی: شنبه اولین روز است.
     */
    public static function weekStart(string $date): string
    {
        $ts = strtotime($date . ' 12:00:00');           // ظهر: امن در برابر تغییر ساعت تابستانی
        $w  = (int)date('w', $ts);                       // 0=یکشنبه ... 6=شنبه
        $daysSinceSaturday = ($w + 1) % 7;               // شنبه=0، یکشنبه=1، ... جمعه=6
        return date('Y-m-d', $ts - $daysSinceSaturday * 86400);
    }

    /**
     * نوع هفته ('A' یا 'B') برای یک تاریخ مشخص، برای یک کلاس چرخشی.
     * اگر تاریخ مرجع تنظیم نشده باشد null برمی‌گرداند.
     */
    public static function weekTypeForDate(?string $anchorDate, ?string $anchorWeek, string $date): ?string
    {
        if (!$anchorDate || !in_array($anchorWeek, ['A', 'B'], true)) return null;

        $anchorStart = self::weekStart($anchorDate);
        $dateStart   = self::weekStart($date);

        // اختلاف به «هفته»؛ round چون بین دو شنبه دقیقاً مضرب ۷ روز است
        $diffWeeks = (int)round(
            (strtotime($dateStart . ' 12:00:00') - strtotime($anchorStart . ' 12:00:00')) / (7 * 86400)
        );

        $sameAsAnchor = ($diffWeeks % 2 === 0);          // برای منفی‌ها هم درست است
        if ($sameAsAnchor) return $anchorWeek;
        return $anchorWeek === 'A' ? 'B' : 'A';
    }

    /**
     * ردیف‌های class_days را برای یک تاریخ مشخص فیلتر می‌کند.
     *  - کلاس ثابت: همه‌ی ردیف‌ها (رفتار قبلی).
     *  - کلاس چرخشی: فقط ردیف‌های همان نوع هفته (به‌علاوه‌ی ردیف‌های 'all').
     *
     * @param array  $class  ردیف classes (schedule_type, rotation_anchor_* اگر وجود دارند)
     * @param array  $days   ردیف‌های class_days همان کلاس
     */
    public static function daysForDate(array $class, array $days, string $date): array
    {
        if (($class['schedule_type'] ?? 'fixed') !== 'rotating') {
            return $days;
        }
        $wt = self::weekTypeForDate(
            $class['rotation_anchor_date'] ?? null,
            $class['rotation_anchor_week'] ?? null,
            $date
        );
        if ($wt === null) {
            // تاریخ مرجع تنظیم نشده: چیزی را پنهان نمی‌کنیم (ایمن‌ترین حالت)
            return $days;
        }
        return array_values(array_filter($days, function ($d) use ($wt) {
            $t = $d['week_type'] ?? 'all';
            return $t === 'all' || $t === $wt;
        }));
    }

    /**
     * «مدت جلسه به دقیقه» برای یک کلاس در یک تاریخ مشخص (برای حقوق
     * معلم و گزارش ساعات تدریس). با توجه به نوع هفته‌ی همان تاریخ.
     * اگر برای آن روز هفته‌ی ردیفی نبود ۰ برمی‌گرداند (مثل رفتار قبلی).
     */
    public static function sessionMinutes(array $class, array $days, string $date): int
    {
        $weekday = (int)date('w', strtotime($date . ' 12:00:00'));
        foreach (self::daysForDate($class, $days, $date) as $d) {
            if ((int)$d['weekday'] !== $weekday) continue;
            $s = strtotime($d['start_time']);
            $e = strtotime($d['end_time']);
            if ($s !== false && $e !== false && $e > $s) {
                return (int)round(($e - $s) / 60);
            }
        }
        return 0;
    }

    /**
     * همه‌ی ردیف‌های class_days را در یک کوئری می‌خواند و بر حسب class_id
     * گروه‌بندی می‌کند. اگر ستون week_type هنوز وجود نداشت، آن را 'all' فرض می‌کند.
     *
     * @param int[]|null $classIds  اگر null باشد همه‌ی کلاس‌ها
     * @return array<int, array<int, array{weekday:int,start_time:string,end_time:string,week_type:string}>>
     */
    public static function loadDaysMap(PDO $pdo, ?array $classIds = null): array
    {
        $map = [];
        $order = "ORDER BY FIELD(weekday, 6,0,1,2,3,4,5), start_time";
        if ($classIds === null) {
            $rows = $pdo->query("SELECT * FROM class_days $order")->fetchAll();
        } else {
            if (!$classIds) return [];
            $in   = implode(',', array_fill(0, count($classIds), '?'));
            $stmt = $pdo->prepare("SELECT * FROM class_days WHERE class_id IN ($in) $order");
            $stmt->execute(array_values($classIds));
            $rows = $stmt->fetchAll();
        }
        foreach ($rows as $cd) {
            $map[(int)$cd['class_id']][] = [
                'weekday'    => (int)$cd['weekday'],
                'start_time' => $cd['start_time'],
                'end_time'   => $cd['end_time'],
                'week_type'  => $cd['week_type'] ?? 'all',
            ];
        }
        return $map;
    }

    /** «۰۹:۳۰» ← «09:30:00» */
    public static function hm(?string $t): string
    {
        return $t ? substr($t, 0, 5) : '';
    }

    /**
     * متن کوتاه یک بازه: «09:00 تا 10:30»
     */
    public static function range(array $d): string
    {
        return self::hm($d['start_time']) . ' تا ' . self::hm($d['end_time']);
    }

    /**
     * تاریخ شروع و پایان (شنبه تا جمعه) «این هفته» و «هفته‌ی بعد» برای نمایش
     */
    public static function currentWeekType(array $class, ?string $today = null): ?string
    {
        if (($class['schedule_type'] ?? 'fixed') !== 'rotating') return null;
        return self::weekTypeForDate(
            $class['rotation_anchor_date'] ?? null,
            $class['rotation_anchor_week'] ?? null,
            $today ?? date('Y-m-d')
        );
    }
}
