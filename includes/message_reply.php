<?php
// =====================================================================
// includes/message_reply.php — پاسخ «یک‌باره» به پیام‌های دریافتی + پایان گفتگو
// برای صندوق دریافتی مدیر و معلم.
//
//  • هر پیام دریافتی فقط یک‌بار قابل پاسخ است (سمت سرور هم بررسی می‌شود).
//  • با «پایان گفتگو» پیام بسته می‌شود و دیگر پاسخی ثبت نمی‌شود.
//  • مقصد پاسخ: فرستنده‌ی پیام (والدین / مدیر / معلم).
// =====================================================================

/**
 * پردازش POST پاسخ/پایان گفتگو. خروجی: [flash, errors]
 * $myRole: 'admin' | 'teacher' ، $teacherId: شناسه‌ی رکورد teachers (برای معلم)
 */
function msg_handle_post(PDO $pdo, array $user, string $myRole, int $teacherId): array
{
    $act = $_POST['msg_action'] ?? '';
    if (!in_array($act, ['reply', 'close'], true)) return ['', []];

    $id = (int)($_POST['message_id'] ?? 0);
    $st = $pdo->prepare("SELECT * FROM messages WHERE id=?");
    $st->execute([$id]);
    $m = $st->fetch();

    // پیام باید واقعاً در صندوق دریافتی همین کاربر باشد
    $mine = $m && (
        ($myRole === 'admin'   && $m['recipient_role'] === 'admin') ||
        ($myRole === 'teacher' && $m['recipient_role'] === 'teacher' && (int)$m['recipient_teacher_id'] === $teacherId && $teacherId > 0)
    );
    if (!$mine) return ['', ['پیام پیدا نشد.']];
    if ((int)($m['conversation_closed'] ?? 0) === 1) return ['', ['این گفتگو پایان یافته است.']];

    if ($act === 'close') {
        $pdo->prepare("UPDATE messages SET conversation_closed=1, closed_at=NOW() WHERE id=?")->execute([$id]);
        return ['گفتگو پایان یافت.', []];
    }

    // --- reply ---
    $body = trim($_POST['reply_body'] ?? '');
    if ($body === '') return ['', ['متن پاسخ را بنویسید.']];
    if (mb_strlen($body) > 2000) return ['', ['پاسخ بیش از ۲۰۰۰ حرف است.']];

    // یک‌بار پاسخ
    $st = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE reply_to_id=? AND sender_id=? AND sender_role=?");
    $st->execute([$id, $user['id'], $myRole]);
    if ((int)$st->fetchColumn() > 0) return ['', ['به این پیام قبلاً پاسخ داده‌اید؛ فقط یک‌بار می‌توان پاسخ داد.']];

    $title = mb_substr('پاسخ: ' . $m['title'], 0, 250);
    $senderRole = $m['sender_role'];

    $pdo->beginTransaction();
    try {
        if ($senderRole === 'parent') {
            $pdo->prepare("INSERT INTO messages (sender_id, sender_role, recipient_role, student_id, title, body, reply_to_id)
                           VALUES (?,?,'parent',?,?,?,?)")
                ->execute([$user['id'], $myRole, $m['student_id'], $title, $body, $id]);
        } elseif ($senderRole === 'admin') {          // معلم به مدیر
            $pdo->prepare("INSERT INTO messages (sender_id, sender_role, recipient_role, title, body, reply_to_id)
                           VALUES (?,?,'admin',?,?,?)")
                ->execute([$user['id'], $myRole, $title, $body, $id]);
        } elseif ($senderRole === 'teacher') {        // مدیر به معلم
            $t = $pdo->prepare("SELECT id FROM teachers WHERE user_id=?");
            $t->execute([$m['sender_id']]);
            $tid = (int)$t->fetchColumn();
            if (!$tid) throw new RuntimeException('معلم مقصد پیدا نشد.');
            $pdo->prepare("INSERT INTO messages (sender_id, sender_role, recipient_role, recipient_teacher_id, title, body, reply_to_id)
                           VALUES (?,?,'teacher',?,?,?,?)")
                ->execute([$user['id'], $myRole, $tid, $title, $body, $id]);
        } else {
            throw new RuntimeException('فرستنده‌ی پیام قابل پاسخ نیست.');
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        return ['', [$e instanceof RuntimeException ? $e->getMessage() : 'ثبت پاسخ انجام نشد.']];
    }
    return ['پاسخ ارسال شد.', []];
}

/** پاسخ‌هایی که این کاربر قبلاً داده: [message_id => ردیف پاسخ] */
function msg_load_replies(PDO $pdo, array $messageIds, int $myUserId, string $myRole): array
{
    $ids = array_values(array_filter(array_map('intval', $messageIds)));
    if (!$ids) return [];
    $in = implode(',', $ids);
    $st = $pdo->prepare("SELECT * FROM messages WHERE reply_to_id IN ($in) AND sender_id=? AND sender_role=?");
    $st->execute([$myUserId, $myRole]);
    $out = [];
    foreach ($st->fetchAll() as $r) $out[(int)$r['reply_to_id']] = $r;
    return $out;
}

/** بخش پاسخ / پایان گفتگو که زیر هر پیام دریافتی چاپ می‌شود */
function msg_reply_box(array $m, ?array $reply): void
{
    $closed = (int)($m['conversation_closed'] ?? 0) === 1;
    ?>
    <div class="mt-3 pt-3 border-t border-zinc-100 dark:border-zinc-700">
    <?php if ($reply): ?>
        <p class="text-[10px] text-green-600 dark:text-green-400 mb-1">پاسخ شما (<?= e(gregorianToJalali(date('Y-m-d', strtotime($reply['created_at'])))) ?>):</p>
        <p class="text-xs text-zinc-700 dark:text-zinc-300 leading-6 bg-zinc-50 dark:bg-zinc-900/50 rounded-xl px-3 py-2"><?= nl2br(e($reply['body'])) ?></p>
    <?php endif; ?>

    <?php if ($closed): ?>
        <p class="text-[11px] text-zinc-400 mt-2">🔒 گفتگو پایان یافته است.</p>
    <?php else: ?>
        <?php if (!$reply): ?>
        <form method="POST" class="space-y-2">
            <input type="hidden" name="msg_action" value="reply">
            <input type="hidden" name="message_id" value="<?= (int)$m['id'] ?>">
            <textarea name="reply_body" rows="3" maxlength="2000" required dir="auto" placeholder="پاسخ شما (فقط یک‌بار قابل ارسال است)..."
                class="w-full bg-zinc-50 dark:bg-zinc-900 border border-zinc-200 dark:border-zinc-700 rounded-xl px-3 py-2 text-xs text-zinc-900 dark:text-white outline-none"></textarea>
            <button type="submit" onclick="return confirm('فقط یک‌بار می‌توانید پاسخ دهید. ارسال شود؟')"
                class="bg-blue-500 text-white rounded-xl px-4 py-2 text-xs font-medium">ارسال پاسخ</button>
        </form>
        <?php else: ?>
        <p class="text-[10px] text-zinc-400 mt-2">پاسخ ارسال شد؛ پاسخ دوباره ممکن نیست.</p>
        <?php endif; ?>
        <form method="POST" class="mt-2" onsubmit="return confirm('گفتگو پایان یابد؟')">
            <input type="hidden" name="msg_action" value="close">
            <input type="hidden" name="message_id" value="<?= (int)$m['id'] ?>">
            <button type="submit" class="text-[11px] text-red-500 border border-red-200 dark:border-red-900 rounded-lg px-3 py-1.5">پایان گفتگو</button>
        </form>
    <?php endif; ?>
    </div>
    <?php
}
