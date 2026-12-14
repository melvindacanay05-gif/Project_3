<?php
session_start();
header('Content-Type: application/json');
const DEBUG = false; // true = show raw db errors, only for local testing

// wins needed for each reward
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

// ---------- db helpers (every query is a prepared statement) ----------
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
// shuffle with legal slides only so it's always solvable. higher level = more slides
function shuffled($size, $level) {
    $n = $size * $size;
    $target = intdiv($n * $level, 2);          // 4x4: lvl 1 = 8 slides, lvl 4 = 32
    do {
        $b = array_merge(range(1, $n - 1), [0]);
        $done = 0;
        while ($done < $target) {
            if (slide($b, $size, random_int(0, $n - 1))) $done++;
        }
    } while (solved($b));
    return $b;
}

// ---------- assistance: hints and previews ----------
// harder level = more help since those boards are more shuffled
// hints: 1, 2, 3, 3. previews: 1, 1, 2, 2
function allowance($level) {
    return ['hints' => min($level, 3), 'previews' => $level <= 2 ? 1 : 2];
}
// how far every tile is from home added up (0 = solved)
function manhattan($b, $size) {
    $d = 0;
    foreach ($b as $i => $t) {
        if (!$t) continue;
        $g = $t - 1;
        $d += abs(intdiv($i, $size) - intdiv($g, $size)) + abs($i % $size - $g % $size);
    }
    return $d;
}
// try every legal move, pick the one that gets closest to solved
// fast on any size, but just a suggestion, not the shortest solution
function bestMove($b, $size) {
    $best = null; $bestD = PHP_INT_MAX;
    for ($i = 0; $i < count($b); $i++) {
        $c = $b;
        if (!slide($c, $size, $i)) continue;
        $d = manhattan($c, $size);
        if ($d < $bestD) { $bestD = $d; $best = $i; }
    }
    return $best;
}

