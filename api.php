<?php
/**
 * API новогоднего календаря: пожелания коллег и рейтинг.
 * Единственный файл, зависимостей нет, база — SQLite через PDO.
 *
 * База по умолчанию лежит ВНЕ веб-корня: ../_data/wishes.sqlite
 * Путь можно переопределить переменной окружения WISHES_DB.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

const CARDS        = ['classic', 'corp', 'garland', 'snow', 'warm'];
const MAX_TEXT     = 300;   // символов в пожелании
const MAX_NAME     = 40;    // символов в имени и фамилии
const MAX_DAYS     = 31;    // столько дней в календаре
const FEED_LIMIT   = 100;   // сколько пожеланий отдавать в ленту
const RATE_WISHES  = 3;     // пожеланий с одного IP
const RATE_WINDOW  = 3600;  // за столько секунд
const HIDE_AFTER   = 5;     // жалоб до автоматической скрытой публикации
const ADMIN_TOKEN_DEFAULT = 'CHANGE_ME_PLEASE'; // заглушка: с ней скрытие отключено
const API_VERSION  = 3;     // 3 = квиз учитывается в рейтинге

function json_out(array $data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function fail(string $message, int $code = 400): void
{
    json_out(['ok' => false, 'error' => $message], $code);
}

function u_len(string $s): int
{
    if (function_exists('mb_strlen')) {
        return (int) mb_strlen($s, 'UTF-8');
    }
    return (int) preg_match_all('/./us', $s);
}

function u_cut(string $s, int $max): string
{
    if (function_exists('mb_substr')) {
        return mb_substr($s, 0, $max, 'UTF-8');
    }
    $chars = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY);
    return is_array($chars) ? implode('', array_slice($chars, 0, $max)) : substr($s, 0, $max);
}

function u_lower(string $s): string
{
    if (function_exists('mb_strtolower')) {
        return mb_strtolower($s, 'UTF-8');
    }
    static $map = null;
    if ($map === null) {
        $upper = preg_split('//u', 'АБВГДЕЁЖЗИЙКЛМНОПРСТУФХЦЧШЩЪЫЬЭЮЯ', -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $lower = preg_split('//u', 'абвгдеёжзийклмнопрстуфхцчшщъыьэюя', -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $map = $upper && $lower ? array_combine($upper, $lower) : [];
    }
    return strtr(strtolower($s), $map);
}

function clean(string $value, int $max): string
{
    $value = strip_tags($value);
    $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '';
    $value = preg_replace('/\s+/u', ' ', $value) ?? '';
    return u_cut(trim($value), $max);
}

/**
 * Ключ скрытия пожеланий. Берётся из переменной WISHES_TOKEN
 * или из файла token.txt рядом с базой, чтобы не хранить секрет в репозитории.
 */
function admin_token(string $dbPath): string
{
    $env = getenv('WISHES_TOKEN');
    if (is_string($env) && trim($env) !== '') {
        return trim($env);
    }
    $file = dirname($dbPath) . '/token.txt';
    if (is_readable($file)) {
        $value = trim((string) file_get_contents($file));
        if ($value !== '') {
            return $value;
        }
    }
    return ADMIN_TOKEN_DEFAULT;
}

function device_ok(string $device): bool
{
    return (bool) preg_match('/^[a-zA-Z0-9_-]{8,64}$/', $device);
}

$dbPath = getenv('WISHES_DB');
if (!is_string($dbPath) || $dbPath === '') {
    $dbPath = dirname(__DIR__) . '/_data/wishes.sqlite';
}

$raw  = file_get_contents('php://input') ?: '';
$body = json_decode($raw, true);
if (!is_array($body)) {
    $body = [];
}

$action = isset($_GET['action']) ? (string) $_GET['action'] : 'wishes';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$ip     = $_SERVER['REMOTE_ADDR'] ?? '';
$now    = time();

