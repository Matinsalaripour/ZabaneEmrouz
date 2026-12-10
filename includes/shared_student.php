<?php
declare(strict_types=1);

function is_shared_student_user(): bool {
    return !empty($_SESSION['user']['shared_student']);
}

function shared_student_credentials_config(): array {
    $username = getenv('SHARED_STUDENT_USERNAME');
    $password = getenv('SHARED_STUDENT_PASSWORD');
    $passwordHash = getenv('SHARED_STUDENT_PASSWORD_HASH');
    if ($username !== false || $password !== false || $passwordHash !== false) {
        return [
            'username' => $username === false ? '' : $username,
            'password' => $password === false ? null : $password,
            'password_hash' => $passwordHash === false ? null : $passwordHash,
        ];
    }

    $localConfig = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'shared_student_credentials.php';
    if (!is_file($localConfig)) return [];
    $config = require $localConfig;
    if (!is_array($config)) throw new RuntimeException('Shared student credentials config must return an array.');
    return $config;
}

function shared_student_username(): ?string {
    $config = shared_student_credentials_config();
    return isset($config['username']) && is_string($config['username']) && $config['username'] !== ''
        ? $config['username'] : null;
}

function shared_student_credentials_valid(string $username, string $password): bool {
    $config = shared_student_credentials_config();
    if (!isset($config['username']) || !is_string($config['username'])
        || !hash_equals($config['username'], $username)) return false;
    if (isset($config['password']) && is_string($config['password'])) {
        return hash_equals($config['password'], $password);
    }
    return isset($config['password_hash']) && is_string($config['password_hash'])
        && password_verify($password, $config['password_hash']);
}

function shared_student_is_school_book(PDO $pdo, int $bookId): bool {
    $schoolPattern = '%مدرسه%';
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM leitner_books b JOIN leitner_groups g ON g.id = b.group_id
                           WHERE b.id = ? AND LOWER(g.name) LIKE ?");
    $stmt->execute([$bookId, $schoolPattern]);
    return (int)$stmt->fetchColumn() > 0;
}

function shared_student_is_school_podcast_category(PDO $pdo, int $categoryId): bool {
    $schoolPattern = '%مدرسه%';
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM podcast_categories
                           WHERE id = ? AND (LOWER(name) LIKE ? OR LOWER(COALESCE(group_name, '')) LIKE ?)");
    $stmt->execute([$categoryId, $schoolPattern, $schoolPattern]);
    return (int)$stmt->fetchColumn() > 0;
}

function shared_student_enforce_route_access(): void {
    if (!is_shared_student_user()) return;

    $scriptPath = str_replace('\\', '/', (string)parse_url($_SERVER['SCRIPT_NAME'] ?? '', PHP_URL_PATH));
    $route = basename(dirname($scriptPath)) . '/' . basename($scriptPath);
    $allowedRoutes = [
        'parent/dashboard.php',
        'parent/about.php',
        'parent/leitner.php',
        'parent/quiz.php',
        'parent/podcast.php',
        'parent/podcast_play.php',
        'podcast/media.php',
    ];
    if (in_array($route, $allowedRoutes, true)) return;

    $_SESSION['shared_student_locked_notice'] = true;
    header('Location: ' . BASE_URL . '/parent/dashboard.php');
    exit;
}

function shared_student_should_skip_last_seen(): bool {
    return is_shared_student_user();
}