// ---------- adaptive difficulty ----------
// next level = 1 + fast wins in your last 3 wins at this size
// only reads 'won' games, so abandoned ones don't count
function parSeconds($size) { return $size * $size * 3; }   // par: 3x3 27s, 4x4 48s, 6x6 108s
function skill($conn, $pid, $size) {
    $par = parSeconds($size);
    $runs = rows($conn,
        "SELECT difficulty, moves, duration FROM games
         WHERE player_id = ? AND size = ? AND status = 'won'
         ORDER BY finished_at DESC LIMIT 3", 'ii', $pid, $size);
    $fast = 0;
    foreach ($runs as &$r) {
        $r = ['difficulty' => (int)$r['difficulty'], 'moves' => (int)$r['moves'],
              'duration' => (int)$r['duration'], 'fast' => (int)$r['duration'] <= $par];
        if ($r['fast']) $fast++;
    }
    unset($r);
    return ['size' => $size, 'par' => $par, 'runs' => $runs, 'next_level' => 1 + $fast];
}

// ---------- session + response helpers ----------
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
        'difficulty' => (int)$g['difficulty'],
        'hints_left' => allowance((int)$g['difficulty'])['hints'] - (int)$g['hints_used'],
        'previews_left' => allowance((int)$g['difficulty'])['previews'] - (int)$g['previews_used'],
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
    if (!in_array($action, ['me', 'state', 'skill', 'stats', 'leaderboard']) && $_SERVER['REQUEST_METHOD'] !== 'POST') fail(405, 'method', 'Use POST.');

    switch ($action) {

    case 'register':
        $u = (string)($in['username'] ?? '');
        $mail = (string)($in['email'] ?? '');
        $pw = (string)($in['password'] ?? '');
        if (!preg_match('/^[A-Za-z0-9_]{3,30}$/', $u)) fail(400, 'invalid_username', 'Username: 3-30 letters, numbers or underscores.');
        if (!filter_var($mail, FILTER_VALIDATE_EMAIL)) fail(400, 'invalid_email', 'Enter a valid email.');
        if (strlen($pw) < 8) fail(400, 'weak_password', 'Password must be at least 8 characters.');

        q($conn, "INSERT INTO players (username, email, password_hash) VALUES (?, ?, ?)",
          'sss', $u, $mail, password_hash($pw, PASSWORD_DEFAULT)); // dupes get caught below as 409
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

        $conn->begin_transaction();
        // abandon the old game first. skill() ignores abandoned ones
        q($conn, "UPDATE games SET status = 'abandoned' WHERE player_id = ? AND status = 'playing'", 'i', $pid);
        $level = skill($conn, $pid, $size)['next_level'];
        $board = json_encode(shuffled($size, $level));
        q($conn, "INSERT INTO games (id, player_id, size, difficulty, initial_board, board, started_at) VALUES (?, ?, ?, ?, ?, ?, ?)",
          'siiissi', $id, $pid, $size, $level, $board, $board, time());
        q($conn, "UPDATE players SET games_played = games_played + 1 WHERE id = ?", 'i', $pid);
        $conn->commit();

        out(201, view(row($conn, "SELECT * FROM games WHERE id = ?", 's', $id)));

    case 'move':
        $pid = needLogin();
        $id = $in['game_id'] ?? null;
        $index = $in['index'] ?? null;
        if (!is_string($id) || !is_int($index)) fail(400, 'invalid_request', 'game_id and index are required.');

        // all one transaction. if fail() runs before commit, mysql rolls it back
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
            $xp = (int)$g['size'] * (int)$g['size']; // bigger board = more xp
            q($conn, "UPDATE players SET games_won = games_won + 1, xp = xp + ? WHERE id = ?", 'ii', $xp, $pid);
            $wins = (int)row($conn, "SELECT games_won FROM players WHERE id = ?", 'i', $pid)['games_won'];
            if (isset(REWARDS[$wins])) {
                q($conn, "INSERT INTO player_rewards (player_id, reward) VALUES (?, ?)", 'is', $pid, REWARDS[$wins]);
            }
        }
        $conn->commit();

        out(200, view(row($conn, "SELECT * FROM games WHERE id = ?", 's', $id)));

    case 'hint':
    case 'preview':
        // use up a hint or preview. row is locked so double clicks can't overspend
        $pid = needLogin();
        $id = $in['game_id'] ?? null;
        if (!is_string($id)) fail(400, 'invalid_request', 'game_id is required.');

        $conn->begin_transaction();
        $g = row($conn, "SELECT * FROM games WHERE id = ? AND player_id = ? FOR UPDATE", 'si', $id, $pid);
        if (!$g) fail(404, 'not_found', 'Game not found.');
        if ($g['status'] !== 'playing') fail(409, 'game_over', 'Game is not in progress.');

        $col  = $action === 'hint' ? 'hints_used' : 'previews_used';
        $kind = $action === 'hint' ? 'hints' : 'previews';
        if ((int)$g[$col] >= allowance((int)$g['difficulty'])[$kind]) {
            fail(409, 'none_left', 'No ' . $kind . ' left for this puzzle.');
        }
        q($conn, "UPDATE games SET $col = $col + 1 WHERE id = ?", 's', $id);   // $col is always one of the two names above
        $conn->commit();

        $data = view(row($conn, "SELECT * FROM games WHERE id = ?", 's', $id));
        if ($action === 'hint') $data['hint_index'] = bestMove(json_decode($g['board']), (int)$g['size']);
        out(200, $data);

    case 'reset':
        // back to this game's starting board. timer keeps going + used hints stay used
        $pid = needLogin();
        $id = $in['game_id'] ?? null;
        if (!is_string($id)) fail(400, 'invalid_request', 'game_id is required.');

        $conn->begin_transaction();
        $g = row($conn, "SELECT * FROM games WHERE id = ? AND player_id = ? FOR UPDATE", 'si', $id, $pid);
        if (!$g) fail(404, 'not_found', 'Game not found.');
        if ($g['status'] !== 'playing') fail(409, 'game_over', 'Game is not in progress.');
        q($conn, "DELETE FROM moves WHERE game_id = ?", 's', $id);   // so move numbers can start at 1 again
        q($conn, "UPDATE games SET board = initial_board, moves = 0 WHERE id = ?", 's', $id);
        $conn->commit();
        out(200, view(row($conn, "SELECT * FROM games WHERE id = ?", 's', $id)));

    case 'leaderboard':
        // top 10 fastest wins for one board size, everyone included
        $size = (int)($_GET['size'] ?? 0);
        if (!in_array($size, [3, 4, 6, 8, 10], true)) fail(400, 'invalid_size', 'Size must be 3, 4, 6, 8 or 10.');
        out(200, rows($conn,
            "SELECT p.username, g.difficulty, g.moves, g.duration, g.finished_at
             FROM games g JOIN players p ON p.id = g.player_id
             WHERE g.size = ? AND g.status = 'won'
             ORDER BY g.duration, g.moves LIMIT 10", 'i', $size));

    case 'stats':
        // read only: totals per board size + your last 10 wins (difficulty history)
        $pid = needLogin();
        $bySize = rows($conn,
            "SELECT size,
                    COUNT(*) AS played,
                    SUM(status = 'won') AS won,
                    SUM(status = 'abandoned') AS abandoned,
                    ROUND(AVG(CASE WHEN status = 'won' THEN moves END)) AS avg_moves,
                    ROUND(AVG(CASE WHEN status = 'won' THEN duration END)) AS avg_time,
                    MIN(CASE WHEN status = 'won' THEN duration END) AS best_time
             FROM games WHERE player_id = ?
             GROUP BY size ORDER BY size", 'i', $pid);
        $history = rows($conn,
            "SELECT size, difficulty, moves, duration, hints_used, finished_at
             FROM games WHERE player_id = ? AND status = 'won'
             ORDER BY finished_at DESC LIMIT 10", 'i', $pid);
        out(200, ['by_size' => $bySize, 'history' => $history]);

    case 'skill':
        // read only: last 3 wins + the level the next game will get
        $pid = needLogin();
        $size = (int)($_GET['size'] ?? 0);
        if (!in_array($size, [3, 4, 6, 8, 10], true)) fail(400, 'invalid_size', 'Size must be 3, 4, 6, 8 or 10.');
        out(200, skill($conn, $pid, $size));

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