<?php
declare(strict_types=1);

/**
 * کتابخانه‌ی مرکزی ماژول حسابداری.
 *
 * تمام منطق مشترک بین صفحات مدیر/منشی/والد از اینجا عبور می‌کند تا:
 *  - هیچ‌جا محاسبه‌ی مانده‌حساب دوباره و به‌شکل ناهماهنگ نوشته نشود.
 *  - هر تراکنش مالی حتماً در accounting_audit_log ثبت شود.
 *  - ارسال پیامک هنگام بدهی جدید/پرداخت موفق در یک نقطه انجام شود.
 *
 * این کلاس معمولاً رکوردهای مالی را DELETE نمی‌کند و در عوض ویرایش/اصلاح
 * می‌کند تا تاریخچه حفظ شود. دو استثنای عمدی و صریح روی این قاعده وجود
 * دارد که هر دو فقط با تایید صریح مدیر و پس از ثبت در audit log انجام
 * می‌شوند: ۱) purgeFromWithdrawnDebtors (حذف کامل دانش‌آموز منصرف‌شده‌ی
 * تسویه‌شده)، ۲) deleteCharge (حذف کامل یک هزینه‌ی جانبی — طبق الزام
 * کسب‌وکار «هزینه‌های جانبی باید قابل حذف کامل باشند»؛ هر مبلغ پرداخت‌شده
 * روی آن هزینه پیش از حذف به‌صورت اعتبار به حساب دانش‌آموز برمی‌گردد).
 */
