<?php
session_start();
header('Content-Type: application/json');
const DEBUG = true; // set to false before you submit

// Win-count milestones that earn a reward
const REWARDS = [1 => 'First Win', 5 => 'Five Wins', 10 => 'Ten Wins'];

function out($status, $data = null) {
    http_response_code($status);
    echo json_encode(['ok' => true, 'data' => $data]);
    exit;
}
function fail($status, $code, $msg) {
    http_response_code($status);
    echo json_encode(['ok' => false, 'error' => ['code' => $code, 'message' => $msg]]);
    exit;
}

// ---------- database helpers (every query is a prepared statement) ----------
function q($conn, $sql, $types = '', ...$p) {
    $s = $conn->prepare($sql);
    if ($types) $s->bind_param($types, ...$p);
    $s->execute();
    return $s;
}
function row($conn, ...$a)  { return q($conn, ...$a)->get_result()->fetch_assoc(); }
function rows($conn, ...$a) { return q($conn, ...$a)->get_result()->fetch_all(MYSQLI_ASSOC); }

// ---------- puzzle logic ----------
function slide(&$b, $size, $i) {
    $e = array_search(0, $b, true);
    if ($i < 0 || $i >= count($b) || $i === $e) return false;
    $sameRow = intdiv($i, $size) === intdiv($e, $size);
    if (!$sameRow && $i % $size !== $e % $size) return false;
    $step = $sameRow ? ($i > $e ? 1 : -1) : ($i > $e ? $size : -$size);
    for ($k = $e; $k !== $i; $k += $step) $b[$k] = $b[$k + $step];
    $b[$i] = 0;
    return true;
}
function solved($b) { return $b === array_merge(range(1, count($b) - 1), [0]); }
function shuffled($size) {
    $n = $size * $size;
    do {
        $b = array_merge(range(1, $n - 1), [0]);
        for ($i = 0; $i < $n * 50; $i++) slide($b, $size, random_int(0, $n - 1));
    } while (solved($b));
    return $b;
}

// ---------- session and response helpers ----------
function needLogin() {
    if (empty($_SESSION['pid'])) fail(401, 'login_required', 'Please log in.');
    return (int)$_SESSION['pid'];
}
function signIn($pid) {
    session_regenerate_id(true);
    $_SESSION['pid'] = $pid;
}
function view($g) {
    $end = $g['finished_at'] ?? time();
    return [
        'game_id' => $g['id'], 'size' => (int)$g['size'], 'version' => $g['size'] . 'x' . $g['size'],
        'board' => json_decode($g['board']), 'moves' => (int)$g['moves'],
        'status' => $g['status'], 'elapsed' => (int)$end - (int)$g['started_at'],
    ];
}
function profile($conn, $pid) {
    $p = row($conn, "SELECT username, email, xp, games_played, games_won FROM players WHERE id = ?", 'i', $pid);
    $p['level'] = 1 + intdiv((int)$p['xp'], 100);
    $p['rewards'] = rows($conn, "SELECT reward AS name FROM player_rewards WHERE player_id = ? ORDER BY earned_at", 'i', $pid);
    return $p;
}

