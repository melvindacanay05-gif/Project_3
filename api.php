<?php
session_start();
header('Content-Type: application/json');
const DEBUG = false; // true = show raw db errors, only for local testing

// system performance: after every request, log the action, http status and how long it took.
// runs after out()/fail() exit. if the log table is missing it's silently skipped
$t0 = microtime(true);
register_shutdown_function(function () use ($t0) {
    global $conn, $action;
    if (empty($conn)) return;
    try {
        $conn->rollback();   // never commit a half-finished transaction from a fail()
        $ms = (int)round((microtime(true) - $t0) * 1000);
        $st = (int)http_response_code();
        $a = substr((string)$action, 0, 20);
        $s = $conn->prepare("INSERT INTO api_log (action, status, ms) VALUES (?, ?, ?)");
        $s->bind_param('sii', $a, $st, $ms);
        $s->execute();
    } catch (Throwable $e) { /* logging is extra, never break a request */ }
});

// picture modes a game can use
const MODES = ['reindeer', 'elf', 'santa'];

// gifts: name => what you need. each new gift = +1 bonus hint
const GIFTS = [
    'First Win'        => ['wins', 1],
    'Five Wins'        => ['wins', 5],
    'Ten Wins'         => ['wins', 10],
    '10 Games Played'  => ['played', 10],
    '25 Tiles Solved'  => ['tiles', 25],
];
// "guide my sleigh tonight!" makes this many moves for you
const SLEIGH_MOVES = 3;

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
    $target = $level * 8;   // same on every size: lvl 1 = 8 slides, lvl 4 = 32 (keeps big boards friendly)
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
// game row + the player's bonus hints and sleigh boosts
function game($conn, $id) {
    return row($conn, "SELECT g.*, p.bonus_hints, p.boosts FROM games g JOIN players p ON p.id = g.player_id WHERE g.id = ?", 's', $id);
}

// hand out any gifts the player just earned (+1 bonus hint each)
function giveGifts($conn, $pid) {
    $p = row($conn, "SELECT games_won, games_played FROM players WHERE id = ?", 'i', $pid);
    $tiles = (int)row($conn, "SELECT COALESCE(SUM(size * size - 1), 0) AS t FROM games WHERE player_id = ? AND status = 'won'", 'i', $pid)['t'];
    $have = ['wins' => (int)$p['games_won'], 'played' => (int)$p['games_played'], 'tiles' => $tiles];
    foreach (GIFTS as $name => [$kind, $need]) {
        if ($have[$kind] < $need) continue;
        // insert ignore = only the first time counts, so the hint is only given once
        $s = q($conn, "INSERT IGNORE INTO player_rewards (player_id, reward) VALUES (?, ?)", 'is', $pid, $name);
        if ($s->affected_rows === 1) q($conn, "UPDATE players SET bonus_hints = bonus_hints + 1 WHERE id = ?", 'i', $pid);
    }
}

// save a board after moves. handles the win: xp, gifts, and a sleigh boost on level 3-4
function saveBoard($conn, $pid, $g, $board, $moveCount) {
    $now = time();
    // first move starts the clock (reset never sets it back to 0, so reset can't restart it)
    if ((int)$g['started_at'] === 0) {
        $g['started_at'] = $now;
        q($conn, "UPDATE games SET started_at = ? WHERE id = ?", 'is', $now, $g['id']);
    }
    $won = solved($board);
    q($conn, "UPDATE games SET board = ?, moves = ?, status = ?, finished_at = ?, duration = ? WHERE id = ?",
      'sisiis', json_encode($board), $moveCount, $won ? 'won' : 'playing',
      $won ? $now : null, $won ? $now - (int)$g['started_at'] : null, $g['id']);
    if (!$won) return;
    $xp = (int)$g['size'] * (int)$g['size'];   // bigger board = more xp
    $boost = (int)$g['difficulty'] >= 3 ? 1 : 0;   // beat a hard board, earn a sleigh boost
    q($conn, "UPDATE players SET games_won = games_won + 1, xp = xp + ?, boosts = boosts + ? WHERE id = ?", 'iii', $xp, $boost, $pid);
    giveGifts($conn, $pid);
}

function view($g) {
    $end = $g['finished_at'] ?? time();
    $started = (int)$g['started_at'] > 0;
    return [
        'game_id' => $g['id'], 'size' => (int)$g['size'], 'version' => $g['size'] . 'x' . $g['size'],
        'mode' => $g['mode'],
        'difficulty' => (int)$g['difficulty'],
        'hints_left' => max(0, allowance((int)$g['difficulty'])['hints'] - (int)$g['hints_used']) + (int)$g['bonus_hints'],
        'boosts' => (int)$g['boosts'],
        'previews_left' => allowance((int)$g['difficulty'])['previews'] - (int)$g['previews_used'],
        'board' => json_decode($g['board']), 'moves' => (int)$g['moves'],
        'status' => $g['status'], 'started' => $started,
        'elapsed' => $started ? (int)$end - (int)$g['started_at'] : 0,
    ];
}
function profile($conn, $pid) {
    $p = row($conn, "SELECT username, email, xp, games_played, games_won, bonus_hints, boosts FROM players WHERE id = ?", 'i', $pid);
    $p['level'] = 1 + intdiv((int)$p['xp'], 100);
    $p['rewards'] = rows($conn, "SELECT reward AS name FROM player_rewards WHERE player_id = ? ORDER BY earned_at", 'i', $pid);
    return $p;
}

