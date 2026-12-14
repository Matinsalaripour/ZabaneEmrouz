<?php

function educational_features_ready(PDO $pdo): bool
{
    try {
        $count = (int)$pdo->query(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME IN ('virtual_class_links','educational_video_categories','educational_videos')"
        )->fetchColumn();
        return $count === 3;
    } catch (Throwable $e) {
        return false;
    }
}

function aparat_embed_url(string $url): ?string
{
    $url = trim($url);
    if ($url === '') return null;
    $parts = parse_url($url);
    if (!isset($parts['host']) || !preg_match('/(^|\.)aparat\.(com|ir)$/i', $parts['host'])) return null;

    if (preg_match('#/video/video/embed/videohash/([^/?#]+)#i', $url, $m)) {
        $hash = rawurlencode($m[1]);
        return 'https://www.aparat.com/video/video/embed/videohash/' . $hash . '/vt/frame';
    }
    if (preg_match('#(?:https?:)?//(?:www\.)?aparat\.(?:com|ir)/v/([A-Za-z0-9_-]+)#i', $url, $m)) {
        return 'https://www.aparat.com/video/video/embed/videohash/' . rawurlencode($m[1]) . '/vt/frame';
    }
    return null;
}