try {
    require 'db.php';

    $action = $_GET['action'] ?? '';
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    if (!in_array($action, ['me', 'state']) && $_SERVER['REQUEST_METHOD'] !== 'POST') fail(405, 'method', 'Use POST.');

    switch ($action) {

    case 'register':
        $u = (string)($in['username'] ?? '');
        $mail = (string)($in['email'] ?? '');
        $pw = (string)($in['password'] ?? '');
        if (!preg_match('/^[A-Za-z0-9_]{3,30}$/', $u)) fail(400, 'invalid_username', 'Username: 3-30 letters, numbers or underscores.');
        if (!filter_var($mail, FILTER_VALIDATE_EMAIL)) fail(400, 'invalid_email', 'Enter a valid email.');
        if (strlen($pw) < 8) fail(400, 'weak_password', 'Password must be at least 8 characters.');

        q($conn, "INSERT INTO players (username, email, password_hash) VALUES (?, ?, ?)",
          'sss', $u, $mail, password_hash($pw, PASSWORD_DEFAULT)); // duplicate -> caught below as 409
        $pid = (int)$conn->insert_id;
        signIn($pid);
        out(201, profile($conn, $pid));

    case 'login':
        $u = row($conn, "SELECT id, password_hash FROM players WHERE username = ?", 's', (string)($in['username'] ?? ''));
        if (!$u || !password_verify((string)($in['password'] ?? ''), $u['password_hash'])) {
            fail(401, 'bad_login', 'Wrong username or password.');
        }
        $pid = (int)$u['id'];
        signIn($pid);
        q($conn, "UPDATE players SET last_login = NOW() WHERE id = ?", 'i', $pid);
        out(200, profile($conn, $pid));

    case 'logout':
        session_destroy();
        out(200);

    case 'me':
        out(200, empty($_SESSION['pid']) ? null : profile($conn, (int)$_SESSION['pid']));

    case 'new':
        $pid = needLogin();
        $size = $in['size'] ?? null;
        if (!in_array($size, [3, 4, 6, 8, 10], true)) fail(400, 'invalid_size', 'Size must be 3, 4, 6, 8 or 10.');

        $id = bin2hex(random_bytes(16));
        $board = json_encode(shuffled($size));

        $conn->begin_transaction();
        q($conn, "UPDATE games SET status = 'abandoned' WHERE player_id = ? AND status = 'playing'", 'i', $pid);
        q($conn, "INSERT INTO games (id, player_id, size, initial_board, board, started_at) VALUES (?, ?, ?, ?, ?, ?)",
          'siissi', $id, $pid, $size, $board, $board, time());
        q($conn, "UPDATE players SET games_played = games_played + 1 WHERE id = ?", 'i', $pid);
        $conn->commit();

        out(201, view(row($conn, "SELECT * FROM games WHERE id = ?", 's', $id)));

    case 'move':
        $pid = needLogin();
        $id = $in['game_id'] ?? null;
        $index = $in['index'] ?? null;
        if (!is_string($id) || !is_int($index)) fail(400, 'invalid_request', 'game_id and index are required.');

        // Everything below is one transaction. A fail() before commit exits
        // without committing, so MySQL/MariaDB rolls it back automatically.
        $conn->begin_transaction();
        $g = row($conn, "SELECT * FROM games WHERE id = ? AND player_id = ? FOR UPDATE", 'si', $id, $pid);
        if (!$g) fail(404, 'not_found', 'Game not found.');
        if ($g['status'] !== 'playing') fail(409, 'game_over', 'Game is not in progress.');

        $board = json_decode($g['board']);
        if (!slide($board, (int)$g['size'], $index)) fail(422, 'illegal_move', 'That tile cannot move.');

        $n = (int)$g['moves'] + 1;
        $now = time();
        $won = solved($board);
        $status = $won ? 'won' : 'playing';
        $end = $won ? $now : null;
        $dur = $won ? $now - (int)$g['started_at'] : null;

        q($conn, "INSERT INTO moves (game_id, move_number, tile_index, moved_at) VALUES (?, ?, ?, ?)",
          'siii', $id, $n, $index, $now);
        q($conn, "UPDATE games SET board = ?, moves = ?, status = ?, finished_at = ?, duration = ? WHERE id = ?",
          'sisiis', json_encode($board), $n, $status, $end, $dur, $id);

        if ($won) {
            $xp = (int)$g['size'] * (int)$g['size']; // bigger board = more XP
            q($conn, "UPDATE players SET games_won = games_won + 1, xp = xp + ? WHERE id = ?", 'ii', $xp, $pid);
            $wins = (int)row($conn, "SELECT games_won FROM players WHERE id = ?", 'i', $pid)['games_won'];
            if (isset(REWARDS[$wins])) {
                q($conn, "INSERT INTO player_rewards (player_id, reward) VALUES (?, ?)", 'is', $pid, REWARDS[$wins]);
            }
        }
        $conn->commit();

        out(200, view(row($conn, "SELECT * FROM games WHERE id = ?", 's', $id)));

    case 'state':
        $pid = needLogin();
        $g = row($conn, "SELECT * FROM games WHERE id = ? AND player_id = ?", 'si', (string)($_GET['game_id'] ?? ''), $pid);
        if (!$g) fail(404, 'not_found', 'Game not found.');
        out(200, view($g));

    default:
        fail(404, 'unknown_action', 'Unknown action.');
    }

} catch (Throwable $e) {
    if ($e instanceof mysqli_sql_exception && $e->getCode() === 1062) {
        fail(409, 'taken', 'Username or email already in use.');
    }
    error_log($e->getMessage());
    fail(500, 'server_error', DEBUG ? $e->getMessage() : 'Something went wrong on the server.');
}