try {
    $dir = dirname($dbPath);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        fail('Нет папки для базы данных', 500);
    }
    $pdo = new PDO('sqlite:' . $dbPath, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA busy_timeout = 4000');
    $pdo->exec("CREATE TABLE IF NOT EXISTS wishes (
        id       INTEGER PRIMARY KEY AUTOINCREMENT,
        name     TEXT NOT NULL,
        surname  TEXT NOT NULL DEFAULT '',
        text     TEXT NOT NULL,
        card     TEXT NOT NULL DEFAULT 'classic',
        device   TEXT NOT NULL DEFAULT '',
        ip       TEXT NOT NULL DEFAULT '',
        created  INTEGER NOT NULL,
        hidden   INTEGER NOT NULL DEFAULT 0,
        reports  INTEGER NOT NULL DEFAULT 0
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS progress (
        device   TEXT PRIMARY KEY,
        name     TEXT NOT NULL DEFAULT '',
        surname  TEXT NOT NULL DEFAULT '',
        opened   INTEGER NOT NULL DEFAULT 0,
        deeds    INTEGER NOT NULL DEFAULT 0,
        quiz     INTEGER NOT NULL DEFAULT 0,
        updated  INTEGER NOT NULL
    )");
    // миграция: в базах, созданных до появления квиза, этой колонки нет
    $hasQuiz = false;
    foreach ($pdo->query('PRAGMA table_info(progress)')->fetchAll() as $col) {
        if (($col['name'] ?? '') === 'quiz') {
            $hasQuiz = true;
            break;
        }
    }
    if (!$hasQuiz) {
        $pdo->exec('ALTER TABLE progress ADD COLUMN quiz INTEGER NOT NULL DEFAULT 0');
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS reports (
        wish_id  INTEGER NOT NULL,
        device   TEXT NOT NULL,
        created  INTEGER NOT NULL,
        UNIQUE(wish_id, device)
    )");
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_wishes_ip ON wishes(ip, created)');
} catch (Throwable $e) {
    fail('База данных недоступна', 500);
}

switch ($action) {
    case 'ping':
        json_out([
            'ok'      => true,
            'version' => API_VERSION,
            'features'=> ['wishes', 'progress', 'quiz', 'leaders', 'report', 'hide'],
            'cards'   => CARDS,
            'time'    => $now,
        ]);

    case 'wishes':
        $limit = FEED_LIMIT;
        $rows  = $pdo->query(
            "SELECT id, name, surname, text, card, created
             FROM wishes WHERE hidden = 0 ORDER BY id DESC LIMIT $limit"
        )->fetchAll();
        json_out(['ok' => true, 'wishes' => $rows]);

    case 'wish':
        if ($method !== 'POST') {
            fail('Только POST', 405);
        }
        if (clean((string) ($body['hp'] ?? ''), 8) !== '') {
            fail('Отклонено', 400); // ловушка для ботов: поле должно быть пустым
        }

        $name    = clean((string) ($body['name'] ?? ''), MAX_NAME);
        $surname = clean((string) ($body['surname'] ?? ''), MAX_NAME);
        $text    = clean((string) ($body['text'] ?? ''), MAX_TEXT);
        $card    = (string) ($body['card'] ?? 'classic');
        $device  = (string) ($body['device'] ?? '');

        if (!in_array($card, CARDS, true)) {
            $card = 'classic';
        }
        if (u_len($name) < 2) {
            fail('Укажите имя');
        }
        if (u_len($surname) < 2) {
            fail('Укажите фамилию');
        }
        if (u_len($text) < 3) {
            fail('Пожелание слишком короткое');
        }
        if (!device_ok($device)) {
            fail('Некорректный идентификатор устройства');
        }

        $stmt = $pdo->prepare('SELECT COUNT(*) FROM wishes WHERE ip = ? AND created > ?');
        $stmt->execute([$ip, $now - RATE_WINDOW]);
        if ((int) $stmt->fetchColumn() >= RATE_WISHES) {
            fail('Слишком много пожеланий с этого адреса. Попробуйте через час.', 429);
        }

        $ins = $pdo->prepare(
            'INSERT INTO wishes (name, surname, text, card, device, ip, created)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $ins->execute([$name, $surname, $text, $card, $device, $ip, $now]);
        $id = (int) $pdo->lastInsertId();

        json_out(['ok' => true, 'wish' => [
            'id' => $id, 'name' => $name, 'surname' => $surname,
            'text' => $text, 'card' => $card, 'created' => $now,
        ]], 201);

    case 'progress':
        if ($method !== 'POST') {
            fail('Только POST', 405);
        }
        $name    = clean((string) ($body['name'] ?? ''), MAX_NAME);
        $surname = clean((string) ($body['surname'] ?? ''), MAX_NAME);
        $device  = (string) ($body['device'] ?? '');
        $opened  = max(0, min(MAX_DAYS, (int) ($body['opened'] ?? 0)));
        $deeds   = max(0, min(MAX_DAYS, (int) ($body['deeds'] ?? 0)));
        $quiz    = max(0, min(MAX_DAYS, (int) ($body['quiz'] ?? 0)));

        if (!device_ok($device)) {
            fail('Некорректный идентификатор устройства');
        }
        if (u_len($name) < 2) {
            fail('Укажите имя');
        }

        $pdo->prepare(
            'INSERT INTO progress (device, name, surname, opened, deeds, quiz, updated)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT(device) DO UPDATE SET
                name = excluded.name,
                surname = excluded.surname,
                opened = MAX(opened, excluded.opened),
                deeds  = MAX(deeds,  excluded.deeds),
                quiz   = MAX(quiz,   excluded.quiz),
                updated = excluded.updated'
        )->execute([$device, $name, $surname, $opened, $deeds, $quiz, $now]);

        json_out(['ok' => true]);

    case 'leaders':
        $progressRows = $pdo->query(
            "SELECT name, surname, opened, deeds, quiz FROM progress WHERE TRIM(name) <> ''"
        )->fetchAll();
        $wishRows = $pdo->query("SELECT name, surname FROM wishes WHERE hidden = 0")->fetchAll();

        $agg = [];
        foreach ($progressRows as $r) {
            $key = u_lower(trim((string) $r['name'])) . '|' . u_lower(trim((string) $r['surname']));
            if (!isset($agg[$key])) {
                $agg[$key] = [
                    'name' => $r['name'], 'surname' => $r['surname'],
                    'opened' => 0, 'deeds' => 0, 'quiz' => 0, 'wishes' => 0,
                ];
            }
            // MAX, а не сумма: одни и те же шарики с телефона и с ноутбука
            // не должны считаться дважды
            $agg[$key]['opened'] = max($agg[$key]['opened'], (int) $r['opened']);
            $agg[$key]['deeds']  = max($agg[$key]['deeds'],  (int) $r['deeds']);
            $agg[$key]['quiz']   = max($agg[$key]['quiz'],   (int) $r['quiz']);
        }
        foreach ($wishRows as $w) {
            $key = u_lower(trim((string) $w['name'])) . '|' . u_lower(trim((string) $w['surname']));
            if (isset($agg[$key])) {
                $agg[$key]['wishes']++;
            }
        }

        $out = [];
        foreach ($agg as $row) {
            $row['opened'] = min(MAX_DAYS, $row['opened']);
            $row['deeds']  = min(MAX_DAYS, $row['deeds']);
            $row['quiz']   = min(MAX_DAYS, $row['quiz']);
            $row['score']  = $row['opened'] + $row['deeds'] + $row['quiz'] + $row['wishes'];
            $out[] = $row;
        }

        usort($out, static function (array $a, array $b): int {
            if ($b['score'] !== $a['score']) {
                return $b['score'] <=> $a['score'];
            }
            if ($b['opened'] !== $a['opened']) {
                return $b['opened'] <=> $a['opened'];
            }
            return strcmp($a['name'], $b['name']);
        });
        $out = array_slice($out, 0, 20);

        $device = isset($_GET['device']) ? (string) $_GET['device'] : '';
        if (device_ok($device)) {
            $stmt = $pdo->prepare('SELECT name, surname FROM progress WHERE device = ?');
            $stmt->execute([$device]);
            $me = $stmt->fetch();
            if ($me) {
                $myKey = u_lower(trim((string) $me['name'])) . '|' . u_lower(trim((string) $me['surname']));
                foreach ($out as $i => $row) {
                    if (u_lower(trim((string) $row['name'])) . '|' . u_lower(trim((string) $row['surname'])) === $myKey) {
                        $out[$i]['me'] = true;
                    }
                }
            }
        }

        json_out(['ok' => true, 'leaders' => $out]);

    case 'report':
        if ($method !== 'POST') {
            fail('Только POST', 405);
        }
        $wishId = (int) ($body['id'] ?? 0);
        $device = (string) ($body['device'] ?? '');
        if ($wishId < 1 || !device_ok($device)) {
            fail('Некорректный запрос');
        }
        $pdo->prepare('INSERT OR IGNORE INTO reports (wish_id, device, created) VALUES (?, ?, ?)')
            ->execute([$wishId, $device, $now]);
        $pdo->prepare('UPDATE wishes SET reports = (SELECT COUNT(*) FROM reports WHERE wish_id = ?) WHERE id = ?')
            ->execute([$wishId, $wishId]);
        $pdo->prepare('UPDATE wishes SET hidden = 1 WHERE id = ? AND reports >= ?')
            ->execute([$wishId, HIDE_AFTER]);
        json_out(['ok' => true]);

    case 'hide':
        if ($method !== 'POST') {
            fail('Только POST', 405);
        }
        $token = admin_token($dbPath);
        if ($token === ADMIN_TOKEN_DEFAULT) {
            fail('Скрытие не настроено: создайте файл token.txt', 503);
        }
        if (!hash_equals($token, (string) ($body['token'] ?? ''))) {
            fail('Неверный токен', 403);
        }
        $wishId = (int) ($body['id'] ?? 0);
        $hidden = (int) ($body['hidden'] ?? 1) === 1 ? 1 : 0;
        if ($wishId < 1) {
            fail('Некорректный id');
        }
        $pdo->prepare('UPDATE wishes SET hidden = ? WHERE id = ?')->execute([$hidden, $wishId]);
        json_out(['ok' => true, 'id' => $wishId, 'hidden' => $hidden]);

    default:
        fail('Неизвестное действие', 404);
}
