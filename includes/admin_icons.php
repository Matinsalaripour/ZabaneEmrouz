<?php
// =====================================================================
// includes/admin_icons.php — ویرایش آیکون‌های کاشی‌های داشبورد مدیر
//   برای هر کاشی می‌توان «ایموجی» یا «تصویر دلخواه» و «رنگ» را تعیین کرد؛ تنظیمات در
//   app_settings.admin_tile_icons (JSON) ذخیره می‌شود و روی خروجی داشبورد اعمال می‌شود.
//   کاشی‌ها از روی خودِ فایل admin/dashboard.php شناسایی می‌شوند، پس هر کاشی جدید خودکار قابل ویرایش است.
// =====================================================================

const ADMIN_ICON_COLORS = ['blue','green','purple','orange','amber','cyan','pink','violet','rose','indigo','teal','emerald','fuchsia','red','sky','lime','yellow','slate'];
const ADMIN_ICON_EMOJIS = ['🏫','🎓','👨‍🏫','👩‍🎓','📚','📖','📝','✏️','📅','🗓️','⏰','📊','📈','🏆','🥇','⭐','💬','📣','📞','✉️','💰','💳','🧾','📋','📁','🔔','🔒','🔑','⚙️','🛠️','🎧','🎵','🎤','📷','🖼️','🌐','📍','🧠','💡','🎯','🧩','🧮','🚀','🎁','❤️','🔥','✅','⚠️','👪','🏠'];

function admin_icons_load(PDO $pdo): array
{
    try {
        $j = $pdo->query("SELECT admin_tile_icons FROM app_settings ORDER BY id DESC LIMIT 1")->fetchColumn();
        $a = $j ? json_decode($j, true) : [];
        return is_array($a) ? $a : [];
    } catch (Throwable $e) { return []; }
}

function admin_icons_save(PDO $pdo, array $cfg): void
{
    $pdo->prepare("UPDATE app_settings SET admin_tile_icons = ? ORDER BY id DESC LIMIT 1")->execute([json_encode($cfg)   /* ایموجی‌ها به‌صورت \\uXXXX ذخیره می‌شوند؛ مستقل از charset جدول */]);
    if (function_exists('clear_settings_cache')) clear_settings_cache();
}

const ADMIN_TILE_RE = '#<a href="([^"]+)"([^>]*)hover:border-([a-z]+)-500([^>]*)>((?:(?!</a>).){0,700}?)<div class="w-12 h-12 rounded-xl bg-([a-z]+)-500 flex items-center justify-center">\s*<svg.*?</svg>\s*</div>(\s*<span[^>]*>)([^<]+)</span>#s';

/** فهرست کاشی‌های داشبورد: [['href'=>, 'color'=>, 'label'=>], ...] */
function admin_icons_tiles(): array
{
    $src = (string)@file_get_contents(__DIR__ . '/../admin/dashboard.php');
    $out = [];
    if (preg_match_all(ADMIN_TILE_RE, $src, $m, PREG_SET_ORDER)) {
        foreach ($m as $t) $out[$t[1]] = ['href' => $t[1], 'color' => $t[6], 'label' => trim($t[8])];
    }
    return array_values($out);
}

/** اعمال تنظیمات روی HTML داشبورد */
function admin_icons_filter(string $html, array $cfg): string
{
    return (string)preg_replace_callback(ADMIN_TILE_RE, function ($m) use ($cfg) {
        $href = $m[1]; $c = $cfg[$href] ?? null;
        if (!$c) return $m[0];
        $color = in_array($c['color'] ?? '', ADMIN_ICON_COLORS, true) ? $c['color'] : $m[6];
        $inner = '';
        if (!empty($c['img']) && preg_match('#^assets/uploads/tile_icons/[A-Za-z0-9._-]+$#', $c['img'])) {
            $inner = '<div class="w-12 h-12 rounded-xl bg-white border border-zinc-200 flex items-center justify-center overflow-hidden"><img src="../' . htmlspecialchars($c['img'], ENT_QUOTES) . '" alt="" class="w-full h-full object-cover"></div>';
        } elseif (!empty($c['emoji'])) {
            $inner = '<div class="w-12 h-12 rounded-xl bg-' . $color . '-500 flex items-center justify-center text-2xl leading-none">' . htmlspecialchars($c['emoji'], ENT_QUOTES) . '</div>';
        } else {
            // فقط رنگ عوض شده: همان آیکون قبلی با رنگ جدید
            return str_replace(['hover:border-' . $m[3] . '-500', 'bg-' . $m[6] . '-500'], ['hover:border-' . $color . '-500', 'bg-' . $color . '-500'], $m[0]);
        }
        return '<a href="' . $href . '"' . $m[2] . 'hover:border-' . $color . '-500' . $m[4] . '>' . $m[5] . $inner . $m[7] . $m[8] . '</span>';
    }, $html);
}