class Accounting
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    // =================================================================
    // حسابرسی
    // =================================================================
    public function log(string $entityType, int $entityId, string $action, ?int $actorUserId, array $meta = []): void
    {
        $stmt = $this->pdo->prepare("
            INSERT INTO accounting_audit_log (entity_type, entity_id, action, actor_user_id, meta_json)
            VALUES (?,?,?,?,?)
        ");
        $stmt->execute([$entityType, $entityId, $action, $actorUserId, $meta ? json_encode($meta, JSON_UNESCAPED_UNICODE) : null]);
    }

    // =================================================================
    // ایجاد هزینه‌ی جدید (کتاب/جزوه/امتحان جبرانی/ثبت‌نام/سفارشی) برای
    // یک کلاس کامل (به همه‌ی اعضای فعال) یا یک دانش‌آموز مشخص
    // =================================================================

    /**
     * ایجاد شهریه برای یک دانش‌آموز مشخص، به‌صورت یک هزینه‌ی یک‌جا (بدون
     * مفهوم قسط‌بندی در تجربه‌ی کاربری — طبق تصمیم کسب‌وکار، شهریه دیگر
     * به چند قسط تقسیم نمی‌شود و یک‌جا به دانش‌آموز/والد نمایش داده می‌شود).
     *
     * در پشت صحنه، به دلایل فنی (سازگاری با درگاه پرداخت زرین‌پال که به
     * tuition_installments متصل است)، همچنان یک ردیف در tuition_installments
     * ساخته می‌شود، اما همیشه فقط «یک» ردیف (قسط شماره ۱ با کل مبلغ) —
     * این جزئیات پیاده‌سازی هرگز در پنل مدیر یا اپ دانش‌آموز/والد به
     * کاربر نمایش داده نمی‌شود.
     *
     * اگر دانش‌آموز دارای «تخفیف دائمی» (standing discount) در پروفایلش
     * باشد، این تخفیف به‌طور خودکار روی مبلغ شهریه اعمال می‌شود، مگر
     * این‌که صراحتاً applyStandingDiscount=false داده شود.
     *
     * @return int شناسه‌ی ردیف tuitions ایجادشده
     */
    public function createTuitionForStudent(int $studentId, int $classId, int $totalAmount, string $startDate, ?string $title, ?string $notes, int $actorUserId, bool $applyStandingDiscount = true, bool $sendSms = true): int
    {
        // نکته‌ی مهم (رفع باگ): پیش از این، این متد اگر دانش‌آموزی از قبل
        // *هر* شهریه‌ای برای این کلاس داشت (صرف‌نظر از عنوان)، از ساخت
        // شهریه‌ی جدید صرف‌نظر می‌کرد. این باعث می‌شد وقتی برای ترم بعدی
        // (با عنوان جدید) شهریه‌ی تازه‌ای برای همان کلاس ثبت می‌شد، اصلاً
        // ساخته نشود و فقط هزینه‌های جانبی (مثل کتاب) ثبت شوند. حالا فقط
        // در صورت وجود شهریه‌ای با *همان عنوان دقیق* برای همین دانش‌آموز و
        // کلاس، از ثبت تکراری جلوگیری می‌شود (مثلاً کلیک دوباره روی دکمه‌ی
        // ثبت)؛ عنوان‌های متفاوت (مثلاً «ترم پاییز» بعد از «ترم بهار») همیشه
        // مجاز به ثبت هستند.
        $chk = $this->pdo->prepare("
            SELECT id FROM tuitions
            WHERE student_id=? AND class_id=? AND title <=> ?
        ");
        $chk->execute([$studentId, $classId, $title ?: null]);
        if ($chk->fetch()) {
            // برای جلوگیری از توقف ثبت گروهی کل کلاس در صورت ثبت تکراری تصادفی
            throw new RuntimeException('ALREADY_EXISTS');
        }

        try {
            $stmt = $this->pdo->prepare("
                INSERT INTO tuitions (student_id, class_id, title, total_amount, installments_count, start_date, notes, created_by)
                VALUES (?,?,?,?,1,?,?,?)
            ");
            $stmt->execute([$studentId, $classId, $title ?: null, $totalAmount, $startDate, $notes, $actorUserId]);
        } catch (PDOException $e) {
            // ریشه‌ی اصلی باگ «خطا در ثبت شهریه‌ی ترم جدید»: جدول tuitions
            // از قبل (پیش از این ماژول) یک UNIQUE KEY روی (student_id, class_id)
            // به‌تنهایی داشت (uniq_student_class_tuition) که مانع می‌شد
            // دانش‌آموزی برای همان کلاس، حتی با عنوان جدید (مثلاً ترم بعد)،
            // شهریه‌ی دوم بگیرد. بررسی بالا (بر اساس عنوان دقیق) به‌درستی این
            // حالت را مجاز می‌داند، اما خود INSERT با خطای دیتابیس مواجه
            // می‌شد. اگر migration مربوطه (حذف آن UNIQUE KEY قدیمی) هنوز روی
            // این پایگاه‌داده اجرا نشده باشد، خطا را با پیام روشن‌تر دوباره
            // پرتاب می‌کنیم تا سردرگم‌کننده نباشد.
            if ((int)$e->errorInfo[1] === 1062) {
                throw new RuntimeException(
                    'DUPLICATE_KEY_CONSTRAINT: احتمالاً migration حذف UNIQUE KEY قدیمی (uniq_student_class_tuition) روی جدول tuitions هنوز اجرا نشده است. فایل accounting_schema.sql را دوباره اجرا کنید.',
                    0, $e
                );
            }
            throw $e;
        }
        $tuitionId = (int)$this->pdo->lastInsertId();

        // همیشه دقیقاً یک ردیف قسط (کل مبلغ) ساخته می‌شود — پیاده‌سازی داخلی، بدون مفهوم قسط در UI
        $this->pdo->prepare("
            INSERT INTO tuition_installments (tuition_id, installment_number, amount, due_date)
            VALUES (?, 1, ?, ?)
        ")->execute([$tuitionId, $totalAmount, $startDate]);

        $this->log('tuition', $tuitionId, 'create', $actorUserId, [
            'student_id' => $studentId, 'class_id' => $classId, 'total_amount' => $totalAmount, 'title' => $title,
        ]);

        // اعمال خودکار تخفیف دائمی دانش‌آموز (در صورت وجود) روی همین شهریه‌ی تازه‌ساخته‌شده
        $appliedDiscount = null;
        if ($applyStandingDiscount) {
            $appliedDiscount = $this->applyStandingDiscountToTuition($studentId, $tuitionId, $actorUserId);
        }

        $finalAmount = $totalAmount - ($appliedDiscount['computed_amount'] ?? 0);

        // پیامک اطلاع‌رسانی بدهی جدید شهریه (مشابه سایر هزینه‌ها). طبق تصمیم
        // کسب‌وکار، اگر این شهریه همراه با هزینه‌ی کتاب در یک ثبت گروهی
        // (createBillingEntry) ساخته می‌شود، پیامک اینجا ارسال نمی‌شود و
        // در عوض createBillingEntry یک پیامک ترکیبی واحد (شهریه+کتاب) ارسال
        // می‌کند تا کاربر دو پیامک جداگانه دریافت نکند.
        if ($sendSms) {
            $this->sendAccountingSms($studentId, 'new_charge', [
                'fee_title'    => $title ?: 'شهریه',
                'amount'       => number_format($finalAmount),
                'student_name' => $this->getStudentName($studentId),
            ]);
        }

        // اعلان داخلی در پیام‌های پنل والد (طبق تصمیم کسب‌وکار: برای همه‌ی
        // تغییرات شهریه، مستقل از اینکه پیامک ارسال شده یا نه)
        $this->notifyParentMessage(
            $studentId,
            'شهریه‌ی جدید ثبت شد',
            'شهریه‌ی «' . ($title ?: 'شهریه') . '» به مبلغ ' . number_format($finalAmount) . ' تومان برای فرزند شما ثبت شد.',
            $actorUserId
        );

        // طبق تصمیم کسب‌وکار: اگر دانش‌آموز از قبل اعتبار (بستانکاری) دارد،
        // قبل از اینکه این شهریه‌ی تازه به‌عنوان بدهی باز بماند، اعتبار
        // موجود خودکار روی آن اعمال می‌شود.
        $this->applyAvailableCreditToOutstanding($studentId, $actorUserId);

        return $tuitionId;
    }

    /**
     * ویرایش یک رکورد شهریه‌ی موجود (رفع تایپو یا مبلغ اشتباه). طبق تصمیم
     * کسب‌وکار، این متد رکورد اصلی (همان id در tuitions/tuition_installments)
     * را مستقیماً به‌روزرسانی می‌کند — نه اینکه آن را حذف و دوباره بسازد —
     * چون payments.installment_id به همین id متصل است (با ON DELETE
     * SET NULL) و بازسازی رکورد، این اتصال را قطع و تاریخچه‌ی پرداخت را
     * خراب می‌کرد. amount_paid (مجموع واقعی پرداخت‌شده) دست‌نخورده باقی
     * می‌ماند و فقط status/مانده بر اساس مبلغ جدید دوباره محاسبه می‌شود.
     *
     * هر تغییر (فیلد، مقدار قبلی، مقدار جدید) در جدول tuition_edit_log
     * ثبت می‌شود تا یک تاریخچه‌ی کامل و غیرقابل‌حذف از اصلاحات وجود داشته
     * باشد — even though رکورد اصلی خودش تغییر می‌کند، این لاگ همان نقش
     * «رکورد اصلاحی جدا» را ایفا می‌کند.
     *
     * @param array $changes می‌تواند شامل هرکدام از: total_amount (int), title (?string), start_date (string), notes (?string)
     * @return array{new_status:string, new_remaining:int} وضعیت و مانده‌ی به‌روزشده
     */
    public function updateTuition(int $tuitionId, array $changes, ?string $reason, int $actorUserId): array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM tuitions WHERE id=?");
        $stmt->execute([$tuitionId]);
        $tuition = $stmt->fetch();
        if (!$tuition) {
            throw new RuntimeException('شهریه یافت نشد.');
        }

        $insStmt = $this->pdo->prepare("SELECT * FROM tuition_installments WHERE tuition_id=? ORDER BY installment_number LIMIT 1");
        $insStmt->execute([$tuitionId]);
        $installment = $insStmt->fetch();
        if (!$installment) {
            throw new RuntimeException('قسط شهریه یافت نشد.');
        }

        $editableFields = ['total_amount', 'title', 'start_date', 'notes'];
        $logRows = [];
        $amountChanged = false;

        $this->pdo->beginTransaction();
        try {
            foreach ($editableFields as $field) {
                if (!array_key_exists($field, $changes)) continue;
                $newValue = $changes[$field];
                $oldValue = $tuition[$field];

                // مقایسه‌ی امن (رشته‌ای) برای تشخیص تغییر واقعی، تا فیلدهای
                // دست‌نخورده در tuition_edit_log ثبت نشوند
                if ((string)($oldValue ?? '') === (string)($newValue ?? '')) continue;

                $this->pdo->prepare("UPDATE tuitions SET {$field} = ? WHERE id = ?")->execute([$newValue, $tuitionId]);
                $logRows[] = [$field, $oldValue, $newValue];
            }

            // اگر مبلغ کل شهریه تغییر کرد، مبلغ قسط (تک) هم باید هماهنگ شود
            if (array_key_exists('total_amount', $changes) && (int)$changes['total_amount'] !== (int)$installment['amount']) {
                $newAmount = (int)$changes['total_amount'];
                $this->pdo->prepare("UPDATE tuition_installments SET amount = ? WHERE id = ?")->execute([$newAmount, $installment['id']]);
                $logRows[] = ['installment_amount', $installment['amount'], $newAmount];
                $amountChanged = true;
            }
            if (array_key_exists('start_date', $changes) && $changes['start_date'] !== $installment['due_date']) {
                $this->pdo->prepare("UPDATE tuition_installments SET due_date = ? WHERE id = ?")->execute([$changes['start_date'], $installment['id']]);
            }

            // (رفع اشکال) تخفیف‌های «درصدی» فعال این قسط با مبلغ جدید دوباره محاسبه می‌شوند؛
            // قبلاً computed_amount / discount_amount قدیمی می‌ماند و مانده‌ی نهایی غلط بود.
            if ($amountChanged) $this->recomputeInstallmentDiscounts((int)$installment['id']);

            // وضعیت بر اساس «مبلغ خالص» (بعد از تخفیف) و amount_paid فعلی دوباره محاسبه می‌شود.
            // اگر پرداخت‌شده از مبلغ خالصِ جدید بیشتر شود (اصلاح رو به پایین بعد از پرداخت)،
            // وضعیت «paid» می‌ماند و مقدار اضافه‌پرداخت در خروجی (overpaid) برگردانده می‌شود.
            $recheckStmt = $this->pdo->prepare("SELECT amount, discount_amount, amount_paid FROM tuition_installments WHERE id=?");
            $recheckStmt->execute([$installment['id']]);
            $recheck = $recheckStmt->fetch();
            $finalAmount = (int)$recheck['amount'];
            $finalNet    = max(0, $finalAmount - (int)($recheck['discount_amount'] ?? 0));
            $finalPaid   = (int)($recheck['amount_paid'] ?? 0);
            $newStatus = $finalPaid <= 0 ? 'pending' : ($finalPaid >= $finalNet ? 'paid' : 'partial');
            $this->pdo->prepare("UPDATE tuition_installments SET status=? WHERE id=?")->execute([$newStatus, $installment['id']]);

            foreach ($logRows as [$field, $old, $new]) {
                $this->pdo->prepare("
                    INSERT INTO tuition_edit_log (tuition_id, field_name, old_value, new_value, reason, edited_by)
                    VALUES (?,?,?,?,?,?)
                ")->execute([$tuitionId, $field, $old !== null ? (string)$old : null, $new !== null ? (string)$new : null, $reason ?: null, $actorUserId]);
            }

            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        $this->log('tuition', $tuitionId, 'update', $actorUserId, ['changes' => $changes, 'reason' => $reason]);

        // طبق الزام کسب‌وکار «بستانکاری باید از کل بدهی خودکار کم شود» (همان کاری که updateCharge می‌کند)
        $this->applyAvailableCreditToOutstanding((int)$tuition['student_id'], $actorUserId);

        if ($logRows) {
            $this->notifyParentMessage(
                (int)$tuition['student_id'],
                'شهریه ویرایش شد',
                'شهریه‌ی «' . ($tuition['title'] ?: 'شهریه') . '» ویرایش شد. مبلغ نهایی جدید: ' . number_format($finalNet) . ' تومان' . ($finalNet !== $finalAmount ? ' (پس از تخفیف)' : '') . ($reason ? ' (دلیل: ' . $reason . ')' : '') . '.',
                $actorUserId
            );
        }

        // مقادیر نهایی بعد از اعمال خودکار اعتبار دوباره خوانده می‌شوند
        $finStmt = $this->pdo->prepare("SELECT amount, discount_amount, amount_paid, status FROM tuition_installments WHERE id=?");
        $finStmt->execute([$installment['id']]);
        $fin = $finStmt->fetch();
        $netNow  = max(0, (int)$fin['amount'] - (int)$fin['discount_amount']);
        $paidNow = (int)($fin['amount_paid'] ?? 0);

        return [
            'new_status'    => (string)$fin['status'],
            'new_remaining' => max(0, $netNow - $paidNow),
            'net_amount'    => $netNow,
            'amount_paid'   => $paidNow,
            'overpaid'      => max(0, $paidNow - $netNow),
        ];
    }

    /**
     * محاسبه‌ی دوباره‌ی تخفیف‌های فعال یک قسط بعد از تغییر مبلغ قسط.
     *   درصدی  ← round(مبلغ × درصد / ۱۰۰)      ثابت ← همان مبلغ ثابت
     * مجموع تخفیف‌ها هیچ‌وقت از مبلغ قسط بیشتر نمی‌شود. computed_amount هر تخفیف و
     * discount_amount قسط (و total_discount شهریه) به‌روز می‌شود. خروجی: مجموع جدید تخفیف.
     */
    private function recomputeInstallmentDiscounts(int $installmentId): int
    {
        $insStmt = $this->pdo->prepare("SELECT tuition_id, amount FROM tuition_installments WHERE id=?");
        $insStmt->execute([$installmentId]);
        $ins = $insStmt->fetch();
        if (!$ins) return 0;
        $amount = (int)$ins['amount'];

        $dStmt = $this->pdo->prepare("
            SELECT id, discount_type, value, computed_amount FROM discounts
            WHERE target_type = 'installment' AND target_id = ? AND removed_at IS NULL ORDER BY id
        ");
        $dStmt->execute([$installmentId]);
        $used = 0;
        foreach ($dStmt->fetchAll() as $d) {
            $raw = $d['discount_type'] === 'percent' ? (int)round($amount * ((float)$d['value']) / 100) : (int)round((float)$d['value']);
            $computed = max(0, min($raw, $amount - $used));
            $used += $computed;
            if ($computed !== (int)$d['computed_amount']) {
                $this->pdo->prepare("UPDATE discounts SET computed_amount = ? WHERE id = ?")->execute([$computed, $d['id']]);
            }
        }
        $this->pdo->prepare("UPDATE tuition_installments SET discount_amount = ? WHERE id = ?")->execute([$used, $installmentId]);
        try {
            $this->pdo->prepare("UPDATE tuitions SET total_discount = ? WHERE id = ?")->execute([$used, (int)$ins['tuition_id']]);
        } catch (Throwable $e) { /* ستون total_discount در برخی نسخه‌ها وجود ندارد */ }
        return $used;
    }

    /**
     * ویرایش یک هزینه‌ی جانبی موجود (کتاب/امتحان جبرانی/...)؛ همان منطق
     * updateTuition را دنبال می‌کند — رکورد اصلی (همان id) به‌روزرسانی
     * می‌شود، payments دست‌نخورده می‌ماند، و هر تغییر در tuition_edit_log
     * ثبت می‌شود.
     */
    public function updateCharge(int $chargeId, array $changes, ?string $reason, int $actorUserId): array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM student_charges WHERE id=?");
        $stmt->execute([$chargeId]);
        $charge = $stmt->fetch();
        if (!$charge) {
            throw new RuntimeException('هزینه یافت نشد.');
        }

        $editableFields = ['amount', 'description', 'due_date', 'fee_type_id'];
        $logRows = [];

        $this->pdo->beginTransaction();
        try {
            foreach ($editableFields as $field) {
                if (!array_key_exists($field, $changes)) continue;
                $newValue = $changes[$field];
                $oldValue = $charge[$field];
                if ((string)($oldValue ?? '') === (string)($newValue ?? '')) continue;

                $this->pdo->prepare("UPDATE student_charges SET {$field} = ? WHERE id = ?")->execute([$newValue, $chargeId]);
                $logRows[] = [$field, $oldValue, $newValue];
            }

            $paidStmt = $this->pdo->prepare("SELECT COALESCE(SUM(amount),0) s FROM payments WHERE charge_id = ?");
            $paidStmt->execute([$chargeId]);
            $paid = (int)$paidStmt->fetch()['s'];
            $finalAmount = array_key_exists('amount', $changes) ? (int)$changes['amount'] : (int)$charge['amount'];
            $newStatus = $paid <= 0 ? 'unpaid' : ($paid >= $finalAmount ? 'paid' : 'partial');
            $this->pdo->prepare("UPDATE student_charges SET status=? WHERE id=?")->execute([$newStatus, $chargeId]);

            foreach ($logRows as [$field, $old, $new]) {
                $this->pdo->prepare("
                    INSERT INTO tuition_edit_log (charge_id, field_name, old_value, new_value, reason, edited_by)
                    VALUES (?,?,?,?,?,?)
                ")->execute([$chargeId, $field, $old !== null ? (string)$old : null, $new !== null ? (string)$new : null, $reason ?: null, $actorUserId]);
            }

            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        $this->log('charge', $chargeId, 'update', $actorUserId, ['changes' => $changes, 'reason' => $reason]);

        // اگر مبلغ هزینه افزایش یافت و دانش‌آموز بستانکار (دارای اعتبار) است،
        // آن اعتبار باید خودکار روی مانده‌ی تازه‌ی این هزینه اعمال شود — طبق
        // الزام کسب‌وکار: «بستانکاری باید از کل بدهی به‌طور خودکار کم شود».
        $this->applyAvailableCreditToOutstanding((int)$charge['student_id'], $actorUserId);

        if ($logRows) {
            $feeName = (string)($this->pdo->query("SELECT name FROM fee_types WHERE id=" . (int)$charge['fee_type_id'])->fetchColumn() ?: 'هزینه');
            $this->notifyParentMessage(
                (int)$charge['student_id'],
                'هزینه ویرایش شد',
                'هزینه‌ی «' . $feeName . '» ویرایش شد. مبلغ نهایی جدید: ' . number_format($finalAmount) . ' تومان' . ($reason ? ' (دلیل: ' . $reason . ')' : '') . '.',
                $actorUserId
            );
        }

        return [
            'new_status'    => $newStatus,
            'new_remaining' => max(0, $finalAmount - $paid),
        ];
    }

    /**
     * حذف کامل و همیشگی یک هزینه‌ی جانبی (کتاب/جزوه/امتحان جبرانی/...).
     * طبق الزام صریح کسب‌وکار: «هزینه‌های جانبی باید قابل حذف کامل باشند»
     * — این تنها استثنای عمدی روی قاعده‌ی «هیچ رکورد مالی هرگز DELETE
     * نمی‌شود» است (در کنار purgeFromWithdrawnDebtors)، و فقط توسط مدیر و
     * پس از تایید صریح در پنل قابل انجام است.
     *
     * برای اینکه هیچ مبلغی «گم» نشود: اگر روی این هزینه پیش‌تر مبلغی
     * پرداخت شده باشد (چه پرداخت واقعی، چه اعمال خودکار اعتبار)، همان
     * مبلغ پیش از حذف به‌عنوان اعتبار (بستانکاری) جدید به حساب دانش‌آموز
     * برگردانده می‌شود تا خودکار روی بدهی‌های دیگرش اعمال شود. سپس ردیف‌های
     * payments مربوط به این هزینه و خود هزینه (به همراه تاریخچه‌ی ویرایش
     * آن در tuition_edit_log که با ON DELETE CASCADE پاک می‌شود) حذف می‌گردند.
     */
    public function deleteCharge(int $chargeId, ?string $reason, int $actorUserId): void
    {
        $stmt = $this->pdo->prepare("SELECT sc.*, ft.name AS fee_name FROM student_charges sc JOIN fee_types ft ON ft.id = sc.fee_type_id WHERE sc.id=?");
        $stmt->execute([$chargeId]);
        $charge = $stmt->fetch();
        if (!$charge) {
            throw new RuntimeException('هزینه یافت نشد.');
        }
        $studentId = (int)$charge['student_id'];

        $paidStmt = $this->pdo->prepare("SELECT COALESCE(SUM(amount),0) s FROM payments WHERE charge_id = ?");
        $paidStmt->execute([$chargeId]);
        $paidTotal = (int)$paidStmt->fetch()['s'];

        $this->pdo->beginTransaction();
        try {
            // اگر مبلغی روی این هزینه پرداخت شده بود، آن را به‌عنوان اعتبار
            // (بستانکاری) به حساب دانش‌آموز برمی‌گردانیم تا چیزی از دست نرود.
            if ($paidTotal > 0) {
                $this->pdo->prepare("
                    INSERT INTO student_credits (student_id, amount, source_type, notes, created_by)
                    VALUES (?,?,?,?,?)
                ")->execute([
                    $studentId, $paidTotal, 'manual_adjustment',
                    'اعتبار حاصل از حذف کامل هزینه‌ی «' . $charge['fee_name'] . '»' . ($reason ? ' — دلیل حذف: ' . $reason : ''),
                    $actorUserId,
                ]);
            }

            // ثبت در تاریخچه‌ی حسابرسی پیش از حذف واقعی (چون بعد از حذف دیگر
            // ردیف charge وجود نخواهد داشت)
            $this->log('charge', $chargeId, 'delete', $actorUserId, [
                'student_id' => $studentId, 'fee_type_id' => (int)$charge['fee_type_id'], 'fee_name' => $charge['fee_name'],
                'amount' => (int)$charge['amount'], 'paid_total' => $paidTotal, 'reason' => $reason,
            ]);

            $this->pdo->prepare("DELETE FROM payments WHERE charge_id = ?")->execute([$chargeId]);
            $this->pdo->prepare("DELETE FROM student_charges WHERE id = ?")->execute([$chargeId]);

            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        // اعتبار احتمالی تازه (از پرداختی برگشتی) را خودکار روی بدهی‌های
        // باز دیگر دانش‌آموز اعمال کن — طبق الزام «بستانکاری باید از کل
        // بدهی به‌طور خودکار کم شود».
        $this->applyAvailableCreditToOutstanding($studentId, $actorUserId);

        $msg = 'هزینه‌ی «' . $charge['fee_name'] . '» (' . number_format((int)$charge['amount']) . ' تومان) توسط مدیریت به‌طور کامل حذف شد.';
        if ($paidTotal > 0) {
            $msg .= ' مبلغ ' . number_format($paidTotal) . ' تومانِ پرداخت‌شده‌ی قبلی، به‌عنوان اعتبار به حساب شما منظور شد.';
        }
        if ($reason) {
            $msg .= ' (دلیل: ' . $reason . ')';
        }
        $this->notifyParentMessage($studentId, 'هزینه حذف شد', $msg, $actorUserId);
    }

    /**
     * اگر دانش‌آموز تخفیف دائمی تعریف‌شده در پروفایلش داشته باشد، آن را
     * روی قسط (تک) شهریه‌ی داده‌شده اعمال می‌کند. این متد از داخل
     * createTuitionForStudent صدا زده می‌شود تا محاسبه‌ی تخفیف هر بار که
     * شهریه‌ی جدیدی برای کلاس ساخته می‌شود، خودکار انجام شود.
     *
     * @return array{computed_amount:int}|null جزئیات تخفیف اعمال‌شده، یا null اگر دانش‌آموز تخفیف دائمی نداشت
     */
    private function applyStandingDiscountToTuition(int $studentId, int $tuitionId, int $actorUserId): ?array
    {
        $stmt = $this->pdo->prepare("SELECT standing_discount_type, standing_discount_value FROM students WHERE id=?");
        $stmt->execute([$studentId]);
        $student = $stmt->fetch();
        if (!$student || !$student['standing_discount_type'] || $student['standing_discount_value'] === null) {
            return null;
        }

        $insStmt = $this->pdo->prepare("SELECT id FROM tuition_installments WHERE tuition_id=? ORDER BY id LIMIT 1");
        $insStmt->execute([$tuitionId]);
        $installmentId = $insStmt->fetchColumn();
        if (!$installmentId) return null;

        try {
            $discountId = $this->applyDiscount(
                'installment',
                (int)$installmentId,
                $student['standing_discount_type'],
                (float)$student['standing_discount_value'],
                'تخفیف دائمی ثبت‌شده در پروفایل دانش‌آموز (اعمال خودکار)',
                $actorUserId
            );
            $row = $this->pdo->prepare("SELECT computed_amount FROM discounts WHERE id=?");
            $row->execute([$discountId]);
            return ['computed_amount' => (int)$row->fetchColumn()];
        } catch (Throwable $e) {
            // اگر به هر دلیلی اعمال تخفیف ممکن نشد، ساخت شهریه را متوقف نمی‌کنیم
            return null;
        }
    }

    /**
     * تنظیم/به‌روزرسانی تخفیف دائمی یک دانش‌آموز (فقط مدیر). این تخفیف
     * از این پس، هر بار که شهریه‌ی جدیدی برای این دانش‌آموز ساخته شود،
     * به‌طور خودکار روی آن اعمال می‌شود.
     */
    public function setStandingDiscount(int $studentId, ?string $discountType, ?float $value, ?string $note, int $actorUserId): void
    {
        if ($discountType !== null && !in_array($discountType, ['percent', 'fixed'], true)) {
            throw new InvalidArgumentException('نوع تخفیف نامعتبر است.');
        }
        $this->pdo->prepare("
            UPDATE students SET standing_discount_type=?, standing_discount_value=?, standing_discount_note=? WHERE id=?
        ")->execute([$discountType, $value, $note ?: null, $studentId]);

        $this->log('student', $studentId, 'update', $actorUserId, [
            'standing_discount_type' => $discountType, 'standing_discount_value' => $value,
        ]);
    }

    public function getStandingDiscount(int $studentId): ?array
    {
        $stmt = $this->pdo->prepare("
            SELECT standing_discount_type, standing_discount_value, standing_discount_note FROM students WHERE id=?
        ");
        $stmt->execute([$studentId]);
        $row = $stmt->fetch();
        if (!$row || !$row['standing_discount_type'] || $row['standing_discount_value'] === null) {
            return null;
        }
        return [
            'type'  => $row['standing_discount_type'],
            'value' => (float)$row['standing_discount_value'],
            'note'  => $row['standing_discount_note'],
        ];
    }

    /**
     * تنظیم/به‌روزرسانی تخفیف دائمی «شهریه کتاب» یک دانش‌آموز (فقط مدیر).
     * دقیقاً هم‌رفتار setStandingDiscount است، با این تفاوت که فقط روی
     * هزینه‌های نوع «شهریه کتاب» اعمال می‌شود، نه شهریه‌ی اصلی. از این
     * پس، هر بار هزینه‌ی کتاب جدیدی برای این دانش‌آموز ثبت شود، این
     * تخفیف به‌طور خودکار روی آن اعمال می‌شود.
     */
    public function setStandingBookDiscount(int $studentId, ?string $discountType, ?float $value, ?string $note, int $actorUserId): void
    {
        if ($discountType !== null && !in_array($discountType, ['percent', 'fixed'], true)) {
            throw new InvalidArgumentException('نوع تخفیف نامعتبر است.');
        }
        $this->pdo->prepare("
            UPDATE students SET standing_book_discount_type=?, standing_book_discount_value=?, standing_book_discount_note=? WHERE id=?
        ")->execute([$discountType, $value, $note ?: null, $studentId]);

        $this->log('student', $studentId, 'update', $actorUserId, [
            'standing_book_discount_type' => $discountType, 'standing_book_discount_value' => $value,
        ]);
    }

    public function getStandingBookDiscount(int $studentId): ?array
    {
        $stmt = $this->pdo->prepare("
            SELECT standing_book_discount_type, standing_book_discount_value, standing_book_discount_note FROM students WHERE id=?
        ");
        $stmt->execute([$studentId]);
        $row = $stmt->fetch();
        if (!$row || !$row['standing_book_discount_type'] || $row['standing_book_discount_value'] === null) {
            return null;
        }
        return [
            'type'  => $row['standing_book_discount_type'],
            'value' => (float)$row['standing_book_discount_value'],
            'note'  => $row['standing_book_discount_note'],
        ];
    }

    /**
     * اگر دانش‌آموز تخفیف دائمی «شهریه کتاب» تعریف‌شده در پروفایلش داشته
     * باشد، آن را روی هزینه‌ی کتابِ تازه‌ساخته‌شده اعمال می‌کند. این متد
     * از داخل chargeStudent صدا زده می‌شود، فقط وقتی نوع هزینه «کتاب»
     * باشد — دقیقاً هم‌الگو با applyStandingDiscountToTuition برای شهریه.
     */
    private function applyStandingBookDiscountToCharge(int $studentId, int $chargeId, int $actorUserId): ?array
    {
        $stmt = $this->pdo->prepare("SELECT standing_book_discount_type, standing_book_discount_value FROM students WHERE id=?");
        $stmt->execute([$studentId]);
        $student = $stmt->fetch();
        if (!$student || !$student['standing_book_discount_type'] || $student['standing_book_discount_value'] === null) {
            return null;
        }

        try {
            $discountId = $this->applyDiscount(
                'charge',
                $chargeId,
                $student['standing_book_discount_type'],
                (float)$student['standing_book_discount_value'],
                'تخفیف دائمی شهریه کتاب ثبت‌شده در پروفایل دانش‌آموز (اعمال خودکار)',
                $actorUserId
            );
            $row = $this->pdo->prepare("SELECT computed_amount FROM discounts WHERE id=?");
            $row->execute([$discountId]);
            return ['computed_amount' => (int)$row->fetchColumn()];
        } catch (Throwable $e) {
            // اگر به هر دلیلی اعمال تخفیف ممکن نشد، ساخت هزینه را متوقف نمی‌کنیم
            return null;
        }
    }

    private function getStudentName(int $studentId): string
    {
        $stmt = $this->pdo->prepare("SELECT full_name FROM students WHERE id=?");
        $stmt->execute([$studentId]);
        return $stmt->fetchColumn() ?: '';
    }

    /**
     * مبلغ نهایی یک شهریه پس از کسر تخفیف‌های فعال (برای متن پیامک ترکیبی
     * شهریه+کتاب در createBillingEntry).
     */
    private function getTuitionFinalAmount(int $tuitionId): int
    {
        $stmt = $this->pdo->prepare("SELECT id, amount FROM tuition_installments WHERE tuition_id=? ORDER BY id LIMIT 1");
        $stmt->execute([$tuitionId]);
        $installment = $stmt->fetch();
        if (!$installment) return 0;

        $discStmt = $this->pdo->prepare("
            SELECT COALESCE(SUM(computed_amount), 0) FROM discounts
            WHERE target_type = 'installment' AND target_id = ? AND removed_at IS NULL
        ");
        $discStmt->execute([$installment['id']]);
        $discountTotal = (int)$discStmt->fetchColumn();

        return max(0, (int)$installment['amount'] - $discountTotal);
    }

    /**
     * ثبت گروهی چند ردیف هزینه (شهریه + کتاب + امتحان جبرانی + هر مورد
     * سفارشی دیگر) در یک عملیات، برای همه‌ی دانش‌آموزان فعال یک کلاس
     * (رفتار پیش‌فرض) یا فقط برای یک دانش‌آموز مشخص (برای موارد استثنا:
     * تخفیف، هزینه‌ی ویژه، تنظیم فردی).
     *
     * ساختار $items: آرایه‌ای از
     *   ['kind' => 'tuition', 'amount' => int, 'title' => ?string, 'start_date' => 'Y-m-d']
     *   یا
     *   ['kind' => 'fee', 'fee_type_id' => int, 'amount' => int, 'title' => ?string, 'description' => ?string, 'due_date' => ?string]
     *
     * @return array{tuition_ids: int[], charge_ids: int[], skipped_students: array} خلاصه‌ی نتیجه
     */
    public function createBillingEntry(?int $classId, ?int $singleStudentId, array $items, ?string $notes, int $actorUserId): array
    {
        // دامنه‌ی دانش‌آموزان هدف: یا کل اعضای فعال کلاس (پیش‌فرض)، یا فقط یک دانش‌آموز مشخص (استثنا)
        if ($singleStudentId) {
            $studentIds = [$singleStudentId];
        } else {
            $stmt = $this->pdo->prepare("
                SELECT s.id FROM class_students cs
                JOIN students s ON s.id = cs.student_id
                WHERE cs.class_id = ? AND cs.is_active = 1 AND s.is_active = 1
            ");
            $stmt->execute([$classId]);
            $studentIds = array_map('intval', array_column($stmt->fetchAll(), 'id'));
        }

        $tuitionIds = [];
        $chargeIds  = [];
        $skipped    = []; // ['student_id' => x, 'reason' => 'ALREADY_EXISTS']

        // برای نمایش یکپارچه (یک کارت مالی به‌ازای هر رکورد شهریه، شامل
        // هزینه‌های جانبی همراهش)، ابتدا آیتم شهریه را (اگر در این ثبت
        // وجود داشته باشد) برای هر دانش‌آموز می‌سازیم تا tuition_id آن را
        // داشته باشیم، سپس همه‌ی آیتم‌های هزینه‌ی همین ثبت را با همان
        // tuition_id ذخیره می‌کنیم. اگر ثبت شامل هیچ آیتم شهریه‌ای نباشد
        // (مثلاً فقط یک هزینه‌ی جانبی مستقل)، هزینه‌ها با tuition_id=NULL
        // ثبت می‌شوند و در «سایر هزینه‌ها» (بدون شهریه‌ی مرتبط) نمایش
        // داده خواهند شد.
        $tuitionItem = null;
        $feeItems = [];
        foreach ($items as $item) {
            if (($item['kind'] ?? '') === 'tuition') {
                $tuitionItem = $item; // طبق فرم فعلی، حداکثر یک آیتم شهریه در هر ثبت وجود دارد
            } else {
                $feeItems[] = $item;
            }
        }

        foreach ($studentIds as $studentId) {
            $studentTuitionId = null;
            $tuitionFinalAmount = 0;
            $bookAmount = 0;
            $bookTitle = null;

            if ($tuitionItem !== null) {
                try {
                    // sendSms=false: پیامک شهریه اینجا فرستاده نمی‌شود، چون اگر
                    // هزینه‌ی کتاب هم در همین ثبت باشد باید با آن در یک پیامک
                    // واحد ترکیب شود (طبق تصمیم کسب‌وکار). پیامک واقعی پایین‌تر
                    // در همین حلقه ارسال می‌شود.
                    $studentTuitionId = $this->createTuitionForStudent(
                        $studentId,
                        (int)$classId,
                        (int)$tuitionItem['amount'],
                        $tuitionItem['start_date'],
                        $tuitionItem['title'] ?? null,
                        $notes,
                        $actorUserId,
                        true,
                        false
                    );
                    $tuitionIds[] = $studentTuitionId;
                    $tuitionFinalAmount = $this->getTuitionFinalAmount($studentTuitionId);
                } catch (RuntimeException $e) {
                    if ($e->getMessage() === 'ALREADY_EXISTS') {
                        $skipped[] = ['student_id' => $studentId, 'reason' => 'ALREADY_EXISTS'];
                        // توجه: حتی اگر شهریه از قبل موجود بود (تکراری)، هزینه‌های
                        // جانبی همین ثبت را همچنان بدون اتصال به شهریه (tuition_id=NULL)
                        // ثبت می‌کنیم تا داده‌ای گم نشود؛ ادمین می‌تواند بعداً بررسی کند.
                    } else {
                        throw $e;
                    }
                }
            }

            foreach ($feeItems as $item) {
                $feeTypeId = (int)$item['fee_type_id'];
                $chargeId = $this->chargeStudent(
                    $studentId,
                    $classId,
                    $feeTypeId,
                    (int)$item['amount'],
                    $item['description'] ?? null,
                    $item['due_date'] ?? null,
                    $actorUserId,
                    $studentTuitionId,
                    false // sendSms=false: در پیامک ترکیبی پایین‌تر لحاظ می‌شود
                );
                $chargeIds[] = $chargeId;

                // اگر این هزینه از نوع کتاب است و به یک شهریه‌ی تازه‌ساخته
                // در همین ثبت متصل شده، مبلغش را برای پیامک ترکیبی جمع بزن.
                // هزینه‌ی کتاب که مستقل (بدون شهریه‌ی همراه) ثبت شود اصلاً
                // پیامک نمی‌گیرد (طبق الزام کسب‌وکار).
                if ($studentTuitionId !== null) {
                    $catStmt = $this->pdo->prepare("SELECT name, category FROM fee_types WHERE id=?");
                    $catStmt->execute([$feeTypeId]);
                    $feeType = $catStmt->fetch();
                    if ($feeType && $feeType['category'] === 'book') {
                        $bookAmount += (int)$item['amount'];
                        $bookTitle = $feeType['name'];
                    }
                }
            }

            // پیامک ترکیبی واحد: شهریه + کتاب (اگر وجود داشت) در یک پیام
            if ($studentTuitionId !== null) {
                $combinedAmount = $tuitionFinalAmount + $bookAmount;
                $feeTitle = $bookAmount > 0
                    ? ($tuitionItem['title'] ?: 'شهریه') . ' و ' . ($bookTitle ?: 'کتاب')
                    : ($tuitionItem['title'] ?: 'شهریه');

                $this->sendAccountingSms($studentId, 'new_charge', [
                    'fee_title'    => $feeTitle,
                    'amount'       => number_format($combinedAmount),
                    'student_name' => $this->getStudentName($studentId),
                ]);
            }
        }

        return ['tuition_ids' => $tuitionIds, 'charge_ids' => $chargeIds, 'skipped_students' => $skipped, 'student_count' => count($studentIds)];
    }

    /**
     * افزودن یک هزینه به همه‌ی دانش‌آموزان فعال یک کلاس + ارسال پیامک به هرکدام.
     * @return int[] لیست id هزینه‌های ایجادشده
     */
    public function chargeWholeClass(int $classId, int $feeTypeId, int $amount, ?string $description, ?string $dueDate, int $actorUserId): array
    {
        $studentsStmt = $this->pdo->prepare("
            SELECT s.id FROM class_students cs
            JOIN students s ON s.id = cs.student_id
            WHERE cs.class_id = ? AND cs.is_active = 1 AND s.is_active = 1
        ");
        $studentsStmt->execute([$classId]);
        $studentIds = array_column($studentsStmt->fetchAll(), 'id');

        $createdIds = [];
        foreach ($studentIds as $studentId) {
            $createdIds[] = $this->chargeStudent((int)$studentId, $classId, $feeTypeId, $amount, $description, $dueDate, $actorUserId);
        }
        return $createdIds;
    }

    /**
     * افزودن یک هزینه به یک دانش‌آموز مشخص + ارسال پیامک به والدین.
     * $tuitionId (اختیاری): اگر این هزینه به یک رکورد شهریه‌ی مشخص تعلق
     * دارد (مثلاً هزینه‌ی کتابی که همراه شهریه‌ی همان ترم ثبت شده)، شناسه‌ی
     * آن شهریه را بده تا در کارت مالی یکپارچه‌ی همان شهریه نمایش داده شود.
     * اگر NULL باشد، این هزینه مستقل از هر شهریه‌ای است.
     */
    public function chargeStudent(int $studentId, ?int $classId, int $feeTypeId, int $amount, ?string $description, ?string $dueDate, int $actorUserId, ?int $tuitionId = null, bool $sendSms = true): int
    {
        $stmt = $this->pdo->prepare("
            INSERT INTO student_charges (student_id, class_id, tuition_id, fee_type_id, description, amount, due_date, created_by)
            VALUES (?,?,?,?,?,?,?,?)
        ");
        $stmt->execute([$studentId, $classId, $tuitionId, $feeTypeId, $description ?: null, $amount, $dueDate ?: null, $actorUserId]);
        $chargeId = (int)$this->pdo->lastInsertId();

        $this->log('charge', $chargeId, 'create', $actorUserId, [
            'student_id' => $studentId, 'class_id' => $classId, 'tuition_id' => $tuitionId, 'fee_type_id' => $feeTypeId, 'amount' => $amount,
        ]);

        // اگر این هزینه از نوع «شهریه کتاب» است و دانش‌آموز تخفیف دائمی
        // کتاب در پروفایلش تعریف شده، آن تخفیف را خودکار روی همین هزینه
        // اعمال کن — دقیقاً مثل رفتار تخفیف دائمی شهریه، اما مخصوص کتاب.
        $feeCategoryStmt = $this->pdo->prepare("SELECT category FROM fee_types WHERE id=?");
        $feeCategoryStmt->execute([$feeTypeId]);
        if ($feeCategoryStmt->fetchColumn() === 'book') {
            $this->applyStandingBookDiscountToCharge($studentId, $chargeId, $actorUserId);
        }

        $this->notifyNewCharge($chargeId, $actorUserId, $sendSms);

        // اعمال خودکار اعتبار موجود (اگر دانش‌آموز بستانکار است) روی این
        // هزینه‌ی تازه، پیش از اینکه به‌عنوان بدهی باز نمایش داده شود
        $this->applyAvailableCreditToOutstanding($studentId, $actorUserId);

        return $chargeId;
    }

    // =================================================================
    // مانده حساب / خلاصه مالی یک دانش‌آموز
    // =================================================================

    /**
     * خلاصه‌ی مالی کامل یک دانش‌آموز: مجموع بدهی، مجموع پرداختی، مانده،
     * و لیست ردیف‌های صورتحساب (هر شهریه/قسط و هر هزینه‌ی دیگر روی یک ردیف).
     */
    public function getStudentStatement(int $studentId): array
    {
        $rows = [];
        $totalCharge = 0;
        $totalPaid = 0;
        $totalDiscount = 0;

        // جمع‌های تفکیکی «شهریه‌ی پایه» در برابر «هزینه‌های جانبی» (کتاب،
        // جزوه، امتحان جبرانی، ثبت‌نام، سایر)؛ برای نمایش یک کارت مالی
        // یکپارچه (شهریه‌ی پایه + هزینه‌های جانبی + مجموع + پرداختی + مانده)
        // در پنل دانش‌آموز/والد و بخش جستجوی حسابداری منشی، بدون نیاز به دو
        // کارت جدا.
        $tuitionCharge = 0; $tuitionPaid = 0; $tuitionDiscount = 0;
        $feesCharge    = 0; $feesPaid    = 0; $feesDiscount    = 0;

        // ردیف‌های شهریه (هر شهریه اکنون یک ردیفِ یک‌جا است، بدون مفهوم قسط در نمایش)
        $stmt = $this->pdo->prepare("
            SELECT ti.*, t.class_id, t.title AS tuition_title, c.name AS class_name, t.total_amount AS tuition_total, t.created_at AS tuition_created_at
            FROM tuition_installments ti
            JOIN tuitions t ON t.id = ti.tuition_id
            JOIN classes c ON c.id = t.class_id
            WHERE t.student_id = ?
            ORDER BY ti.due_date
        ");
        $stmt->execute([$studentId]);
        foreach ($stmt->fetchAll() as $ins) {
            $original  = (int)$ins['amount'];
            $discount  = (int)($ins['discount_amount'] ?? 0);
            $net       = max(0, $original - $discount);
            $paid = (int)($ins['amount_paid'] ?? ($ins['status'] === 'paid' ? $net : 0));
            $remaining = max(0, $net - $paid);

            $displayTitle = $ins['tuition_title'] ?: ('شهریه — ' . $ins['class_name']);

            $rows[] = [
                'type'            => 'tuition_installment',
                'category'        => 'tuition',
                'ref_id'          => (int)$ins['id'],
                'title'           => $displayTitle,
                'class_name'      => $ins['class_name'],
                'amount'          => $original,
                'original_amount' => $original,
                'final_amount'    => $net,
                'discount'        => $discount,
                'paid'            => $paid,
                'remaining'       => $remaining,
                'due_date'    => $ins['due_date'],
                'created_at'  => $ins['tuition_created_at'] ?? null,
                'status'      => $ins['status'],
            ];
            $totalCharge   += (int)$ins['amount'];
            $totalDiscount += (int)($ins['discount_amount'] ?? 0);
            $totalPaid     += $paid;

            $tuitionCharge   += (int)$ins['amount'];
            $tuitionDiscount += $discount;
            $tuitionPaid     += $paid;
        }

        // ردیف‌های سایر هزینه‌ها (کتاب/جزوه/امتحان جبرانی/ثبت‌نام/سفارشی)
        $stmt = $this->pdo->prepare("
            SELECT sc.*, ft.name AS fee_name, ft.category AS fee_category, c.name AS class_name
            FROM student_charges sc
            JOIN fee_types ft ON ft.id = sc.fee_type_id
            LEFT JOIN classes c ON c.id = sc.class_id
            WHERE sc.student_id = ?
            ORDER BY sc.created_at
        ");
        $stmt->execute([$studentId]);
        foreach ($stmt->fetchAll() as $ch) {
            $chargeOriginal = (int)$ch['amount'];
            $chargeDiscount = (int)$ch['discount_amount'];
            $net = max(0, $chargeOriginal - $chargeDiscount);
            $paidStmt = $this->pdo->prepare("SELECT COALESCE(SUM(amount),0) s FROM payments WHERE charge_id = ?");
            $paidStmt->execute([$ch['id']]);
            $paid = (int)$paidStmt->fetch()['s'];
            $remaining = max(0, $net - $paid);

            $rows[] = [
                'type'            => 'charge',
                'category'        => $ch['fee_category'],
                'ref_id'          => (int)$ch['id'],
                'title'           => $ch['fee_name'] . ($ch['description'] ? ' — ' . $ch['description'] : ''),
                'class_name'      => $ch['class_name'],
                'amount'          => $chargeOriginal,
                'original_amount' => $chargeOriginal,
                'final_amount'    => $net,
                'discount'        => $chargeDiscount,
                'paid'            => $paid,
                'remaining'       => $remaining,
                'due_date'   => $ch['due_date'],
                'created_at' => $ch['created_at'] ?? null,
                'status'     => $ch['status'],
            ];
            $totalCharge   += $chargeOriginal;
            $totalDiscount += $chargeDiscount;
            $totalPaid     += $paid;

            $feesCharge   += $chargeOriginal;
            $feesDiscount += $chargeDiscount;
            $feesPaid     += $paid;
        }

        usort($rows, fn($a, $b) => strcmp((string)$a['due_date'], (string)$b['due_date']));

        return [
            'rows'           => $rows,
            'total_charge'   => $totalCharge,
            'total_discount' => $totalDiscount,
            'total_paid'     => $totalPaid,
            // خلاصه‌ی تفکیکی برای کارت مالی یکپارچه: شهریه‌ی پایه در برابر
            // مجموع هزینه‌های جانبی (کتاب/جزوه/امتحان جبرانی/سایر)
            'tuition_summary' => [
                'charge'    => $tuitionCharge,
                'discount'  => $tuitionDiscount,
                'net'       => max(0, $tuitionCharge - $tuitionDiscount),
                'paid'      => $tuitionPaid,
                'remaining' => max(0, $tuitionCharge - $tuitionDiscount - $tuitionPaid),
            ],
            'fees_summary' => [
                'charge'    => $feesCharge,
                'discount'  => $feesDiscount,
                'net'       => max(0, $feesCharge - $feesDiscount),
                'paid'      => $feesPaid,
                'remaining' => max(0, $feesCharge - $feesDiscount - $feesPaid),
            ],
            'balance'        => max(0, $totalCharge - $totalDiscount - $totalPaid),
        ];
    }

    public function getStudentBalance(int $studentId): int
    {
        return $this->getStudentStatement($studentId)['balance'];
    }

    /**
     * خلاصه‌ی مالی «یک کارت به‌ازای هر رکورد شهریه» — برای پنل دانش‌آموز/
     * والد و جستجوی حسابداری منشی. برخلاف getStudentStatement() (که یک
     * لیست تخت از همه‌ی ردیف‌ها برمی‌گرداند و پایه‌ی جریان پرداخت آنلاین
     * است و نباید تغییر کند)، این متد رکوردهای شهریه را با هزینه‌های
     * جانبیِ متصل به همان شهریه (از طریق student_charges.tuition_id)
     * گروه‌بندی می‌کند تا هر شهریه (مثلاً «ترم بهار») دقیقاً یک کارت شامل
     * شهریه‌ی پایه + هزینه‌های جانبی همان ترم + جمع کل + پرداختی + مانده
     * را نشان دهد.
     *
     * هزینه‌های جانبی که به هیچ شهریه‌ای متصل نیستند (tuition_id=NULL —
     * مثلاً هزینه‌های ثبت‌شده پیش از این قابلیت، یا هزینه‌های مستقل ثبت‌شده
     * از admin/charges.php) در یک کارت جداگانه‌ی «سایر هزینه‌ها» قرار
     * می‌گیرند تا هیچ داده‌ای گم یا پنهان نشود.
     *
     * @return array{cards: array, other_charges: array, total_balance: int}
     */
    public function getStudentTuitionCards(int $studentId): array
    {
        // ۱) همه‌ی رکوردهای شهریه‌ی این دانش‌آموز (هرکدام یک کارت پایه)
        $stmt = $this->pdo->prepare("
            SELECT t.*, c.name AS class_name
            FROM tuitions t
            JOIN classes c ON c.id = t.class_id
            WHERE t.student_id = ?
            ORDER BY t.start_date DESC, t.id DESC
        ");
        $stmt->execute([$studentId]);
        $tuitions = $stmt->fetchAll();

        $cards = [];
        $cardByTuitionId = [];

        foreach ($tuitions as $t) {
            $tuitionId = (int)$t['id'];

            // قسط شهریه (طبق طراحی فعلی همیشه یک قسط یک‌جا در installments_count=1)
            $insStmt = $this->pdo->prepare("SELECT * FROM tuition_installments WHERE tuition_id=? ORDER BY installment_number LIMIT 1");
            $insStmt->execute([$tuitionId]);
            $ins = $insStmt->fetch();

            $tuitionAmount   = $ins ? (int)$ins['amount'] : (int)$t['total_amount'];
            $tuitionDiscount = $ins ? (int)($ins['discount_amount'] ?? 0) : (int)($t['total_discount'] ?? 0);
            $tuitionNet      = max(0, $tuitionAmount - $tuitionDiscount);
            $tuitionPaid     = $ins ? (int)($ins['amount_paid'] ?? ($ins['status'] === 'paid' ? $tuitionNet : 0)) : 0;

            $card = [
                'tuition_id'       => $tuitionId,
                'title'            => $t['title'] ?: ('شهریه — ' . $t['class_name']),
                'class_name'       => $t['class_name'],
                'created_at'       => $t['created_at'],
                'start_date'       => $t['start_date'],
                'base_tuition'     => [
                    'amount'    => $tuitionAmount,
                    'discount'  => $tuitionDiscount,
                    'net'       => $tuitionNet,
                    'paid'      => $tuitionPaid,
                    'remaining' => max(0, $tuitionNet - $tuitionPaid),
                    'status'    => $ins['status'] ?? 'pending',
                    'ref_id'    => $ins ? (int)$ins['id'] : null,
                ],
                'fees' => [], // هزینه‌های جانبی همین شهریه، در ادامه پر می‌شود
                'total_charge'   => $tuitionAmount,
                'total_discount' => $tuitionDiscount,
                'total_paid'     => $tuitionPaid,
            ];

            $cards[] = $card;
            $cardByTuitionId[$tuitionId] = count($cards) - 1; // ایندکس در آرایه‌ی $cards
        }

        // ۲) همه‌ی هزینه‌های جانبی این دانش‌آموز — هرکدام یا به یک شهریه
        // (tuition_id) متصل می‌شود، یا (اگر NULL بود) به سطل «سایر هزینه‌ها»
        $stmt = $this->pdo->prepare("
            SELECT sc.*, ft.name AS fee_name, ft.category AS fee_category
            FROM student_charges sc
            JOIN fee_types ft ON ft.id = sc.fee_type_id
            WHERE sc.student_id = ?
            ORDER BY sc.created_at
        ");
        $stmt->execute([$studentId]);
        $charges = $stmt->fetchAll();

        $otherCharges = [];
        $otherTotal = ['charge' => 0, 'discount' => 0, 'paid' => 0];

        foreach ($charges as $ch) {
            $chargeOriginal = (int)$ch['amount'];
            $chargeDiscount = (int)$ch['discount_amount'];
            $net = max(0, $chargeOriginal - $chargeDiscount);
            $paidStmt = $this->pdo->prepare("SELECT COALESCE(SUM(amount),0) s FROM payments WHERE charge_id = ?");
            $paidStmt->execute([$ch['id']]);
            $paid = (int)$paidStmt->fetch()['s'];
            $remaining = max(0, $net - $paid);

            $feeRow = [
                'ref_id'      => (int)$ch['id'],
                'title'       => $ch['fee_name'] . ($ch['description'] ? ' — ' . $ch['description'] : ''),
                'category'    => $ch['fee_category'],
                'amount'      => $chargeOriginal,
                'discount'    => $chargeDiscount,
                'net'         => $net,
                'paid'        => $paid,
                'remaining'   => $remaining,
                'status'      => $ch['status'],
                'due_date'    => $ch['due_date'],
                'created_at'  => $ch['created_at'],
            ];

            $tuitionId = $ch['tuition_id'] !== null ? (int)$ch['tuition_id'] : null;

            if ($tuitionId !== null && isset($cardByTuitionId[$tuitionId])) {
                $idx = $cardByTuitionId[$tuitionId];
                $cards[$idx]['fees'][] = $feeRow;
                $cards[$idx]['total_charge']   += $chargeOriginal;
                $cards[$idx]['total_discount'] += $chargeDiscount;
                $cards[$idx]['total_paid']     += $paid;
            } else {
                // یا tuition_id اصلاً ثبت نشده (هزینه‌ی مستقل)، یا شهریه‌ی
                // مرتبط حذف شده (ON DELETE SET NULL) — در هر دو حالت این
                // هزینه در «سایر هزینه‌ها» نمایش داده می‌شود، نه اینکه گم شود
                $otherCharges[] = $feeRow;
                $otherTotal['charge']   += $chargeOriginal;
                $otherTotal['discount'] += $chargeDiscount;
                $otherTotal['paid']     += $paid;
            }
        }

        // جمع نهایی هر کارت (مانده = جمع کل - پرداختی)
        $totalBalance = 0;
        foreach ($cards as &$card) {
            $card['total_net']       = max(0, $card['total_charge'] - $card['total_discount']);
            $card['total_remaining'] = max(0, $card['total_net'] - $card['total_paid']);
            $card['payment_status']  = $card['total_remaining'] <= 0 ? 'paid' : ($card['total_paid'] > 0 ? 'partial' : 'unpaid');
            $totalBalance += $card['total_remaining'];
        }
        unset($card);

        $otherNet = max(0, $otherTotal['charge'] - $otherTotal['discount']);
        $otherRemaining = max(0, $otherNet - $otherTotal['paid']);
        $totalBalance += $otherRemaining;

        return [
            'cards' => $cards,
            'other_charges' => [
                'items'     => $otherCharges,
                'charge'    => $otherTotal['charge'],
                'discount'  => $otherTotal['discount'],
                'net'       => $otherNet,
                'paid'      => $otherTotal['paid'],
                'remaining' => $otherRemaining,
            ],
            'total_balance' => $totalBalance,
        ];
    }

    /**
     * پروفایل مالی کامل و یکپارچه‌ی یک دانش‌آموز — نقطه‌ی مرکزی برای صفحه‌ی
     * جستجوی حسابداری (Accounting Search). شامل اطلاعات دانش‌آموز، کلاس‌های
     * فعلی، همه‌ی کارت‌های شهریه (از getStudentTuitionCards)، و کل
     * تاریخچه‌ی پرداخت — همه در یک فراخوانی، برای اینکه این صفحه واقعاً
     * «تنها محل» مدیریت اطلاعات مالی دانش‌آموز باشد.
     */
    public function getStudentFinancialProfile(int $studentId): ?array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM students WHERE id=?");
        $stmt->execute([$studentId]);
        $student = $stmt->fetch();
        if (!$student) return null;

        // کلاس‌های فعلی (فعال) این دانش‌آموز، به همراه ترم هرکدام — یک
        // دانش‌آموز می‌تواند هم‌زمان در چند کلاس باشد
        $classStmt = $this->pdo->prepare("
            SELECT c.id, c.name, t.title AS term_title
            FROM class_students cs
            JOIN classes c ON c.id = cs.class_id
            LEFT JOIN terms t ON t.id = c.term_id
            WHERE cs.student_id = ? AND cs.is_active = 1
            ORDER BY c.name
        ");
        $classStmt->execute([$studentId]);
        $classes = $classStmt->fetchAll();

        $cardsData = $this->getStudentTuitionCards($studentId);

        // تاریخچه‌ی کامل پرداخت‌ها (هم بابت شهریه، هم بابت هزینه‌های جانبی)،
        // گروه‌بندی‌شده به‌ازای «هر پرداخت» — طبق الزام کسب‌وکار: یک پرداخت
        // که پشت‌صحنه روی چند ردیف بدهی اعمال شده، اینجا فقط یک ردیف
        // (با مجموع مبلغ و یک لینک رسید) نمایش داده می‌شود.
        $paymentHistory = $this->getStudentPaymentHistoryGrouped($studentId, false);

        return [
            'student'         => $student,
            'classes'         => $classes,
            'cards'           => $cardsData['cards'],
            'other_charges'   => $cardsData['other_charges'],
            'total_balance'   => $cardsData['total_balance'],
            'payment_history' => $paymentHistory,
            'credit_balance'  => $this->getStudentCreditBalance($studentId),
        ];
    }

    /**
     * لیست دقیق ردیف‌های بدهکار یک دانش‌آموز (هم اقساط شهریه‌ی دیگر، هم
     * هزینه‌های جانبی مثل کتاب/امتحان جبرانی) به همراه مبلغ باقیمانده‌ی
     * هرکدام. این متد پایه‌ی «پرداخت آنلاین کل مانده‌حساب» است: طبق تصمیم
     * کسب‌وکار، پرداخت آنلاین دیگر فقط برای یک ردیف مجاز نیست و باید کل
     * مانده‌حساب دانش‌آموز را یک‌جا پرداخت کند.
     *
     * @return array{installment_ids: int[], charge_ids: int[], total: int}
     */
    public function getOutstandingRowRefs(int $studentId): array
    {
        $statement = $this->getStudentStatement($studentId);
        $installmentIds = [];
        $chargeIds = [];
        $total = 0;

        foreach ($statement['rows'] as $row) {
            if ($row['remaining'] <= 0) continue;
            $total += $row['remaining'];
            if ($row['type'] === 'tuition_installment') {
                $installmentIds[] = $row['ref_id'];
            } else {
                $chargeIds[] = $row['ref_id'];
            }
        }

        return ['installment_ids' => $installmentIds, 'charge_ids' => $chargeIds, 'total' => $total];
    }

    /**
     * پس از تایید موفق پرداخت آنلاین «کل مانده‌حساب»، تمام ردیف‌های
     * بدهکاری که در این تراکنش پوشش داده شده‌اند را paid می‌کند و یک
     * رکورد یکپارچه در payments برای هرکدام ثبت می‌کند (تا صندوق روزانه،
     * گزارش‌ها، و رسید همه به‌درستی این تراکنش را ببینند).
     */
    public function settleFullBalancePayment(int $studentId, array $installmentIds, array $chargeIds, ?int $operatorUserId, string $notes, string $paidAt, int $totalAmount): array
    {
        $paymentIds = [];
        // اگر این تراکنش آنلاین چند ردیف بدهکار را هم‌زمان پوشش دهد، همه‌ی
        // ردیف‌های payments ساخته‌شده یک batch_id مشترک می‌گیرند تا فقط
        // «یک رسید واحد» برای کل این پرداخت صادر شود.
        $batchId = (count($installmentIds) + count($chargeIds)) > 1 ? $this->generateBatchId() : null;

        $this->pdo->beginTransaction();
        try {
            foreach ($installmentIds as $installmentId) {
                $stmt = $this->pdo->prepare("SELECT * FROM tuition_installments WHERE id=?");
                $stmt->execute([$installmentId]);
                $ins = $stmt->fetch();
                if (!$ins) continue;
                $net = max(0, (int)$ins['amount'] - (int)($ins['discount_amount'] ?? 0));
                $already = (int)($ins['amount_paid'] ?? 0);
                $remaining = max(0, $net - $already);
                if ($remaining <= 0) continue;

                $receiptNo = $this->generateReceiptNo();
                $this->pdo->prepare("
                    INSERT INTO payments (student_id, installment_id, amount, method, operator_user_id, notes, paid_at, receipt_no, batch_id)
                    VALUES (?,?,?,?,?,?,?,?,?)
                ")->execute([$studentId, $installmentId, $remaining, 'online_gateway', $operatorUserId, $notes, $paidAt, $receiptNo, $batchId]);
                $paymentIds[] = (int)$this->pdo->lastInsertId();

                $this->pdo->prepare("
                    UPDATE tuition_installments SET status='paid', paid_at=?, amount_paid=? WHERE id=?
                ")->execute([$paidAt, $net, $installmentId]);
            }

            foreach ($chargeIds as $chargeId) {
                $stmt = $this->pdo->prepare("SELECT * FROM student_charges WHERE id=?");
                $stmt->execute([$chargeId]);
                $ch = $stmt->fetch();
                if (!$ch) continue;
                $net = max(0, (int)$ch['amount'] - (int)$ch['discount_amount']);
                $paidStmt = $this->pdo->prepare("SELECT COALESCE(SUM(amount),0) s FROM payments WHERE charge_id = ?");
                $paidStmt->execute([$chargeId]);
                $already = (int)$paidStmt->fetch()['s'];
                $remaining = max(0, $net - $already);
                if ($remaining <= 0) continue;

                $receiptNo = $this->generateReceiptNo();
                $this->pdo->prepare("
                    INSERT INTO payments (student_id, charge_id, amount, method, operator_user_id, notes, paid_at, receipt_no, batch_id)
                    VALUES (?,?,?,?,?,?,?,?,?)
                ")->execute([$studentId, $chargeId, $remaining, 'online_gateway', $operatorUserId, $notes, $paidAt, $receiptNo, $batchId]);
                $paymentIds[] = (int)$this->pdo->lastInsertId();

                $this->pdo->prepare("UPDATE student_charges SET status='paid' WHERE id=?")->execute([$chargeId]);
            }

            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        foreach ($paymentIds as $paymentId) {
            $this->log('payment', $paymentId, 'pay', $operatorUserId, ['method' => 'online_gateway', 'bulk' => true]);
        }

        $this->sendPaymentSuccessSms($studentId, 'کل مانده‌حساب', $totalAmount);

        return $paymentIds;
    }

    /**
     * ثبت یک پرداخت دستی روی «کل بدهی» دانش‌آموز — تنها روش مجاز ثبت
     * پرداخت توسط مدیر از صفحه‌ی جستجوی حسابداری (طبق تصمیم کسب‌وکار:
     * یک جعبه‌ی واحد در بالای پروفایل مالی که کل بدهی را نشان می‌دهد و
     * مدیر هر مبلغی دلخواه را در آن وارد می‌کند — بدون انتخاب دستی ردیف).
     *
     * مبلغ وارد‌شده به‌ترتیب از قدیمی‌ترین ردیف بدهکار (بر اساس due_date،
     * دقیقاً همان ترتیبی که در پروفایل مالی/صورتحساب نمایش داده می‌شود)
     * روی ردیف‌های باز (اقساط شهریه و هزینه‌های جانبی) اعمال می‌شود — یعنی
     * ابتدا قدیمی‌ترین بدهی تسویه می‌شود، سپس بعدی، و الی آخر. اگر مبلغ از
     * کل بدهی بیشتر باشد، مازاد به‌صورت اعتبار (بستانکاری) ثبت می‌شود (نه
     * رد کردن پرداخت) — دقیقاً مطابق رفتار payInstallment/payCharge.
     *
     * این متد صرفاً یک هماهنگ‌کننده (orchestrator) است: برای هر ردیف واقعاً
     * از payInstallment/payCharge استفاده می‌کند تا تمام منطق موجود (وضعیت
     * paid/partial، اعتبار اضافه‌پرداخت، تاریخچه، لاگ) دقیقاً یک‌بار و در
     * یک نقطه پیاده‌سازی بماند. برای جلوگیری از ارسال چند پیامک/پیام‌ جدا
     * به‌ازای هر ردیف، پیامک و پیام داخلی پنل والد یک‌بار و در پایان،
     * برای *کل* مبلغ پرداختی، ارسال می‌شود (نه به‌ازای هر ردیف).
     *
     * @return array{payment_ids:int[], applied_total:int, overpayment_credit:int}
     */
    public function payTowardBalance(int $studentId, int $amount, string $method, ?int $operatorUserId, ?string $notes, ?string $paidAt = null): array
    {
        if ($amount <= 0) {
            throw new RuntimeException('مبلغ پرداختی باید بزرگ‌تر از صفر باشد.');
        }

        $paidAt = $paidAt ?: date('Y-m-d H:i:s');

        // ردیف‌های باز، قدیمی‌ترین اول (getStudentStatement از قبل بر اساس
        // due_date مرتب می‌کند — همان ترتیبی که در صورتحساب دیده می‌شود)
        $statement = $this->getStudentStatement($studentId);
        $outstandingRows = array_values(array_filter($statement['rows'], fn($r) => $r['remaining'] > 0));

        $paymentIds = [];
        $remainingToApply = $amount;
        $appliedTotal = 0;

        // اگر این پرداخت روی بیش از یک ردیف بدهکار اعمال شود، همه‌ی
        // ردیف‌های payments ساخته‌شده یک batch_id مشترک می‌گیرند تا در
        // پنل ادمین/والد به‌صورت «یک پرداخت» با «یک رسید واحد» دیده شوند
        // (نه یک رسید جداگانه به‌ازای هر ردیف بدهی که پوشش داده شده).
        $batchId = count($outstandingRows) > 1 ? $this->generateBatchId() : null;

        foreach ($outstandingRows as $row) {
            if ($remainingToApply <= 0) break;

            $applyAmount = min($remainingToApply, $row['remaining']);
            if ($applyAmount <= 0) continue;

            // از متدهای موجود استفاده می‌کنیم تا منطق status/paid و اعتبار
            // دقیقاً یکسان با بقیه‌ی جریان‌های پرداخت باقی بماند. پارامتر
            // notes/paidAt/method برای همه‌ی ردیف‌های این پرداخت یکسان است.
            if ($row['type'] === 'tuition_installment') {
                $paymentIds[] = $this->payInstallmentSilently($row['ref_id'], $applyAmount, $method, $operatorUserId, $notes, $paidAt, $batchId);
            } else {
                $paymentIds[] = $this->payChargeSilently($row['ref_id'], $applyAmount, $method, $operatorUserId, $notes, $paidAt, $batchId);
            }

            $appliedTotal += $applyAmount;
            $remainingToApply -= $applyAmount;
        }

        // اگر بعد از پوشش کامل همه‌ی بدهی‌های باز هنوز مبلغی باقی مانده
        // باشد (یعنی مدیر بیشتر از کل بدهی وارد کرده)، مازاد مستقیماً به‌عنوان
        // اعتبار (بستانکاری) ثبت می‌شود — نه رد کردن پرداخت.
        $overpaymentCredit = max(0, $remainingToApply);
        if ($overpaymentCredit > 0) {
            $this->pdo->prepare("
                INSERT INTO student_credits (student_id, amount, source_type, notes, created_by)
                VALUES (?, ?, 'overpayment', ?, ?)
            ")->execute([$studentId, $overpaymentCredit, 'اضافه‌پرداخت نسبت به کل بدهی (پرداخت از جستجوی حسابداری)', $operatorUserId]);
        }

        // اگر هیچ ردیف بدهکاری وجود نداشت (کل مبلغ مازاد بود)، اطلاع‌رسانی
        // با متن مناسب انجام می‌شود؛ در غیر این صورت متن معمول «پرداخت شهریه»
        if ($paymentIds) {
            $this->notifyPaymentSuccess($studentId, $paymentIds[0], 'شهریه', $amount, (int)($operatorUserId ?? 0));
        } elseif ($overpaymentCredit > 0) {
            $this->sendAccountingSms($studentId, 'payment_success', [
                'amount'     => number_format($amount),
                'item_title' => 'اعتبار حساب (بدون بدهی باز)',
            ]);
            $this->notifyParentMessage(
                $studentId,
                'پرداخت ثبت شد',
                'پرداخت ' . number_format($amount) . ' تومان برای فرزند شما ثبت شد و به‌عنوان اعتبار حساب ذخیره شد (بدهی بازی وجود نداشت).',
                (int)($operatorUserId ?? 0)
            );
        }

        $this->log('student', $studentId, 'pay_toward_balance', $operatorUserId, [
            'amount' => $amount, 'applied_total' => $appliedTotal, 'overpayment_credit' => $overpaymentCredit,
            'method' => $method, 'payment_ids' => $paymentIds,
        ]);

        return ['payment_ids' => $paymentIds, 'applied_total' => $appliedTotal, 'overpayment_credit' => $overpaymentCredit];
    }

    /**
     * نسخه‌ی داخلی payInstallment که پیامک/پیام‌داخلی جداگانه ارسال نمی‌کند
     * (چون payTowardBalance یک اطلاع‌رسانی واحد برای کل مبلغ در پایان
     * ارسال می‌کند، نه به‌ازای هر ردیف). بقیه‌ی منطق (وضعیت، اعتبار
     * اضافه‌پرداخت روی همین ردیف، لاگ) دقیقاً مثل payInstallment است.
     */
    private function payInstallmentSilently(int $installmentId, int $amount, string $method, ?int $operatorUserId, ?string $notes, string $paidAt, ?string $batchId = null): int
    {
        $stmt = $this->pdo->prepare("
            SELECT ti.*, t.student_id FROM tuition_installments ti
            JOIN tuitions t ON t.id = ti.tuition_id WHERE ti.id = ?
        ");
        $stmt->execute([$installmentId]);
        $ins = $stmt->fetch();
        if (!$ins) {
            throw new RuntimeException('قسط یافت نشد.');
        }

        $net = max(0, (int)$ins['amount'] - (int)($ins['discount_amount'] ?? 0));
        $alreadyPaid = (int)($ins['amount_paid'] ?? 0);
        $newPaid = min($net, $alreadyPaid + $amount);

        $this->pdo->beginTransaction();
        try {
            $paymentStmt = $this->pdo->prepare("
                INSERT INTO payments (student_id, installment_id, amount, method, operator_user_id, notes, paid_at, receipt_no, batch_id)
                VALUES (?,?,?,?,?,?,?,?,?)
            ");
            $receiptNo = $this->generateReceiptNo();
            $paymentStmt->execute([$ins['student_id'], $installmentId, $amount, $method, $operatorUserId, $notes ?: null, $paidAt, $receiptNo, $batchId]);
            $paymentId = (int)$this->pdo->lastInsertId();

            $status = $newPaid >= $net ? 'paid' : 'partial';
            $this->pdo->prepare("
                UPDATE tuition_installments SET amount_paid=?, status=?, paid_at = IF(?='paid', NOW(), paid_at) WHERE id=?
            ")->execute([$newPaid, $status, $status, $installmentId]);

            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        $this->log('installment', $installmentId, 'pay', $operatorUserId, ['amount' => $amount, 'method' => $method, 'payment_id' => $paymentId, 'via' => 'pay_toward_balance']);

        return $paymentId;
    }

    /**
     * نسخه‌ی داخلی payCharge — نگاه کنید به توضیح payInstallmentSilently.
     */
    private function payChargeSilently(int $chargeId, int $amount, string $method, ?int $operatorUserId, ?string $notes, string $paidAt, ?string $batchId = null): int
    {
        $stmt = $this->pdo->prepare("SELECT * FROM student_charges WHERE id = ?");
        $stmt->execute([$chargeId]);
        $charge = $stmt->fetch();
        if (!$charge) {
            throw new RuntimeException('هزینه یافت نشد.');
        }

        $net = max(0, (int)$charge['amount'] - (int)$charge['discount_amount']);
        $paidStmt = $this->pdo->prepare("SELECT COALESCE(SUM(amount),0) s FROM payments WHERE charge_id = ?");
        $paidStmt->execute([$chargeId]);
        $alreadyPaid = (int)$paidStmt->fetch()['s'];
        $newPaid = min($net, $alreadyPaid + $amount);

        $this->pdo->beginTransaction();
        try {
            $paymentStmt = $this->pdo->prepare("
                INSERT INTO payments (student_id, charge_id, amount, method, operator_user_id, notes, paid_at, receipt_no, batch_id)
                VALUES (?,?,?,?,?,?,?,?,?)
            ");
            $receiptNo = $this->generateReceiptNo();
            $paymentStmt->execute([$charge['student_id'], $chargeId, $amount, $method, $operatorUserId, $notes ?: null, $paidAt, $receiptNo, $batchId]);
            $paymentId = (int)$this->pdo->lastInsertId();

            $status = $newPaid >= $net ? 'paid' : 'partial';
            $this->pdo->prepare("UPDATE student_charges SET status=? WHERE id=?")->execute([$status, $chargeId]);

            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        $this->log('charge', $chargeId, 'pay', $operatorUserId, ['amount' => $amount, 'method' => $method, 'payment_id' => $paymentId, 'via' => 'pay_toward_balance']);

        return $paymentId;
    }

    // =================================================================
    // ثبت پرداخت (آنلاین موفق / POS / نقد / کارت بانکی مدیر)
    // پرداخت جزئی و اقساطی پشتیبانی می‌شود (amount می‌تواند کمتر از مانده باشد)
    // =================================================================

    /**
     * ثبت پرداخت برای یک قسط شهریه. اگر amount کمتر از مانده‌ی قسط باشد،
     * وضعیت partial می‌شود؛ در غیر این صورت paid.
     */
    public function payInstallment(int $installmentId, int $amount, string $method, ?int $operatorUserId, ?string $notes, ?string $paidAt = null): int
    {
        $stmt = $this->pdo->prepare("
            SELECT ti.*, t.student_id FROM tuition_installments ti
            JOIN tuitions t ON t.id = ti.tuition_id WHERE ti.id = ?
        ");
        $stmt->execute([$installmentId]);
        $ins = $stmt->fetch();
        if (!$ins) {
            throw new RuntimeException('قسط یافت نشد.');
        }

        $net = max(0, (int)$ins['amount'] - (int)($ins['discount_amount'] ?? 0));
        $alreadyPaid = (int)($ins['amount_paid'] ?? 0);
        $remainingBefore = max(0, $net - $alreadyPaid);
        // اگر مبلغ واردشده از مانده‌ی این قسط بیشتر باشد، اضافه‌ی آن به‌جای
        // گم‌شدن، به‌عنوان اعتبار (بستانکاری) در حساب دانش‌آموز ثبت می‌شود
        // (طبق تصمیم کسب‌وکار: رد نکردن پرداخت، بلکه تبدیل مازاد به اعتبار)
        $appliedAmount = min($amount, $remainingBefore);
        $overpaymentAmount = max(0, $amount - $remainingBefore);
        $newPaid = min($net, $alreadyPaid + $amount);

        $this->pdo->beginTransaction();
        try {
            $paymentStmt = $this->pdo->prepare("
                INSERT INTO payments (student_id, installment_id, amount, method, operator_user_id, notes, paid_at, receipt_no)
                VALUES (?,?,?,?,?,?,?,?)
            ");
            $paidAt = $paidAt ?: date('Y-m-d H:i:s');
            $receiptNo = $this->generateReceiptNo();
            // توجه: مبلغ کامل واردشده در payments.amount ثبت می‌شود (شفافیت
            // کامل در رسید و تاریخچه)، حتی اگر بخشی از آن به اعتبار تبدیل شود
            $paymentStmt->execute([$ins['student_id'], $installmentId, $amount, $method, $operatorUserId, $notes ?: null, $paidAt, $receiptNo]);
            $paymentId = (int)$this->pdo->lastInsertId();

            $status = $newPaid >= $net ? 'paid' : 'partial';
            $this->pdo->prepare("
                UPDATE tuition_installments SET amount_paid=?, status=?, paid_at = IF(?='paid', NOW(), paid_at) WHERE id=?
            ")->execute([$newPaid, $status, $status, $installmentId]);

            if ($overpaymentAmount > 0) {
                $this->pdo->prepare("
                    INSERT INTO student_credits (student_id, amount, source_type, source_payment_id, source_installment_id, notes, created_by)
                    VALUES (?,?,?,?,?,?,?)
                ")->execute([$ins['student_id'], $overpaymentAmount, 'overpayment', $paymentId, $installmentId, 'اضافه‌پرداخت نسبت به مانده‌ی این قسط', $operatorUserId]);
            }

            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        $this->log('installment', $installmentId, 'pay', $operatorUserId, ['amount' => $amount, 'method' => $method, 'payment_id' => $paymentId, 'overpayment_credit' => $overpaymentAmount]);
        $this->notifyPaymentSuccess((int)$ins['student_id'], $paymentId, 'شهریه', $amount, (int)($operatorUserId ?? 0));

        // اگر اعتباری ایجاد شد، بلافاصله سعی کن آن را روی سایر بدهی‌های باز
        // همین دانش‌آموز اعمال کنی (طبق تصمیم کسب‌وکار: استفاده‌ی خودکار از
        // اعتبار برای بدهی‌های موجود/آینده، پیش از اینکه بدهی جدیدی بماند)
        if ($overpaymentAmount > 0) {
            $this->applyAvailableCreditToOutstanding((int)$ins['student_id'], $operatorUserId);
        }

        return $paymentId;
    }

    /**
     * ثبت پرداخت برای یک هزینه‌ی غیرشهریه‌ای (کتاب/جزوه/امتحان جبرانی/ثبت‌نام/سفارشی).
     */
    public function payCharge(int $chargeId, int $amount, string $method, ?int $operatorUserId, ?string $notes, ?string $paidAt = null): int
    {
        $stmt = $this->pdo->prepare("SELECT * FROM student_charges WHERE id = ?");
        $stmt->execute([$chargeId]);
        $charge = $stmt->fetch();
        if (!$charge) {
            throw new RuntimeException('هزینه یافت نشد.');
        }

        $net = max(0, (int)$charge['amount'] - (int)$charge['discount_amount']);
        $paidStmt = $this->pdo->prepare("SELECT COALESCE(SUM(amount),0) s FROM payments WHERE charge_id = ?");
        $paidStmt->execute([$chargeId]);
        $alreadyPaid = (int)$paidStmt->fetch()['s'];
        $remainingBefore = max(0, $net - $alreadyPaid);
        $overpaymentAmount = max(0, $amount - $remainingBefore);
        $newPaid = min($net, $alreadyPaid + $amount);

        $this->pdo->beginTransaction();
        try {
            $paymentStmt = $this->pdo->prepare("
                INSERT INTO payments (student_id, charge_id, amount, method, operator_user_id, notes, paid_at, receipt_no)
                VALUES (?,?,?,?,?,?,?,?)
            ");
            $paidAt = $paidAt ?: date('Y-m-d H:i:s');
            $receiptNo = $this->generateReceiptNo();
            $paymentStmt->execute([$charge['student_id'], $chargeId, $amount, $method, $operatorUserId, $notes ?: null, $paidAt, $receiptNo]);
            $paymentId = (int)$this->pdo->lastInsertId();

            $status = $newPaid >= $net ? 'paid' : 'partial';
            $this->pdo->prepare("UPDATE student_charges SET status=? WHERE id=?")->execute([$status, $chargeId]);

            if ($overpaymentAmount > 0) {
                $this->pdo->prepare("
                    INSERT INTO student_credits (student_id, amount, source_type, source_payment_id, source_charge_id, notes, created_by)
                    VALUES (?,?,?,?,?,?,?)
                ")->execute([$charge['student_id'], $overpaymentAmount, 'overpayment', $paymentId, $chargeId, 'اضافه‌پرداخت نسبت به مانده‌ی این هزینه', $operatorUserId]);
            }

            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        $this->log('charge', $chargeId, 'pay', $operatorUserId, ['amount' => $amount, 'method' => $method, 'payment_id' => $paymentId, 'overpayment_credit' => $overpaymentAmount]);
        $this->notifyPaymentSuccess((int)$charge['student_id'], $paymentId, 'هزینه', $amount, (int)($operatorUserId ?? 0));

        if ($overpaymentAmount > 0) {
            $this->applyAvailableCreditToOutstanding((int)$charge['student_id'], $operatorUserId);
        }

        return $paymentId;
    }

    // =================================================================
    // اصلاح دستی مبلغ «پرداخت‌شده» — برای رفع اشتباهات ثبتی، بدون ثبت یک
    // تراکنش پرداخت جدید در payments. این عملیات فقط amount_paid را روی
    // مقدار داده‌شده تنظیم می‌کند و در tuition_edit_log ثبت می‌شود. طبق
    // تصمیم کسب‌وکار، این تغییر «بدهی کل» (مانده‌حساب) را هم به‌طور خودکار
    // تحت تاثیر قرار می‌دهد چون مانده همیشه از amount_paid محاسبه می‌شود.
    // =================================================================

    /**
     * اصلاح دستی مبلغ پرداخت‌شده‌ی یک قسط شهریه. فقط مدیر مجاز است.
     */
    public function adjustInstallmentPaidAmount(int $installmentId, int $newPaidAmount, ?string $reason, int $actorUserId): array
    {
        $stmt = $this->pdo->prepare("SELECT ti.*, t.student_id, t.title FROM tuition_installments ti JOIN tuitions t ON t.id = ti.tuition_id WHERE ti.id=?");
        $stmt->execute([$installmentId]);
        $ins = $stmt->fetch();
        if (!$ins) {
            throw new RuntimeException('شهریه یافت نشد.');
        }
        if ($newPaidAmount < 0) {
            throw new InvalidArgumentException('مبلغ پرداختی نمی‌تواند منفی باشد.');
        }

        $net = max(0, (int)$ins['amount'] - (int)($ins['discount_amount'] ?? 0));
        $oldPaidAmount = (int)($ins['amount_paid'] ?? 0);
        $newStatus = $newPaidAmount <= 0 ? 'pending' : ($newPaidAmount >= $net ? 'paid' : 'partial');

        $this->pdo->prepare("
            UPDATE tuition_installments SET amount_paid=?, status=?, paid_at = IF(?='paid', COALESCE(paid_at, NOW()), paid_at) WHERE id=?
        ")->execute([$newPaidAmount, $newStatus, $newStatus, $installmentId]);

        $this->pdo->prepare("
            INSERT INTO tuition_edit_log (tuition_id, field_name, old_value, new_value, reason, edited_by)
            VALUES (?,?,?,?,?,?)
        ")->execute([(int)$ins['tuition_id'], 'amount_paid_manual_adjust', (string)$oldPaidAmount, (string)$newPaidAmount, $reason ?: null, $actorUserId]);

        $this->log('installment', $installmentId, 'manual_adjust_paid', $actorUserId, [
            'old_paid' => $oldPaidAmount, 'new_paid' => $newPaidAmount, 'reason' => $reason,
        ]);

        $this->notifyParentMessage(
            (int)$ins['student_id'],
            'اصلاح مبلغ پرداختی شهریه',
            'مبلغ پرداخت‌شده‌ی شهریه‌ی «' . ($ins['title'] ?: 'شهریه') . '» توسط مدیریت اصلاح شد.' . ($reason ? ' (دلیل: ' . $reason . ')' : ''),
            $actorUserId
        );

        return ['new_status' => $newStatus, 'new_remaining' => max(0, $net - $newPaidAmount)];
    }

    /**
     * اصلاح دستی مبلغ پرداخت‌شده‌ی یک هزینه‌ی جانبی (کتاب/جزوه/...). فقط
     * مدیر مجاز است. برخلاف قسط شهریه، مجموع پرداختی هزینه‌ها از جدول
     * payments محاسبه می‌شود (نه یک ستون amount_paid مجزا)، بنابراین برای
     * اصلاح دستی، یک تراکنش اصلاحی با روش «manual_adjustment» و یادداشت
     * روشن ثبت می‌شود که مابه‌التفاوت مبلغ فعلی و مبلغ جدید را می‌پوشاند —
     * این تنها راهی است که با معماری فعلی (جمع از روی payments)، بدون حذف
     * یا دستکاری مستقیم رکوردهای مالی قبلی، هماهنگ بماند.
     */
    public function adjustChargePaidAmount(int $chargeId, int $newPaidAmount, ?string $reason, int $actorUserId): array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM student_charges WHERE id=?");
        $stmt->execute([$chargeId]);
        $charge = $stmt->fetch();
        if (!$charge) {
            throw new RuntimeException('هزینه یافت نشد.');
        }
        if ($newPaidAmount < 0) {
            throw new InvalidArgumentException('مبلغ پرداختی نمی‌تواند منفی باشد.');
        }

        $paidStmt = $this->pdo->prepare("SELECT COALESCE(SUM(amount),0) s FROM payments WHERE charge_id = ?");
        $paidStmt->execute([$chargeId]);
        $oldPaidAmount = (int)$paidStmt->fetch()['s'];
        $diff = $newPaidAmount - $oldPaidAmount;

        $net = max(0, (int)$charge['amount'] - (int)$charge['discount_amount']);

        $this->pdo->beginTransaction();
        try {
            if ($diff !== 0) {
                // ثبت یک تراکنش اصلاحی (مثبت یا منفی) برای رساندن مجموع
                // payments به مقدار دقیق مورد نظر مدیر. method='manual_adjustment'
                // این ردیف را از پرداخت‌های واقعی جدا نگه می‌دارد و در
                // رسیدها/گزارش‌های مشتری نمایش داده نمی‌شود. amount اکنون
                // signed است (طبق migration 3) تا اصلاح رو به پایین هم ممکن باشد.
                $this->pdo->prepare("
                    INSERT INTO payments (student_id, charge_id, amount, method, operator_user_id, notes, paid_at)
                    VALUES (?,?,?,?,?,?,NOW())
                ")->execute([
                    $charge['student_id'], $chargeId, $diff, 'manual_adjustment', $actorUserId,
                    'اصلاح دستی مبلغ پرداختی توسط مدیریت' . ($reason ? ' — ' . $reason : ''),
                ]);
            }

            $newStatus = $newPaidAmount <= 0 ? 'unpaid' : ($newPaidAmount >= $net ? 'paid' : 'partial');
            $this->pdo->prepare("UPDATE student_charges SET status=? WHERE id=?")->execute([$newStatus, $chargeId]);

            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        $this->pdo->prepare("
            INSERT INTO tuition_edit_log (charge_id, field_name, old_value, new_value, reason, edited_by)
            VALUES (?,?,?,?,?,?)
        ")->execute([$chargeId, 'amount_paid_manual_adjust', (string)$oldPaidAmount, (string)$newPaidAmount, $reason ?: null, $actorUserId]);

        $this->log('charge', $chargeId, 'manual_adjust_paid', $actorUserId, [
            'old_paid' => $oldPaidAmount, 'new_paid' => $newPaidAmount, 'reason' => $reason,
        ]);

        $feeName = (string)($this->pdo->query("SELECT name FROM fee_types WHERE id=" . (int)$charge['fee_type_id'])->fetchColumn() ?: 'هزینه');
        $this->notifyParentMessage(
            (int)$charge['student_id'],
            'اصلاح مبلغ پرداختی هزینه',
            'مبلغ پرداخت‌شده‌ی «' . $feeName . '» توسط مدیریت اصلاح شد.' . ($reason ? ' (دلیل: ' . $reason . ')' : ''),
            $actorUserId
        );

        return ['new_status' => $newStatus, 'new_remaining' => max(0, $net - $newPaidAmount)];
    }

    /**
     * موجودی فعلی اعتبار (بستانکاری) یک دانش‌آموز — همیشه از جمع دفترکل
     * student_credits محاسبه می‌شود (نه یک ستون مجزا که ممکن است ناهماهنگ شود).
     */
    public function getStudentCreditBalance(int $studentId): int
    {
        $stmt = $this->pdo->prepare("SELECT COALESCE(SUM(amount),0) s FROM student_credits WHERE student_id = ?");
        $stmt->execute([$studentId]);
        return (int)$stmt->fetch()['s'];
    }

    /**
     * تلاش برای اعمال خودکار اعتبار موجود دانش‌آموز روی بدهی‌های باز فعلی‌اش
     * (اقساط شهریه یا هزینه‌های جانبی که هنوز مانده دارند). این متد بعد از
     * هر اضافه‌پرداخت، و همچنین هنگام ثبت شهریه/هزینه‌ی جدید (تا اعتبار
     * قدیمی خودکار روی بدهی تازه اعمال شود) صدا زده می‌شود. اعتبار به
     * ترتیب قدیمی‌ترین بدهی باز اول مصرف می‌شود.
     */
    public function applyAvailableCreditToOutstanding(int $studentId, ?int $actorUserId): void
    {
        $credit = $this->getStudentCreditBalance($studentId);
        if ($credit <= 0) return;

        $cards = $this->getStudentTuitionCards($studentId);

        // لیست ردیف‌های بدهکار (قسط‌ها و هزینه‌ها)، قدیمی‌ترین اول
        $outstandingRows = [];
        foreach ($cards['cards'] as $card) {
            if ($card['base_tuition']['remaining'] > 0 && $card['base_tuition']['ref_id']) {
                $outstandingRows[] = ['type' => 'installment', 'ref_id' => $card['base_tuition']['ref_id'], 'remaining' => $card['base_tuition']['remaining'], 'created_at' => $card['created_at']];
            }
            foreach ($card['fees'] as $fee) {
                if ($fee['remaining'] > 0) {
                    $outstandingRows[] = ['type' => 'charge', 'ref_id' => $fee['ref_id'], 'remaining' => $fee['remaining'], 'created_at' => $fee['created_at']];
                }
            }
        }
        foreach ($cards['other_charges']['items'] as $fee) {
            if ($fee['remaining'] > 0) {
                $outstandingRows[] = ['type' => 'charge', 'ref_id' => $fee['ref_id'], 'remaining' => $fee['remaining'], 'created_at' => $fee['created_at']];
            }
        }
        usort($outstandingRows, fn($a, $b) => strcmp((string)$a['created_at'], (string)$b['created_at']));

        foreach ($outstandingRows as $row) {
            if ($credit <= 0) break;
            $applyAmount = min($credit, $row['remaining']);
            if ($applyAmount <= 0) continue;

            $this->pdo->beginTransaction();
            try {
                if ($row['type'] === 'installment') {
                    $insStmt = $this->pdo->prepare("SELECT amount_paid FROM tuition_installments WHERE id=?");
                    $insStmt->execute([$row['ref_id']]);
                    $curPaid = (int)($insStmt->fetch()['amount_paid'] ?? 0);
                    $newPaidVal = $curPaid + $applyAmount;
                    $insNetStmt = $this->pdo->prepare("SELECT amount, discount_amount FROM tuition_installments WHERE id=?");
                    $insNetStmt->execute([$row['ref_id']]);
                    $insRow = $insNetStmt->fetch();
                    $net = max(0, (int)$insRow['amount'] - (int)$insRow['discount_amount']);
                    $newStatus = $newPaidVal >= $net ? 'paid' : 'partial';
                    $this->pdo->prepare("UPDATE tuition_installments SET amount_paid=?, status=?, paid_at = IF(?='paid', NOW(), paid_at) WHERE id=?")
                        ->execute([$newPaidVal, $newStatus, $newStatus, $row['ref_id']]);
                    $this->pdo->prepare("
                        INSERT INTO student_credits (student_id, amount, source_type, source_installment_id, notes, created_by)
                        VALUES (?,?,?,?,?,?)
                    ")->execute([$studentId, -$applyAmount, 'applied_to_installment', $row['ref_id'], 'اعمال خودکار اعتبار موجود روی این قسط', $actorUserId]);
                } else {
                    $chgStmt = $this->pdo->prepare("SELECT amount, discount_amount FROM student_charges WHERE id=?");
                    $chgStmt->execute([$row['ref_id']]);
                    $chgRow = $chgStmt->fetch();
                    $net = max(0, (int)$chgRow['amount'] - (int)$chgRow['discount_amount']);
                    $paidStmt2 = $this->pdo->prepare("SELECT COALESCE(SUM(amount),0) s FROM payments WHERE charge_id=?");
                    $paidStmt2->execute([$row['ref_id']]);
                    $curPaid = (int)$paidStmt2->fetch()['s'];
                    $newStatus = ($curPaid + $applyAmount) >= $net ? 'paid' : 'partial';
                    $this->pdo->prepare("UPDATE student_charges SET status=? WHERE id=?")->execute([$newStatus, $row['ref_id']]);
                    // نکته‌ی مهم (رفع اشکال): برای اقساط شهریه، مبلغ اعمال‌شده
                    // مستقیماً روی ستون amount_paid نوشته می‌شود (بالا)، اما
                    // برای هزینه‌های جانبی «پرداختی» همیشه از SUM(payments)
                    // محاسبه می‌شود، نه یک ستون مجزا. اگر اینجا فقط status را
                    // آپدیت می‌کردیم (بدون ثبت ردیف در payments)، مانده‌ی این
                    // هزینه در محاسبات بعدی (getStudentStatement) هرگز کم
                    // نمی‌شد و اعتبار عملاً روی «کل بدهی» اثر نمی‌گذاشت. برای
                    // همین یک ردیف payments با method='manual_adjustment' هم
                    // ثبت می‌کنیم (مثل اصلاح دستی، در رسید/صورتحساب والد و
                    // در جمع صندوق نمایش داده نمی‌شود، اما در مانده محاسبه می‌شود).
                    $this->pdo->prepare("
                        INSERT INTO payments (student_id, charge_id, amount, method, operator_user_id, notes, paid_at)
                        VALUES (?,?,?,?,?,?,NOW())
                    ")->execute([$studentId, $row['ref_id'], $applyAmount, 'manual_adjustment', $actorUserId, 'اعمال خودکار اعتبار (بستانکاری) موجود روی این هزینه']);
                    $this->pdo->prepare("
                        INSERT INTO student_credits (student_id, amount, source_type, source_charge_id, notes, created_by)
                        VALUES (?,?,?,?,?,?)
                    ")->execute([$studentId, -$applyAmount, 'applied_to_charge', $row['ref_id'], 'اعمال خودکار اعتبار موجود روی این هزینه', $actorUserId]);
                }
                $this->pdo->commit();
            } catch (Throwable $e) {
                $this->pdo->rollBack();
                throw $e;
            }

            $credit -= $applyAmount;
        }
    }

    /**
     * ویرایش دستی مانده‌ی اعتباری (بستانکاری) یک دانش‌آموز — طبق تصمیم
     * کسب‌وکار «بستانکاری باید در پنل مدیر قابل ویرایش و حذف باشد».
     *
     * طبق الگوی ثابت این کلاس (نگاه کنید به توضیح بالای فایل)، ردیف‌های
     * قبلی student_credits دست‌نخورده می‌مانند تا تاریخچه حفظ شود؛ در عوض
     * یک ردیف اصلاحی جدید با source_type='manual_adjustment' برای
     * مابه‌التفاوت مانده‌ی فعلی و مانده‌ی جدید ثبت می‌شود تا SUM(amount)
     * دقیقاً برابر مانده‌ی جدیدی شود که مدیر وارد کرده است.
     */
    public function adjustStudentCreditBalance(int $studentId, int $newBalance, ?string $reason, int $actorUserId): array
    {
        if ($newBalance < 0) {
            throw new RuntimeException('مانده‌ی اعتباری نمی‌تواند منفی باشد.');
        }

        $current = $this->getStudentCreditBalance($studentId);
        $delta = $newBalance - $current;
        if ($delta === 0) {
            return ['old_balance' => $current, 'new_balance' => $newBalance, 'delta' => 0];
        }

        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare("
                INSERT INTO student_credits (student_id, amount, source_type, notes, created_by)
                VALUES (?,?,?,?,?)
            ")->execute([
                $studentId,
                $delta,
                'manual_adjustment',
                'اصلاح دستی مانده‌ی اعتباری توسط مدیریت' . ($reason ? (' — ' . $reason) : '') . " (از {$current} به {$newBalance})",
                $actorUserId,
            ]);

            $this->log('student_credit', $studentId, 'adjust_balance', $actorUserId, [
                'old_balance' => $current, 'new_balance' => $newBalance, 'delta' => $delta, 'reason' => $reason,
            ]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        return ['old_balance' => $current, 'new_balance' => $newBalance, 'delta' => $delta];
    }

    /**
     * حذف کامل مانده‌ی اعتباری (بستانکاری) یک دانش‌آموز — یعنی صفر کردن
     * آن. طبق همان الگوی adjustStudentCreditBalance، این کار با ثبت یک
     * ردیف اصلاحی منفی انجام می‌شود، نه با DELETE از ردیف‌های قبلی —
     * تا سابقه‌ی این‌که اعتبار از کجا آمده و چطور مصرف/حذف شده حفظ بماند.
     */
    public function removeStudentCreditBalance(int $studentId, ?string $reason, int $actorUserId): int
    {
        $current = $this->getStudentCreditBalance($studentId);
        if ($current <= 0) {
            throw new RuntimeException('این دانش‌آموز مانده‌ی اعتباری (بستانکاری) ندارد.');
        }

        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare("
                INSERT INTO student_credits (student_id, amount, source_type, notes, created_by)
                VALUES (?,?,?,?,?)
            ")->execute([
                $studentId,
                -$current,
                'manual_adjustment',
                'حذف مانده‌ی اعتباری توسط مدیریت' . ($reason ? (' — ' . $reason) : ''),
                $actorUserId,
            ]);

            $this->log('student_credit', $studentId, 'remove_balance', $actorUserId, [
                'removed_amount' => $current, 'reason' => $reason,
            ]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        return $current;
    }

    private function generateReceiptNo(): string
    {
        return 'RC' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
    }

    /**
     * شناسه‌ی مشترک برای گروه‌بندی چند ردیف payments که در یک عملیات
     * پرداخت واحد ساخته می‌شوند (نگاه کنید به payTowardBalance و
     * settleFullBalancePayment) — تا در پنل ادمین/والد و در رسید، این
     * ردیف‌ها به‌صورت «یک پرداخت واحد» با «یک رسید واحد» دیده شوند.
     */
    private function generateBatchId(): string
    {
        return 'PB' . date('Ymd') . strtoupper(bin2hex(random_bytes(5)));
    }

    /**
     * کلید گروه‌بندی یک ردیف payments: اگر batch_id داشته باشد همان،
     * وگرنه خود id (یعنی این ردیف به‌تنهایی یک پرداخت مستقل است).
     */
    private function paymentGroupKey(array $payment): string
    {
        return $payment['batch_id'] ?: ('P' . $payment['id']);
    }

    /**
     * تاریخچه‌ی پرداخت‌های یک دانش‌آموز، گروه‌بندی‌شده به‌ازای «هر پرداخت»
     * (نه به‌ازای هر ردیف داخلی payments) — طبق الزام کسب‌وکار: برای هر
     * پرداخت، فقط یک رسید باید صادر شود، حتی اگر آن پرداخت پشت‌صحنه روی
     * چند ردیف بدهی (چند قسط شهریه/هزینه‌ی جانبی) اعمال شده باشد.
     *
     * هر آیتم برگشتی معادل قبلی است (id, method, amount, paid_at, notes,
     * operator_name) به‌علاوه‌ی 'item_count' (تعداد ردیف‌های داخلی این
     * پرداخت). id برگشتی، کوچک‌ترین id داخل همان گروه است و همان چیزی
     * است که برای لینک رسید (receipt.php) و حذف پرداخت استفاده می‌شود.
     *
     * @param bool $excludeAdjustments اگر true باشد، ردیف‌های اصلاح دستی
     *   مدیریت (method='manual_adjustment') از نتیجه حذف می‌شوند (برای
     *   نمایش در پنل والد، چون این ردیف‌ها رسید واقعی پرداخت نیستند).
     */
    public function getStudentPaymentHistoryGrouped(int $studentId, bool $excludeAdjustments = false): array
    {
        $methodFilter = $excludeAdjustments ? "AND p.method != 'manual_adjustment'" : '';

        $stmt = $this->pdo->prepare("
            SELECT g.id, g.group_key, g.method, g.paid_at, g.operator_user_id, g.notes,
                   g.amount, g.item_count, u.full_name AS operator_name
            FROM (
                SELECT MIN(p.id) AS id, COALESCE(p.batch_id, CONCAT('P', p.id)) AS group_key,
                       p.method, p.paid_at, p.operator_user_id, p.notes,
                       SUM(p.amount) AS amount, COUNT(*) AS item_count
                FROM payments p
                WHERE p.student_id = ? {$methodFilter}
                GROUP BY group_key
            ) g
            LEFT JOIN users u ON u.id = g.operator_user_id
            ORDER BY g.paid_at DESC, g.id DESC
        ");
        $stmt->execute([$studentId]);
        return $stmt->fetchAll();
    }

    /**
     * جزئیات کامل یک «پرداخت» (یعنی همه‌ی ردیف‌های payments که با آن
     * هم‌گروه‌اند) برای ساخت یک رسید واحد — نگاه کنید به parent/receipt.php.
     * $paymentId می‌تواند id هر یک از ردیف‌های داخل آن گروه باشد.
     *
     * @return array{student_id:int, student_name:string, method:string, paid_at:string,
     *   operator_name:?string, notes:?string, receipt_no:string, total_amount:int,
     *   payment_ids:int[], items: array<int, array{title:string, amount:int, class_name:?string, term_title:?string}>}
     */
    public function getPaymentBatchDetails(int $paymentId): ?array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM payments WHERE id=?");
        $stmt->execute([$paymentId]);
        $anchor = $stmt->fetch();
        if (!$anchor) return null;

        if ($anchor['batch_id']) {
            $rowsStmt = $this->pdo->prepare("
                SELECT p.*, u.full_name AS operator_name
                FROM payments p LEFT JOIN users u ON u.id = p.operator_user_id
                WHERE p.batch_id = ? ORDER BY p.id
            ");
            $rowsStmt->execute([$anchor['batch_id']]);
        } else {
            $rowsStmt = $this->pdo->prepare("
                SELECT p.*, u.full_name AS operator_name
                FROM payments p LEFT JOIN users u ON u.id = p.operator_user_id
                WHERE p.id = ?
            ");
            $rowsStmt->execute([$paymentId]);
        }
        $rows = $rowsStmt->fetchAll();
        if (!$rows) return null;

        $studentStmt = $this->pdo->prepare("SELECT full_name FROM students WHERE id=?");
        $studentStmt->execute([(int)$anchor['student_id']]);
        $studentName = (string)($studentStmt->fetchColumn() ?: '');

        $items = [];
        $paymentIds = [];
        $totalAmount = 0;
        $receiptNos = [];

        foreach ($rows as $row) {
            $paymentIds[] = (int)$row['id'];
            $totalAmount += (int)$row['amount'];
            if ($row['receipt_no']) $receiptNos[] = $row['receipt_no'];

            $itemTitle = 'پرداخت مالی';
            $className = null;
            $termTitle = null;

            if ($row['installment_id']) {
                $s2 = $this->pdo->prepare("
                    SELECT t.title AS tuition_title, c.name AS class_name, term.title AS term_title
                    FROM tuition_installments ti
                    JOIN tuitions t ON t.id = ti.tuition_id
                    JOIN classes c ON c.id = t.class_id
                    LEFT JOIN terms term ON term.id = c.term_id
                    WHERE ti.id = ?
                ");
                $s2->execute([$row['installment_id']]);
                $ins = $s2->fetch();
                if ($ins) {
                    $itemTitle = $ins['tuition_title'] ?: ('شهریه — ' . $ins['class_name']);
                    $className = $ins['class_name'];
                    $termTitle = $ins['term_title'];
                }
            } elseif ($row['charge_id']) {
                $s2 = $this->pdo->prepare("
                    SELECT ft.name, c.name AS class_name, term.title AS term_title
                    FROM student_charges sc
                    JOIN fee_types ft ON ft.id = sc.fee_type_id
                    LEFT JOIN classes c ON c.id = sc.class_id
                    LEFT JOIN terms term ON term.id = c.term_id
                    WHERE sc.id = ?
                ");
                $s2->execute([$row['charge_id']]);
                $chg = $s2->fetch();
                if ($chg) {
                    $itemTitle = $chg['name'];
                    $className = $chg['class_name'];
                    $termTitle = $chg['term_title'];
                }
            }

            $items[] = [
                'title'      => $itemTitle,
                'amount'     => (int)$row['amount'],
                'class_name' => $className,
                'term_title' => $termTitle,
            ];
        }

        $first = $rows[0];

        return [
            'student_id'    => (int)$anchor['student_id'],
            'student_name'  => $studentName,
            'method'        => $first['method'],
            'paid_at'       => $first['paid_at'],
            'operator_name' => $first['operator_name'],
            'notes'         => $first['notes'],
            'receipt_no'    => $anchor['batch_id'] ?: ($receiptNos[0] ?? ('#' . $anchor['id'])),
            'total_amount'  => $totalAmount,
            'payment_ids'   => $paymentIds,
            'items'         => $items,
        ];
    }

    /**
     * حذف کامل و همیشگی یک «پرداخت» — یعنی همه‌ی ردیف‌های payments که
     * با ردیف داده‌شده هم‌گروه‌اند (نگاه کنید به paymentGroupKey/batch_id).
     * فقط مدیر و فقط با تایید صریح در پنل. طبق همان الگوی deleteCharge:
     * اثر این پرداخت روی قسط شهریه/هزینه‌ی جانبی مربوطه پیش از حذف
     * برگردانده می‌شود (amount_paid و status دوباره محاسبه می‌شوند) تا
     * بدهی واقعی دانش‌آموز دوباره درست منعکس شود؛ رکورد پرداخت را روی
     * اعتبار (بستانکاری) تبدیل نمی‌کنیم چون خود همین حذف یعنی «این پول
     * دریافت نشده»، نه اینکه اضافه پرداخت شده باشد.
     *
     * ردیف‌های method='manual_adjustment' از این طریق حذف نمی‌شوند (این‌ها
     * قبلاً از طریق «اصلاح مبلغ پرداختی» به‌طور صریح مدیریت می‌شوند).
     */
    public function deletePaymentBatch(int $paymentId, ?string $reason, int $actorUserId): array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM payments WHERE id=?");
        $stmt->execute([$paymentId]);
        $anchor = $stmt->fetch();
        if (!$anchor) {
            throw new RuntimeException('پرداخت یافت نشد.');
        }
        if ($anchor['method'] === 'manual_adjustment') {
            throw new RuntimeException('رکوردهای اصلاح دستی از این طریق حذف نمی‌شوند.');
        }

        if ($anchor['batch_id']) {
            $rowsStmt = $this->pdo->prepare("SELECT * FROM payments WHERE batch_id = ? ORDER BY id");
            $rowsStmt->execute([$anchor['batch_id']]);
        } else {
            $rowsStmt = $this->pdo->prepare("SELECT * FROM payments WHERE id = ?");
            $rowsStmt->execute([$paymentId]);
        }
        $rows = $rowsStmt->fetchAll();

        $studentId = (int)$anchor['student_id'];
        $totalAmount = 0;
        $deletedIds = [];

        $this->pdo->beginTransaction();
        try {
            foreach ($rows as $payment) {
                $pid = (int)$payment['id'];
                $amount = (int)$payment['amount'];
                $totalAmount += $amount;
                $deletedIds[] = $pid;

                if ($payment['installment_id']) {
                    $insStmt = $this->pdo->prepare("SELECT * FROM tuition_installments WHERE id=?");
                    $insStmt->execute([$payment['installment_id']]);
                    $ins = $insStmt->fetch();
                    if ($ins) {
                        $net = max(0, (int)$ins['amount'] - (int)($ins['discount_amount'] ?? 0));
                        $newPaid = max(0, (int)$ins['amount_paid'] - $amount);
                        $newStatus = $newPaid <= 0 ? 'pending' : ($newPaid >= $net ? 'paid' : 'partial');
                        if ($newStatus === 'pending') {
                            $this->pdo->prepare("
                                UPDATE tuition_installments SET amount_paid=?, status=?, paid_at=NULL WHERE id=?
                            ")->execute([$newPaid, $newStatus, $payment['installment_id']]);
                        } else {
                            $this->pdo->prepare("
                                UPDATE tuition_installments SET amount_paid=?, status=? WHERE id=?
                            ")->execute([$newPaid, $newStatus, $payment['installment_id']]);
                        }
                    }
                } elseif ($payment['charge_id']) {
                    $chStmt = $this->pdo->prepare("SELECT * FROM student_charges WHERE id=?");
                    $chStmt->execute([$payment['charge_id']]);
                    $ch = $chStmt->fetch();
                    if ($ch) {
                        $paidStmt = $this->pdo->prepare("SELECT COALESCE(SUM(amount),0) s FROM payments WHERE charge_id = ? AND id != ?");
                        $paidStmt->execute([$payment['charge_id'], $pid]);
                        $remainingPaid = (int)$paidStmt->fetch()['s'];
                        $net = max(0, (int)$ch['amount'] - (int)$ch['discount_amount']);
                        $newStatus = $remainingPaid <= 0 ? 'unpaid' : ($remainingPaid >= $net ? 'paid' : 'partial');
                        $this->pdo->prepare("UPDATE student_charges SET status=? WHERE id=?")->execute([$newStatus, $payment['charge_id']]);
                    }
                }

                $this->log('payment', $pid, 'delete', $actorUserId, [
                    'student_id' => $studentId, 'amount' => $amount, 'method' => $payment['method'],
                    'installment_id' => $payment['installment_id'], 'charge_id' => $payment['charge_id'],
                    'batch_id' => $payment['batch_id'], 'reason' => $reason,
                ]);
            }

            $placeholders = implode(',', array_fill(0, count($deletedIds), '?'));
            $this->pdo->prepare("DELETE FROM payments WHERE id IN ({$placeholders})")->execute($deletedIds);

            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        $msg = 'یک پرداخت به مبلغ ' . number_format($totalAmount) . ' تومان توسط مدیریت حذف شد و دوباره به‌عنوان بدهی در حساب شما ثبت شد.';
        if ($reason) {
            $msg .= ' (دلیل: ' . $reason . ')';
        }
        $this->notifyParentMessage($studentId, 'پرداخت حذف شد', $msg, $actorUserId);

        return ['deleted_ids' => $deletedIds, 'total_amount' => $totalAmount, 'student_id' => $studentId];
    }

    // =================================================================
    // تخفیف‌ها — فقط مدیر مجاز است (بررسی نقش در لایه‌ی صفحه انجام می‌شود)
    // =================================================================

    public function applyDiscount(string $targetType, int $targetId, string $discountType, float $value, string $reason, int $appliedBy): int
    {
        if (!in_array($targetType, ['installment', 'charge'], true)) {
            throw new InvalidArgumentException('نوع هدف تخفیف نامعتبر است.');
        }

        if ($targetType === 'installment') {
            $stmt = $this->pdo->prepare("SELECT amount FROM tuition_installments WHERE id=?");
        } else {
            $stmt = $this->pdo->prepare("SELECT amount FROM student_charges WHERE id=?");
        }
        $stmt->execute([$targetId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new RuntimeException('مورد هدف تخفیف یافت نشد.');
        }

        $baseAmount = (int)$row['amount'];
        $computed = $discountType === 'percent'
            ? (int)round($baseAmount * ($value / 100))
            : (int)round($value);
        $computed = max(0, min($computed, $baseAmount));

        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare("
                INSERT INTO discounts (target_type, target_id, discount_type, value, computed_amount, reason, applied_by)
                VALUES (?,?,?,?,?,?,?)
            ");
            $stmt->execute([$targetType, $targetId, $discountType, $value, $computed, $reason, $appliedBy]);
            $discountId = (int)$this->pdo->lastInsertId();

            if ($targetType === 'installment') {
                $this->pdo->prepare("UPDATE tuition_installments SET discount_amount = discount_amount + ? WHERE id=?")
                    ->execute([$computed, $targetId]);
            } else {
                $this->pdo->prepare("UPDATE student_charges SET discount_amount = discount_amount + ? WHERE id=?")
                    ->execute([$computed, $targetId]);
            }

            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        $this->log('discount', $discountId, 'discount_apply', $appliedBy, [
            'target_type' => $targetType, 'target_id' => $targetId, 'computed_amount' => $computed, 'reason' => $reason,
        ]);

        return $discountId;
    }

    /**
     * حذف نرم یک تخفیف (مبلغ آن به بدهی برمی‌گردد). فقط مدیر.
     */
    public function removeDiscount(int $discountId, int $removedBy): void
    {
        $stmt = $this->pdo->prepare("SELECT * FROM discounts WHERE id=? AND removed_at IS NULL");
        $stmt->execute([$discountId]);
        $d = $stmt->fetch();
        if (!$d) {
            throw new RuntimeException('تخفیف یافت نشد یا قبلاً حذف شده است.');
        }

        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare("UPDATE discounts SET removed_at = NOW(), removed_by = ? WHERE id=?")
                ->execute([$removedBy, $discountId]);

            if ($d['target_type'] === 'installment') {
                $this->pdo->prepare("UPDATE tuition_installments SET discount_amount = GREATEST(0, discount_amount - ?) WHERE id=?")
                    ->execute([$d['computed_amount'], $d['target_id']]);
            } else {
                $this->pdo->prepare("UPDATE student_charges SET discount_amount = GREATEST(0, discount_amount - ?) WHERE id=?")
                    ->execute([$d['computed_amount'], $d['target_id']]);
            }

            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        $this->log('discount', $discountId, 'discount_remove', $removedBy, ['target_type' => $d['target_type'], 'target_id' => $d['target_id']]);
    }

    // =================================================================
    // پیامک‌ها — استفاده از SmsProvider موجود پروژه
    // =================================================================

    private function getParentPhones(int $studentId): array
    {
        $stmt = $this->pdo->prepare("
            SELECT s.phone AS student_phone, u.father_phone, u.mother_phone
            FROM students s
            LEFT JOIN student_parent sp ON sp.student_id = s.id
            LEFT JOIN users u ON u.id = sp.parent_user_id
            WHERE s.id = ? LIMIT 1
        ");
        $stmt->execute([$studentId]);
        $row = $stmt->fetch() ?: [];
        return array_values(array_filter([
            $row['father_phone'] ?? null,
            $row['mother_phone'] ?? null,
        ]));
    }

    /**
     * تمام شماره‌های ثبت‌شده (دانش‌آموز + پدر + مادر) — طبق الزام کسب‌وکار
     * فقط برای پیامک «تایید پرداخت شهریه» استفاده می‌شود، نه سایر پیامک‌ها.
     */
    private function getAllPhones(int $studentId): array
    {
        $stmt = $this->pdo->prepare("
            SELECT s.phone AS student_phone, u.father_phone, u.mother_phone
            FROM students s
            LEFT JOIN student_parent sp ON sp.student_id = s.id
            LEFT JOIN users u ON u.id = sp.parent_user_id
            WHERE s.id = ? LIMIT 1
        ");
        $stmt->execute([$studentId]);
        $row = $stmt->fetch() ?: [];
        return array_values(array_filter([
            $row['student_phone'] ?? null,
            $row['father_phone'] ?? null,
            $row['mother_phone'] ?? null,
        ]));
    }

    /**
     * برای هر تغییری که روی شهریه/هزینه‌های یک دانش‌آموز انجام می‌شود
     * (ثبت، ویرایش، پرداخت، اصلاح دستی پرداختی)، یک پیام داخلی در بخش
     * «پیام‌ها»ی پنل والد ثبت می‌شود — جدا از پیامک، که طبق تصمیم کسب‌وکار
     * فقط برای شهریه‌ی ترم و شهریه‌ی کتاب ارسال می‌شود. این پیام همیشه
     * (برای همه‌ی نوع تغییرات مالی) ثبت می‌شود تا والدین در اپ خودشان
     * تاریخچه‌ی کامل تغییرات را ببینند، حتی وقتی پیامکی در کار نبوده.
     *
     * فرستنده: کاربر ادمین انجام‌دهنده‌ی عملیات (sender_role='admin').
     * اگر actorUserId نامعتبر بود (مثلاً عملیات سیستمی)، از اولین کاربر
     * ادمین موجود به‌عنوان فرستنده استفاده می‌شود تا هرگز پیام بی‌فرستنده
     * (که خطای FK می‌دهد) ثبت نشود.
     */
    private function notifyParentMessage(int $studentId, string $title, string $body, int $actorUserId): void
    {
        $senderId = $actorUserId;
        if ($senderId <= 0) {
            $senderId = (int)($this->pdo->query("SELECT id FROM users WHERE role='admin' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
            if ($senderId <= 0) return; // هیچ ادمینی در سیستم نیست؛ از ثبت پیام بی‌فرستنده صرف‌نظر می‌شود
        }

        $this->pdo->prepare("
            INSERT INTO messages (sender_id, sender_role, recipient_role, student_id, title, body)
            VALUES (?, 'admin', 'parent', ?, ?, ?)
        ")->execute([$senderId, $studentId, $title, $body]);
    }

    private function notifyNewCharge(int $chargeId, int $actorUserId = 0, bool $sendSms = true): void
    {
        $stmt = $this->pdo->prepare("
            SELECT sc.*, s.full_name AS student_name, ft.name AS fee_name, ft.category AS fee_category
            FROM student_charges sc
            JOIN students s ON s.id = sc.student_id
            JOIN fee_types ft ON ft.id = sc.fee_type_id
            WHERE sc.id = ?
        ");
        $stmt->execute([$chargeId]);
        $charge = $stmt->fetch();
        if (!$charge) return;

        // اعلان داخلی در پیام‌های پنل والد — برای هر نوع هزینه، صرف‌نظر از
        // اینکه پیامک ارسال می‌شود یا نه (طبق الزام: تمام تغییرات شهریه
        // باید در پیام‌های پنل والد اعلان شوند)
        $this->notifyParentMessage(
            (int)$charge['student_id'],
            'هزینه‌ی جدید ثبت شد',
            'هزینه‌ی «' . $charge['fee_name'] . '» به مبلغ ' . number_format((int)$charge['amount']) . ' تومان برای فرزند شما ثبت شد.',
            $actorUserId
        );

        // طبق تصمیم کسب‌وکار (به‌روزشده): پیامک فقط برای «هزینه‌ی کتاب»
        // (fee_category = 'book') در نظر گرفته می‌شود، و آن هم فقط وقتی
        // این هزینه همراه با یک شهریه‌ی جدید در همان ثبت گروهی
        // (createBillingEntry) ثبت شده باشد (یعنی tuition_id این هزینه
        // مقداردهی شده). هزینه‌ی کتابی که مستقل/بعداً ثبت می‌شود
        // (admin/charges.php، بدون شهریه‌ی همراه) پیامک جداگانه نمی‌گیرد؛
        // در آن حالت createBillingEntry مسئول ارسال یک پیامک ترکیبی واحد
        // (شهریه + کتاب) است. برای همه‌ی هزینه‌های دیگر (جزوه، امتحان
        // جبرانی، ثبت‌نام، سایر) هیچ‌وقت پیامک ارسال نمی‌شود.
        if (!$sendSms || $charge['fee_category'] !== 'book' || $charge['tuition_id'] === null) {
            return;
        }

        $this->sendAccountingSms((int)$charge['student_id'], 'new_charge', [
            'fee_title'    => $charge['fee_name'],
            'amount'       => number_format((int)$charge['amount']),
            'student_name' => $charge['student_name'],
        ]);
    }

    private function notifyPaymentSuccess(int $studentId, int $paymentId, string $itemTitle, int $amount, int $actorUserId = 0): void
    {
        $this->sendPaymentSuccessSms($studentId, $itemTitle, $amount);
        $this->notifyParentMessage(
            $studentId,
            'پرداخت ثبت شد',
            'پرداخت ' . number_format($amount) . ' تومان بابت ' . $itemTitle . ' برای فرزند شما ثبت شد.',
            $actorUserId
        );
    }

    /**
     * ارسال پیامک تایید پرداخت. عمومی است چون فرآیند بازگشت از درگاه آنلاین
     * (parent/tuition_callback.php) خارج از این کلاس این پیامک را صدا می‌زند.
     */
    public function sendPaymentSuccessSms(int $studentId, string $itemTitle, int $amount): void
    {
        $stmt = $this->pdo->prepare("SELECT full_name FROM students WHERE id=?");
        $stmt->execute([$studentId]);
        $studentName = $stmt->fetchColumn() ?: '';

        // طبق الزام کسب‌وکار: تاییدیه‌ی پرداخت شهریه به «همه‌ی شماره‌های
        // ثبت‌شده» (دانش‌آموز + پدر + مادر) ارسال می‌شود، بر خلاف سایر
        // پیامک‌های حسابداری که فقط به پدر/مادر می‌روند.
        $this->sendAccountingSms($studentId, 'payment_success', [
            'amount'       => number_format($amount),
            'item_title'   => $itemTitle,
            'student_name' => $studentName,
        ], true);
    }

    /**
     * ارسال پیامک حسابداری با استفاده از قالب ذخیره‌شده در sms_templates.
     * اگر SmsProvider یا تنظیمات پیامکی موجود نباشد، فقط در sms_logs با
     * وضعیت pending ثبت می‌شود (رفتار مشابه بقیه‌ی پروژه).
     */
    private function sendAccountingSms(int $studentId, string $templateKey, array $vars, bool $useAllPhones = false): void
    {
        $settingsRow = $this->pdo->query("SELECT * FROM app_settings ORDER BY id DESC LIMIT 1")->fetch() ?: [];
        $vars['balance']  = number_format($this->getStudentBalance($studentId));
        $vars['app_name'] = $settingsRow['app_name'] ?? 'آموزشگاه زبان';

        require_once __DIR__ . '/SmsProvider.php';
        $sms = new SmsProvider($this->pdo, $settingsRow);
        $text = $sms->renderTemplate($templateKey, $vars);
        if ($text === '') return;

        $phones = $useAllPhones ? $this->getAllPhones($studentId) : $this->getParentPhones($studentId);
        foreach ($phones as $phone) {
            $logStmt = $this->pdo->prepare("
                INSERT INTO sms_logs (student_id, recipient_phone, type, message_text, status)
                VALUES (?, ?, ?, ?, 'pending')
            ");
            $logStmt->execute([$studentId, $phone, $templateKey, $text]);
            $logId = (int)$this->pdo->lastInsertId();

            $result = $sms->sendScoreSms($phone, $text); // متد عمومی ارسال موجود در SmsProvider
            $status = $result['success'] ? 'sent' : 'failed';
            $this->pdo->prepare("UPDATE sms_logs SET status=?, provider_response=? WHERE id=?")
                ->execute([$status, $result['raw'] ?? null, $logId]);
        }
    }

    /**
     * ارسال پیامک بدهی بالا برای یک دانش‌آموز مشخص — طبق الزام کسب‌وکار،
     * فقط از بخش «بدهکاران با بدهی بالا» و فقط پس از تایید صریح مدیر
     * (کلیک روی دکمه‌ی ارسال) فراخوانی می‌شود، هرگز به‌صورت خودکار/گروهی.
     * از قالب پیامکی با کلید 'high_debt' استفاده می‌کند (باید از قبل در
     * صفحه‌ی «قالب‌های پیامک» ساخته شده باشد).
     */
    public function sendHighDebtNotification(int $studentId, int $actorUserId): void
    {
        $this->sendAccountingSms($studentId, 'high_debt', [
            'student_name' => $this->getStudentName($studentId),
        ]);
        $this->log('student', $studentId, 'high_debt_sms', $actorUserId, []);
    }

    /**
     * پیامک یادآوری بدهی به یک دانش‌آموز «انصرافی» که هنوز مانده‌حساب
     * بدهکار دارد — دقیقاً مشابه sendHighDebtNotification بالا (همان
     * روش ارسال به شماره‌های والدین)، فقط با قالب پیامک جداگانه
     * (withdrawn_debt) چون لحن پیام باید به انصراف اشاره کند.
     */
    public function sendWithdrawnDebtNotification(int $studentId, int $actorUserId): void
    {
        $this->sendAccountingSms($studentId, 'withdrawn_debt', [
            'student_name' => $this->getStudentName($studentId),
        ]);
        $this->log('withdrawn_debt', $studentId, 'withdrawn_debt_sms', $actorUserId, []);
    }

    /**
     * تعداد دانش‌آموزان «فعال» (is_active=1) — برای نمایش در داشبورد اصلی
     * پنل مدیر (طبق الزام: در پنل اصلی فقط تعداد دانش‌آموزان فعال نمایش
     * داده شود، نه تعداد کل دانش‌آموزان شامل ترک‌تحصیلی‌ها).
     */
    public function getActiveStudentCount(): int
    {
        return (int)$this->pdo->query("SELECT COUNT(*) FROM students WHERE is_active = 1")->fetchColumn();
    }

    // =================================================================
    // بدهکاران انصرافی
    // =================================================================

    /**
     * لیست دانش‌آموزان غیرفعال (انصرافی) که هنوز مانده‌حساب بدهکار دارند.
     */
    public function getWithdrawnDebtors(string $search = ''): array
    {
        $sql = "SELECT s.* FROM students s WHERE s.is_active = 0";
        $params = [];
        if ($search !== '') {
            $sql .= " AND (s.full_name LIKE ? OR s.national_code LIKE ?)";
            $params[] = "%$search%";
            $params[] = "%$search%";
        }
        $sql .= " ORDER BY s.full_name";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $withdrawn = $stmt->fetchAll();

        $debtors = [];
        foreach ($withdrawn as $s) {
            $balance = $this->getStudentBalance((int)$s['id']);
            if ($balance > 0) {
                $s['balance'] = $balance;
                $s['parents'] = $this->getStudentParentsContact((int)$s['id']);
                $debtors[] = $s;
            }
        }
        return $debtors;
    }

    /**
     * حذف دائمی یک دانش‌آموز از لیست «بدهکاران انصرافی» پس از تسویه‌ی کامل.
     * توجه: این عمل رکورد مالی را پاک نمی‌کند؛ فقط یک برچسب زمانی می‌گذارد
     * که دیگر در لیست بدهکاران فعال نمایش داده نشود (چون بدهی صفر شده).
     * پیش از این عمل بررسی می‌شود که واقعاً مانده صفر باشد.
     */
    public function purgeFromWithdrawnDebtors(int $studentId, int $actorUserId): void
    {
        $balance = $this->getStudentBalance($studentId);
        if ($balance > 0) {
            throw new RuntimeException('این دانش‌آموز هنوز بدهی تسویه‌نشده دارد.');
        }
        $this->pdo->prepare("UPDATE students SET withdrawn_debt_flagged_at = NULL WHERE id=?")->execute([$studentId]);
        $this->log('withdrawn_debt', $studentId, 'remove_from_withdrawn', $actorUserId, []);
    }

    /**
     * علامت‌گذاری دانش‌آموز به‌عنوان «ترک تحصیل» (غیرفعال). اگر مانده‌حساب
     * بدهکار داشته باشد، withdrawn_debt_flagged_at ثبت می‌شود تا در لیست
     * «بدهکاران انصرافی» (همراه با اطلاعات تماس) نمایش داده شود.
     */
    public function markStudentWithdrawn(int $studentId, int $actorUserId): void
    {
        $balance = $this->getStudentBalance($studentId);
        $this->pdo->prepare("
            UPDATE students SET is_active = 0, withdrawn_debt_flagged_at = IF(? > 0, NOW(), NULL) WHERE id=?
        ")->execute([$balance, $studentId]);
        $this->log('student', $studentId, 'mark_withdrawn', $actorUserId, ['balance_at_withdrawal' => $balance]);
    }

    /**
     * بازگرداندن دانش‌آموز به وضعیت «فعال».
     */
    public function markStudentActive(int $studentId, int $actorUserId): void
    {
        $this->pdo->prepare("UPDATE students SET is_active = 1, withdrawn_debt_flagged_at = NULL WHERE id=?")->execute([$studentId]);
        $this->log('student', $studentId, 'mark_active', $actorUserId, []);
    }

    /**
     * حذف کامل و دائمی یک دانش‌آموز ترک‌تحصیل‌کرده، فقط پس از تسویه‌ی کامل
     * بدهی (مانده = صفر). طبق الزام کسب‌وکار: «بعد از اینکه شهریه را از آن
     * دانش‌آموز گرفتیم، بتوانیم آن دانش‌آموز را کاملاً حذف کنیم». این عمل
     * دستی است و فقط با کلیک صریح مدیر در بخش «بدهکاران انصرافی» یا لیست
     * دانش‌آموزان ترک‌تحصیل‌کرده انجام می‌شود؛ پیش از حذف واقعی، در
     * accounting_audit_log یک رکورد نهایی ثبت می‌شود تا سابقه‌ی این حذف
     * (نه محتوای مالی، که با ON DELETE CASCADE پاک می‌شود) باقی بماند.
     *
     * توجه مهم: این متد فقط برای دانش‌آموزانی مجاز است که already is_active=0
     * (ترک تحصیل کرده) باشند — حذف مستقیم دانش‌آموز فعال از این مسیر ممکن
     * نیست (باید ابتدا با markStudentWithdrawn غیرفعال شود).
     */
    public function permanentlyDeleteStudent(int $studentId, int $actorUserId): void
    {
        $stmt = $this->pdo->prepare("SELECT * FROM students WHERE id=?");
        $stmt->execute([$studentId]);
        $student = $stmt->fetch();
        if (!$student) {
            throw new RuntimeException('دانش‌آموز یافت نشد.');
        }
        if ((int)$student['is_active'] === 1) {
            throw new RuntimeException('فقط دانش‌آموزانی که وضعیت «ترک تحصیل» دارند قابل حذف کامل هستند.');
        }
        $balance = $this->getStudentBalance($studentId);
        if ($balance > 0) {
            throw new RuntimeException('این دانش‌آموز هنوز بدهی تسویه‌نشده دارد؛ ابتدا شهریه را دریافت کنید.');
        }

        $this->log('student', $studentId, 'permanent_delete', $actorUserId, [
            'full_name' => $student['full_name'], 'national_code' => $student['national_code'],
        ]);

        $this->pdo->prepare("DELETE FROM students WHERE id=?")->execute([$studentId]);
    }

    // =================================================================
    // بدهکاران با بدهی بالا (بر اساس آستانه‌ی سراسری تنظیمات)
    // =================================================================

    /**
     * لیست دانش‌آموزان فعالی که مانده‌حساب (شهریه‌ی کل باقیمانده) آن‌ها از
     * آستانه‌ی سراسری تعیین‌شده در تنظیمات (app_settings.high_balance_threshold)
     * بیشتر است، به همراه اطلاعات تماس دانش‌آموز/والدین. اگر آستانه تنظیم
     * نشده باشد (NULL یا صفر)، آرایه‌ی خالی برمی‌گرداند.
     */
    public function getHighBalanceDebtors(?int $threshold): array
    {
        if (!$threshold || $threshold <= 0) {
            return [];
        }

        $stmt = $this->pdo->query("SELECT id, full_name, avatar, national_code, phone FROM students WHERE is_active = 1 ORDER BY full_name");
        $activeStudents = $stmt->fetchAll();

        $result = [];
        foreach ($activeStudents as $s) {
            $balance = $this->getStudentBalance((int)$s['id']);
            if ($balance >= $threshold) {
                $s['balance'] = $balance;
                $s['parents'] = $this->getStudentParentsContact((int)$s['id']);
                $result[] = $s;
            }
        }

        usort($result, fn($a, $b) => $b['balance'] <=> $a['balance']);
        return $result;
    }

    /**
     * اطلاعات تماس والدین یک دانش‌آموز (نام، شماره پدر/مادر) — برای نمایش
     * در لیست بدهکاران با بدهی بالا و بدهکاران انصرافی.
     */
    public function getStudentParentsContact(int $studentId): array
    {
        $stmt = $this->pdo->prepare("
            SELECT u.full_name, u.father_phone, u.mother_phone
            FROM student_parent sp JOIN users u ON u.id = sp.parent_user_id
            WHERE sp.student_id = ?
        ");
        $stmt->execute([$studentId]);
        return $stmt->fetchAll();
    }
}
