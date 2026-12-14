<?php
// =====================================================================
// includes/admin_icons.php — تنظیم آیکون‌های داشبورد مدیر و ترتیب میانبرهای اولیا
//   تنظیمات در app_settings.admin_tile_icons (JSON) ذخیره می‌شود و روی خروجی داشبوردها اعمال می‌شود.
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

const ADMIN_TILE_RE = '#<a href="([^"]+)"([^>]*)hover:border-([a-z]+)-([0-9]{3})([^>]*)>((?:(?!</a>).){0,700}?)<div class="w-12 h-12 rounded-xl bg-([a-z]+)-([0-9]{3}) flex items-center justify-center">\s*<svg.*?</svg>\s*</div>(\s*<span[^>]*>)([^<]+)</span>\s*</a>#s';

/** فهرست کاشی‌های داشبورد به‌همراه عنوان گروه پیش‌فرض هرکدام. */
function admin_icons_tiles(): array
{
    $src = (string)@file_get_contents(__DIR__ . '/../admin/dashboard.php');
    $out = [];
    preg_match_all('#<h3 class="ze-dashboard-section-label">([^<]+)</h3>#u', $src, $sectionMatches, PREG_OFFSET_CAPTURE);
    if (preg_match_all(ADMIN_TILE_RE, $src, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        $sectionIndex = 0;
        $currentSection = '';
        foreach ($matches as $tile) {
            while (isset($sectionMatches[0][$sectionIndex]) && $sectionMatches[0][$sectionIndex][1] < $tile[0][1]) {
                $currentSection = trim($sectionMatches[1][$sectionIndex][0]);
                $sectionIndex++;
            }
            $href = $tile[1][0];
            $out[$href] = [
                'href' => $href,
                'color' => $tile[7][0],
                'label' => trim($tile[10][0]),
                'section' => $currentSection,
            ];
        }
    }
    return array_values($out);
}

/** عنوان‌های گروه‌های میانبر داشبورد را به ترتیب نمایش برمی‌گرداند. */
function admin_icons_sections(): array
{
    $src = (string)@file_get_contents(__DIR__ . '/../admin/dashboard.php');
    $sections = [];
    if (preg_match_all('#<h3 class="ze-dashboard-section-label">([^<]+)</h3>#u', $src, $matches)) {
        foreach ($matches[1] as $label) {
            $label = trim($label);
            if ($label !== '' && !in_array($label, $sections, true)) $sections[] = $label;
        }
    }
    return $sections;
}

const ADMIN_PARENT_ICON_EMPTY_SLOTS = 3;
const ADMIN_PARENT_ICON_MAX_EMPTY_SLOTS = 20;

/** لینک‌های میانبر داشبورد اولیا، به ترتیب پیش‌فرض. */
function admin_parent_icon_tiles(): array
{
    return [
        'attendance.php' => 'حضور و غیاب',
        'homework.php' => 'تکالیف',
        'scores.php' => 'نمرات',
        'messages.php' => 'پیام‌ها',
        'report_card.php' => 'کارنامه',
        'statement.php' => 'شهریه',
        'about.php' => 'درباره ما',
        'podcast.php' => 'پادکست',
        'podcast_plus.php' => 'پادکست پلاس',
        'counseling.php' => 'مشاوره',
        '../fingerprint.php' => 'ورود با اثر انگشت',
        'ranking.php' => 'فعال‌ترین‌ها',
        'class_toppers.php' => 'برترین‌های کلاس',
        'quiz.php' => 'آزمون تستی',
        'leitner.php' => 'جعبه لایتنر',
        'virtual_class.php' => 'کلاس مجازی',
        'educational_videos.php' => 'ویدیوهای آموزشی',
    ];
}

/** آیکون SVG هر میانبر را از خود داشبورد اولیا می‌خواند تا پیش‌نمایش همسان بماند. */
function admin_parent_icon_preview_tiles(array $cfg = []): array
{
    $source = file_get_contents(__DIR__ . '/../parent/dashboard.php');
    if ($source === false) {
        throw new RuntimeException('خواندن آیکون‌های داشبورد اولیا ممکن نشد.');
    }

    $previewTiles = [];
    foreach (admin_parent_icon_tiles() as $href => $label) {
        $tilePattern = '#<a\s+data-parent-tile="' . preg_quote($href, '#') . '"[^>]*>(.*?)</a>#s';
        if (!preg_match($tilePattern, $source, $tileMatch)
            || !preg_match('#<div class="(?:relative )?w-12 h-12 rounded-xl [^"]*">.*?</div>#s', $tileMatch[1], $iconMatch)) {
            throw new RuntimeException('پیش‌نمایش آیکون «' . $label . '» در داشبورد اولیا پیدا نشد.');
        }
        $iconMarkup = str_replace('<div class="', '<div class="parent-icon-preview-drag-handle ', $iconMatch[0]);
        $iconMarkup = (string)preg_replace('#<\?.*?\?>#s', '', $iconMarkup);
        $iconMarkup = admin_parent_icon_render_markup($iconMarkup, $href, $cfg);
        $defaultColor = 'blue';
        if (preg_match('#\b(?:bg|from)-([a-z]+)-[0-9]+\b#', $iconMatch[0], $colorMatch)) {
            $defaultColor = $colorMatch[1];
        }
        $parentCfg = is_array($cfg['_parent_tiles'] ?? null) ? $cfg['_parent_tiles'] : [];
        $savedColor = $parentCfg[$href]['color'] ?? '';
        $color = in_array($savedColor, ADMIN_ICON_COLORS, true) ? $savedColor : $defaultColor;
        $previewTiles[$href] = ['label' => $label, 'icon' => $iconMarkup, 'color' => $color, 'default_color' => $defaultColor];
    }

    return $previewTiles;
}

/** اعمال رنگ یا تصویر/ایموجی سفارشی روی آیکون یک میانبر پنل اولیا. */
function admin_parent_icon_render_markup(string $iconMarkup, string $href, array $cfg): string
{
    $parentCfg = is_array($cfg['_parent_tiles'] ?? null) ? $cfg['_parent_tiles'] : [];
    $custom = $parentCfg[$href] ?? null;
    if (!is_array($custom)) return $iconMarkup;

    $color = in_array($custom['color'] ?? '', ADMIN_ICON_COLORS, true) ? $custom['color'] : null;
    $image = $custom['img'] ?? '';
    if (!is_string($image) || !preg_match('#^assets/uploads/tile_icons/[A-Za-z0-9._-]+$#', $image)) {
        $image = '';
    }
    $emoji = is_string($custom['emoji'] ?? null) ? trim($custom['emoji']) : '';
    if ($emoji !== '' && (preg_match_all('/./us', $emoji, $emojiCharacters) === false || count($emojiCharacters[0]) > 8)) {
        $emoji = '';
    }
    if (!$color && !$image && $emoji === '') return $iconMarkup;

    return (string)preg_replace_callback(
        '#<div class="([^"]*\bw-12 h-12 rounded-xl[^"]*)"([^>]*)>(.*?)</div>#s',
        static function ($match) use ($color, $image, $emoji): string {
            $classes = $match[1];
            $resolvedColor = $color;
            if (!$resolvedColor && preg_match('#\b(?:bg|from)-([a-z]+)-[0-9]+\b#', $classes, $colorMatch)) {
                $resolvedColor = $colorMatch[1];
            }
            $resolvedColor = $resolvedColor ?: 'blue';
            $classes = preg_replace('#\bbg-gradient-to-br\b|\b(?:from|via|to)-[a-z]+-[0-9]+\b|\bbg-[a-z]+-[0-9]+\b#', '', $classes);
            $classes = trim(preg_replace('/\s+/', ' ', $classes));
            $classes .= ' bg-' . $resolvedColor . '-500';
            $contents = $match[3];

            if ($image !== '' || $emoji !== '') {
                preg_match('#<span class="virtual-class-lock-badge".*?</span>#s', $contents, $badgeMatch);
                $badge = $badgeMatch[0] ?? '';
                $contents = $image !== ''
                    ? '<img src="../' . htmlspecialchars($image, ENT_QUOTES, 'UTF-8') . '" alt="" class="w-full h-full rounded-xl object-cover">'
                    : '<span class="text-2xl leading-none text-white">' . htmlspecialchars($emoji, ENT_QUOTES, 'UTF-8') . '</span>';
                $contents .= $badge;
            }

            return '<div class="' . htmlspecialchars($classes, ENT_QUOTES, 'UTF-8') . '"' . $match[2] . '>' . $contents . '</div>';
        },
        $iconMarkup,
        1
    );
}

/** اعمال تنظیمات آیکون‌ها روی لینک‌های داشبورد اولیا. */
function admin_parent_icons_filter(string $html, array $cfg): string
{
    foreach (admin_parent_icon_tiles() as $href => $_label) {
        $pattern = '#(<a\s+data-parent-tile="' . preg_quote($href, '#') . '"[^>]*>)(.*?)(</a>)#s';
        $html = (string)preg_replace_callback($pattern, static function ($match) use ($href, $cfg): string {
            $content = admin_parent_icon_render_markup($match[2], $href, $cfg);
            $parentCfg = is_array($cfg['_parent_tiles'] ?? null) ? $cfg['_parent_tiles'] : [];
            $custom = $parentCfg[$href] ?? [];
            $color = is_array($custom) && in_array($custom['color'] ?? '', ADMIN_ICON_COLORS, true)
                ? $custom['color']
                : null;
            if ($color) {
                $openingTag = preg_replace('#\bhover:border-[a-z]+-[0-9]+\b#', 'hover:border-' . $color . '-500', $match[1]);
            } else {
                $openingTag = $match[1];
            }
            return $openingTag . $content . $match[3];
        }, $html, 1);
    }
    return $html;
}

/** ترتیب پنل اولیا را با حفظ خانه‌های خالی و افزودن میانبرهای جدید کامل می‌کند. */
function admin_parent_icon_resolve_order(array $requested): array
{
    $known = admin_parent_icon_tiles();
    $order = [];
    $seen = [];
    $emptySlots = 0;

    foreach ($requested as $href) {
        if ($href === null) {
            if ($emptySlots < ADMIN_PARENT_ICON_MAX_EMPTY_SLOTS) {
                $order[] = null;
                $emptySlots++;
            }
            continue;
        }
        if (is_string($href) && isset($known[$href]) && !isset($seen[$href])) {
            $order[] = $href;
            $seen[$href] = true;
        }
    }

    foreach ($known as $href => $_label) {
        if (!isset($seen[$href])) {
            $order[] = $href;
        }
    }
    while ($emptySlots < ADMIN_PARENT_ICON_EMPTY_SLOTS) {
        $order[] = null;
        $emptySlots++;
    }

    return $order;
}

function admin_parent_icon_order_is_valid(array $requested): bool
{
    $known = admin_parent_icon_tiles();
    if (count($requested) < count($known) + ADMIN_PARENT_ICON_EMPTY_SLOTS
        || count($requested) > count($known) + ADMIN_PARENT_ICON_MAX_EMPTY_SLOTS) {
        return false;
    }

    $seen = [];
    $emptySlots = 0;
    foreach ($requested as $href) {
        if ($href === null) {
            $emptySlots++;
            continue;
        }
        if (!is_string($href) || !isset($known[$href]) || isset($seen[$href])) {
            return false;
        }
        $seen[$href] = true;
    }

    return count($seen) === count($known)
        && $emptySlots >= ADMIN_PARENT_ICON_EMPTY_SLOTS
        && $emptySlots <= ADMIN_PARENT_ICON_MAX_EMPTY_SLOTS;
}

/** ترتیب ذخیره‌شده را به فهرستی کامل و بدون لینک ناشناخته تبدیل می‌کند. */
function admin_icons_resolve_order(array $requested, array $known): array
{
    $valid = array_fill_keys($known, true);
    $order = [];
    foreach ($requested as $href) {
        if (is_string($href) && isset($valid[$href]) && !in_array($href, $order, true)) {
            $order[] = $href;
        }
    }
    foreach ($known as $href) {
        if (!in_array($href, $order, true)) {
            $order[] = $href;
        }
    }
    return $order;
}

function admin_icons_render_tile(array $match, array $cfg): string
{
    $href = $match[1];
    $custom = $cfg[$href] ?? null;
    if (!$custom) return $match[0];

    $color = in_array($custom['color'] ?? '', ADMIN_ICON_COLORS, true) ? $custom['color'] : $match[7];
    if (!empty($custom['img']) && preg_match('#^assets/uploads/tile_icons/[A-Za-z0-9._-]+$#', $custom['img'])) {
        $icon = '<div class="w-12 h-12 rounded-xl bg-white border border-zinc-200 flex items-center justify-center overflow-hidden"><img src="../' . htmlspecialchars($custom['img'], ENT_QUOTES) . '" alt="" class="w-full h-full object-cover"></div>';
    } elseif (!empty($custom['emoji'])) {
        $icon = '<div class="w-12 h-12 rounded-xl bg-' . $color . '-500 flex items-center justify-center text-2xl leading-none">' . htmlspecialchars($custom['emoji'], ENT_QUOTES) . '</div>';
    } else {
        return str_replace(
            ['hover:border-' . $match[3] . '-' . $match[4], 'bg-' . $match[7] . '-' . $match[8]],
            ['hover:border-' . $color . '-500', 'bg-' . $color . '-500'],
            $match[0]
        );
    }

    return '<a href="' . $href . '"' . $match[2] . 'hover:border-' . $color . '-500' . $match[5] . '>' . $match[6] . $icon . $match[9] . $match[10] . '</span></a>';
}

/** اعمال تنظیمات روی HTML داشبورد */
function admin_icons_filter(string $html, array $cfg): string
{
    if (!preg_match_all(ADMIN_TILE_RE, $html, $matches, PREG_SET_ORDER)) return $html;

    $known = array_values(array_unique(array_column($matches, 1)));
    $requestedOrder = $cfg['_order'] ?? [];
    $order = admin_icons_resolve_order(is_array($requestedOrder) ? $requestedOrder : [], $known);
    $tiles = [];
    foreach ($matches as $match) {
        $tiles[$match[1]] = admin_icons_render_tile($match, $cfg);
    }
    $orderedTiles = array_map(static fn(string $href): string => $tiles[$href], $order);
    $index = 0;
    $html = (string)preg_replace_callback(ADMIN_TILE_RE, static function ($match) use (&$index, $orderedTiles) {
        return $orderedTiles[$index++] ?? $match[0];
    }, $html);

    $sectionLabels = is_array($cfg['_sections'] ?? null) ? $cfg['_sections'] : [];
    return (string)preg_replace_callback(
        '#(<h3 class="ze-dashboard-section-label">)([^<]*)(</h3>)#u',
        static function ($match) use ($sectionLabels) {
            $default = trim($match[2]);
            $label = $sectionLabels[$default] ?? null;
            if (!is_string($label) || trim($label) === '') $label = $default;
            $escapedKey = htmlspecialchars($default, ENT_QUOTES, 'UTF-8');
            $escapedLabel = htmlspecialchars($label, ENT_QUOTES, 'UTF-8');
            return '<h3 class="ze-dashboard-section-label" data-section-key="' . $escapedKey . '"><span data-section-title>' . $escapedLabel . '</span>'
                . '<button type="button" class="ze-dashboard-section-edit" data-section-edit aria-label="ویرایش عنوان ' . $escapedLabel . '" title="ویرایش عنوان">'
                . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 5 4 4"/><path d="M4 20l4.5-1 11-11a2.8 2.8 0 0 0-4-4l-11 11L4 20Z"/></svg>'
                . '<span class="ze-dashboard-section-edit-label">ویرایش</span></button></h3>';
        },
        $html
    );
}