try {
    require 'db.php';

    $action = $_GET['action'] ?? '';
    // body must be a json object. broken json gets a 400, never quietly treated as empty
    $raw = file_get_contents('php://input');
    $in = [];
    if (trim($raw) !== '') {
        $in = json_decode($raw, true);
        if (!is_array($in)) fail(400, 'invalid_json', 'Request body must be a JSON object.');
    }
    if (!in_array($action, ['me', 'state', 'skill', 'stats', 'leaderboard', 'prefs']) && $_SERVER['REQUEST_METHOD'] !== 'POST') fail(405, 'method', 'Use POST.');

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
        $mode = $in['mode'] ?? 'reindeer';
        if (!in_array($mode, MODES, true)) fail(400, 'invalid_mode', 'Mode must be reindeer, elf or santa.');

        $id = bin2hex(random_bytes(16));

        $conn->begin_transaction();
        // abandon the old game first. skill() ignores abandoned ones
        q($conn, "UPDATE games SET status = 'abandoned' WHERE player_id = ? AND status = 'playing'", 'i', $pid);
        $level = skill($conn, $pid, $size)['next_level'];
        $board = json_encode(shuffled($size, $level));
        q($conn, "INSERT INTO games (id, player_id, size, mode, difficulty, initial_board, board, started_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
          'siisissi', $id, $pid, $size, $mode, $level, $board, $board, 0);   // 0 = clock not started yet
        q($conn, "UPDATE players SET games_played = games_played + 1 WHERE id = ?", 'i', $pid);
        giveGifts($conn, $pid);
        $conn->commit();

        out(201, view(game($conn, $id)));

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
        q($conn, "INSERT INTO moves (game_id, move_number, tile_index, moved_at) VALUES (?, ?, ?, ?)",
          'siii', $id, $n, $index, time());
        saveBoard($conn, $pid, $g, $board, $n);
        $conn->commit();

        out(200, view(game($conn, $id)));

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
            // out of free ones. hints can still come from the gift bank
            $bank = $action === 'hint'
                ? (int)row($conn, "SELECT bonus_hints FROM players WHERE id = ? FOR UPDATE", 'i', $pid)['bonus_hints'] : 0;
            if ($bank <= 0) fail(409, 'none_left', 'No ' . $kind . ' left for this puzzle.');
            q($conn, "UPDATE players SET bonus_hints = bonus_hints - 1 WHERE id = ?", 'i', $pid);
        }
        q($conn, "UPDATE games SET $col = $col + 1, assisted = 1 WHERE id = ?", 's', $id);   // $col is always one of the two names above
        $conn->commit();

        $data = view(game($conn, $id));
        if ($action === 'hint') $data['hint_index'] = bestMove(json_decode($g['board']), (int)$g['size']);
        out(200, $data);

    case 'sleigh':
        // guide my sleigh tonight! spend 1 boost, the sleigh makes the next 3 best moves
        $pid = needLogin();
        $id = $in['game_id'] ?? null;
        if (!is_string($id)) fail(400, 'invalid_request', 'game_id is required.');

        $conn->begin_transaction();
        $g = row($conn, "SELECT * FROM games WHERE id = ? AND player_id = ? FOR UPDATE", 'si', $id, $pid);
        if (!$g) fail(404, 'not_found', 'Game not found.');
        if ($g['status'] !== 'playing') fail(409, 'game_over', 'Game is not in progress.');
        $boosts = (int)row($conn, "SELECT boosts FROM players WHERE id = ? FOR UPDATE", 'i', $pid)['boosts'];
        if ($boosts <= 0) fail(409, 'no_boosts', 'No sleigh boosts left. Win on level 3 or 4 to earn one.');
        q($conn, "UPDATE players SET boosts = boosts - 1 WHERE id = ?", 'i', $pid);
        q($conn, "UPDATE games SET assisted = 1 WHERE id = ?", 's', $id);

        $board = json_decode($g['board']);
        $n = (int)$g['moves'];
        for ($k = 0; $k < SLEIGH_MOVES && !solved($board); $k++) {
            $i = bestMove($board, (int)$g['size']);
            slide($board, (int)$g['size'], $i);
            $n++;
            q($conn, "INSERT INTO moves (game_id, move_number, tile_index, moved_at) VALUES (?, ?, ?, ?)",
              'siii', $id, $n, $i, time());
        }
        saveBoard($conn, $pid, $g, $board, $n);
        $conn->commit();
        out(200, view(game($conn, $id)));

    case 'reset':
        // back to this game's starting board: moves 0, timer waits for the first move again,
        // free hints + previews come back. spent gift hints stay spent, and assisted stays 1 if help was used
        $pid = needLogin();
        $id = $in['game_id'] ?? null;
        if (!is_string($id)) fail(400, 'invalid_request', 'game_id is required.');

        $conn->begin_transaction();
        $g = row($conn, "SELECT * FROM games WHERE id = ? AND player_id = ? FOR UPDATE", 'si', $id, $pid);
        if (!$g) fail(404, 'not_found', 'Game not found.');
        if ($g['status'] !== 'playing') fail(409, 'game_over', 'Game is not in progress.');
        q($conn, "DELETE FROM moves WHERE game_id = ?", 's', $id);   // so move numbers can start at 1 again
        q($conn, "UPDATE games SET board = initial_board, moves = 0, started_at = 0, hints_used = 0, previews_used = 0 WHERE id = ?", 's', $id);
        $conn->commit();
        out(200, view(game($conn, $id)));

    case 'leaderboard':
        // fastest wins for one board size + one level. no-help and with-help runs are ranked apart
        // ties: fewer moves, then whoever finished first
        $size = (int)($_GET['size'] ?? 0);
        $level = (int)($_GET['difficulty'] ?? 1);
        if (!in_array($size, [3, 4, 6, 8, 10], true)) fail(400, 'invalid_size', 'Size must be 3, 4, 6, 8 or 10.');
        if ($level < 1 || $level > 4) fail(400, 'invalid_difficulty', 'Difficulty must be 1 to 4.');
        $top = function ($assisted) use ($conn, $size, $level) {
            return rows($conn,
                "SELECT p.username, g.mode, g.difficulty, g.moves, g.duration, g.finished_at
                 FROM games g JOIN players p ON p.id = g.player_id
                 WHERE g.size = ? AND g.difficulty = ? AND g.status = 'won' AND g.assisted = ?
                 ORDER BY g.duration, g.moves, g.finished_at, g.id LIMIT 10", 'iii', $size, $level, $assisted);
        };
        out(200, ['size' => $size, 'difficulty' => $level, 'no_help' => $top(0), 'with_help' => $top(1)]);

    case 'prefs':
        // saved settings. defaults if the player never saved any
        $pid = needLogin();
        $p = row($conn, "SELECT theme, motion, mode FROM preferences WHERE player_id = ?", 'i', $pid);
        out(200, $p ?: ['theme' => 'auto', 'motion' => 'auto', 'mode' => 'reindeer']);

    case 'save_prefs':
        // only these exact values are allowed
        $pid = needLogin();
        $theme  = $in['theme'] ?? null;
        $motion = $in['motion'] ?? null;
        $mode   = $in['mode'] ?? null;
        if (!in_array($theme, ['auto', 'day', 'night'], true)
            || !in_array($motion, ['auto', 'on', 'off'], true)
            || !in_array($mode, MODES, true)) {
            fail(400, 'invalid_prefs', 'Theme must be auto/day/night, motion auto/on/off, mode reindeer/elf/santa.');
        }
        q($conn, "INSERT INTO preferences (player_id, theme, motion, mode) VALUES (?, ?, ?, ?)
                  ON DUPLICATE KEY UPDATE theme = VALUES(theme), motion = VALUES(motion), mode = VALUES(mode)",
          'isss', $pid, $theme, $motion, $mode);
        out(200, ['theme' => $theme, 'motion' => $motion, 'mode' => $mode]);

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
            "SELECT size, mode, difficulty, moves, duration, hints_used, assisted, finished_at
             FROM games WHERE player_id = ? AND status = 'won'
             ORDER BY finished_at DESC LIMIT 10", 'i', $pid);
        // puzzle popularity: games per mode + size, everyone included
        $popular = rows($conn,
            "SELECT mode, size, COUNT(*) AS games, SUM(status = 'won') AS wins
             FROM games GROUP BY mode, size ORDER BY games DESC LIMIT 10");
        // server speed from api_log (blank if that table doesn't exist yet)
        try {
            $speed = rows($conn,
                "SELECT action, COUNT(*) AS requests, ROUND(AVG(ms)) AS avg_ms, MAX(ms) AS max_ms
                 FROM api_log WHERE created_at > NOW() - INTERVAL 7 DAY
                 GROUP BY action ORDER BY requests DESC");
        } catch (Throwable $e) { $speed = []; }
        out(200, ['by_size' => $bySize, 'history' => $history, 'popular' => $popular, 'speed' => $speed]);

    case 'skill':
        // read only: last 3 wins + the level the next game will get
        $pid = needLogin();
        $size = (int)($_GET['size'] ?? 0);
        if (!in_array($size, [3, 4, 6, 8, 10], true)) fail(400, 'invalid_size', 'Size must be 3, 4, 6, 8 or 10.');
        out(200, skill($conn, $pid, $size));

    case 'state':
        $pid = needLogin();
        $g = row($conn, "SELECT id FROM games WHERE id = ? AND player_id = ?", 'si', (string)($_GET['game_id'] ?? ''), $pid);
        if (!$g) fail(404, 'not_found', 'Game not found.');
        out(200, view(game($conn, $g['id'])));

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