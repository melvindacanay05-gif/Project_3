<?php
// test.php - put in the SAME folder as index.php, open in the browser, DELETE before submitting.
mysqli_report(MYSQLI_REPORT_OFF);
session_start();
$results = [];
function check($layer, $name, $ok, $detail = '') {
    global $results;
    $results[] = [$layer, $name, $ok, $detail];
}
$dir = __DIR__;

// ---------- LAYER 1: PHP / server ----------
check('PHP', 'PHP version >= 7.4', version_compare(PHP_VERSION, '7.4', '>='), PHP_VERSION);
check('PHP', 'mysqli extension', extension_loaded('mysqli'));
check('PHP', 'mysqlnd (needed for get_result)', function_exists('mysqli_stmt_get_result'),
      'If this fails, api.php crashes on every query.');
check('PHP', 'json extension', function_exists('json_encode'));
check('PHP', 'session works', session_status() === PHP_SESSION_ACTIVE && ($_SESSION['t'] = 1) === 1);
foreach (['index.php', 'api.php', 'db.php', 'script.js'] as $f) {
    check('PHP', "file exists: $f", is_file("$dir/$f"), "$dir/$f");
}
check('PHP', 'file exists: style.css (optional)', is_file("$dir/style.css"), 'Missing = page unstyled, not broken.');

// ---------- LAYER 2: SQL ----------
$schema = [
 "CREATE TABLE IF NOT EXISTS players (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(30) NOT NULL UNIQUE,
    email VARCHAR(255) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    xp INT NOT NULL DEFAULT 0,
    games_played INT NOT NULL DEFAULT 0,
    games_won INT NOT NULL DEFAULT 0,
    last_login DATETIME NULL
 ) ENGINE=InnoDB",
 "CREATE TABLE IF NOT EXISTS games (
    id CHAR(32) PRIMARY KEY,
    player_id INT NOT NULL,
    size INT NOT NULL,
    initial_board TEXT NOT NULL,
    board TEXT NOT NULL,
    moves INT NOT NULL DEFAULT 0,
    status VARCHAR(20) NOT NULL DEFAULT 'playing',
    started_at INT NOT NULL,
    finished_at INT NULL,
    duration INT NULL,
    INDEX (player_id)
 ) ENGINE=InnoDB",
 "CREATE TABLE IF NOT EXISTS moves (
    id INT AUTO_INCREMENT PRIMARY KEY,
    game_id CHAR(32) NOT NULL,
    move_number INT NOT NULL,
    tile_index INT NOT NULL,
    moved_at INT NOT NULL,
    INDEX (game_id)
 ) ENGINE=InnoDB",
 "CREATE TABLE IF NOT EXISTS player_rewards (
    id INT AUTO_INCREMENT PRIMARY KEY,
    player_id INT NOT NULL,
    reward VARCHAR(50) NOT NULL,
    earned_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX (player_id)
 ) ENGINE=InnoDB",
];
$need = [
 'players' => ['id','username','email','password_hash','xp','games_played','games_won','last_login'],
 'games' => ['id','player_id','size','initial_board','board','moves','status','started_at','finished_at','duration'],
 'moves' => ['id','game_id','move_number','tile_index','moved_at'],
 'player_rewards' => ['id','player_id','reward','earned_at'],
];
$conn = null;
$msg = '';
try {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    require "$dir/db.php";   // uses YOUR db.php, same as api.php
    check('SQL', 'db.php connects', true, 'Server: ' . $conn->server_info);
} catch (Throwable $e) {
    check('SQL', 'db.php connects', false, $e->getMessage());
}

if ($conn) {
    try {
        if (isset($_GET['create'])) {
            foreach ($schema as $sql) $conn->query($sql);
            $msg = 'Tables created (existing ones were left alone). Re-run the checks below.';
        }
        if (isset($_GET['cleanup'])) {
            $ids = $conn->query("SELECT id FROM players WHERE username LIKE 'zz\\_test\\_%'")->fetch_all(MYSQLI_ASSOC);
            foreach ($ids as $r) {
                $i = (int)$r['id'];
                $conn->query("DELETE FROM moves WHERE game_id IN (SELECT id FROM games WHERE player_id=$i)");
                $conn->query("DELETE FROM games WHERE player_id=$i");
                $conn->query("DELETE FROM player_rewards WHERE player_id=$i");
                $conn->query("DELETE FROM players WHERE id=$i");
            }
            $msg = 'Removed ' . count($ids) . ' test user(s).';
        }
        foreach ($need as $table => $cols) {
            $r = $conn->query("SHOW COLUMNS FROM `$table`");
            if (!$r) { check('SQL', "table `$table`", false, 'Missing. Use the create button below.'); continue; }
            $have = array_column($r->fetch_all(MYSQLI_ASSOC), 'Field');
            $miss = array_diff($cols, $have);
            check('SQL', "table `$table` has all columns", !$miss, $miss ? 'Missing: ' . implode(', ', $miss) : '');
        }
        $uniq = [];
        $ix = $conn->query("SHOW INDEX FROM players");
        if ($ix) foreach ($ix->fetch_all(MYSQLI_ASSOC) as $r) {
            if ((int)$r['Non_unique'] === 0) $uniq[] = $r['Column_name'];
        }
        check('SQL', 'UNIQUE index on players.username', in_array('username', $uniq),
              'Without it duplicate usernames are not rejected.');
        check('SQL', 'UNIQUE index on players.email', in_array('email', $uniq));

        // write / read / delete round trip inside a rolled-back transaction
        $conn->begin_transaction();
        $h = password_hash('x', PASSWORD_DEFAULT);
        $u = 'zz_probe_' . random_int(1000, 9999);
        $s = $conn->prepare("INSERT INTO players (username,email,password_hash) VALUES (?,?,?)");
        $em = "$u@example.com";
        $s->bind_param('sss', $u, $em, $h);
        $s->execute();
        $back = $conn->query("SELECT username FROM players WHERE id=" . (int)$conn->insert_id)->fetch_assoc();
        $conn->rollback();
        check('SQL', 'insert + read back (rolled back)', ($back['username'] ?? '') === $u);
    } catch (Throwable $e) {
        check('SQL', 'schema checks', false, $e->getMessage());
    }
}

// ---------- LAYER 2b: puzzle logic copied from api.php (syntax / logic) ----------
$apiSrc = @file_get_contents("$dir/api.php");
if ($apiSrc !== false) {
    $out = []; $code = 0;
    if (function_exists('exec') && @is_executable(PHP_BINARY)) {
        @exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg("$dir/api.php") . ' 2>&1', $out, $code);
        check('PHP', 'api.php has no syntax errors (php -l)', $code === 0, implode(' ', $out));
    }
}
?>
<!DOCTYPE html>
<html><head><meta charset="utf-8"><title>Sanity test</title>
<style>
 body{font-family:system-ui,sans-serif;max-width:900px;margin:20px auto;padding:0 12px}
 table{border-collapse:collapse;width:100%;margin-bottom:8px}
 td,th{border:1px solid #ccc;padding:5px 8px;text-align:left;vertical-align:top;font-size:14px}
 .ok{color:#0a7a2f;font-weight:700}.bad{color:#c00;font-weight:700}.warn{color:#b36b00;font-weight:700}
 h2{margin-top:28px} code{background:#eee;padding:1px 4px}
 .msg{background:#e8f4ff;padding:8px;border-radius:4px}
</style></head><body>
<h1>Sanity test</h1>
<?php if ($msg): ?><p class="msg"><?= htmlspecialchars($msg) ?></p><?php endif; ?>
<p><a href="?">Re-run</a> | <a href="?create=1">Create missing tables</a> | <a href="?cleanup=1">Delete test users</a></p>

<h2>1-2. PHP and SQL (server side)</h2>
<table><tr><th>Layer</th><th>Check</th><th>Result</th><th>Detail</th></tr>
<?php foreach ($results as [$layer, $name, $ok, $detail]): ?>
<tr><td><?= $layer ?></td><td><?= htmlspecialchars($name) ?></td>
<td class="<?= $ok ? 'ok' : 'bad' ?>"><?= $ok ? 'PASS' : 'FAIL' ?></td>
<td><?= htmlspecialchars((string)$detail) ?></td></tr>
<?php endforeach; ?></table>

<h2>3. API (api.php, called from your browser)</h2>
<table id="apiT"><tr><th>Check</th><th>Result</th><th>Detail</th></tr></table>

<h2>4. JavaScript (script.js and index.php)</h2>
<table id="jsT"><tr><th>Check</th><th>Result</th><th>Detail</th></tr></table>

<script>
function add(tbl, name, status, detail) {
    const cls = status === 'PASS' ? 'ok' : status === 'WARN' ? 'warn' : 'bad';
    const tr = document.createElement('tr');
    [name, status, detail || ''].forEach((t, i) => {
        const td = document.createElement('td');
        td.textContent = t; if (i === 1) td.className = cls;
        tr.appendChild(td);
    });
    document.getElementById(tbl).appendChild(tr);
}
const A = (n, ok, d) => add('apiT', n, ok ? 'PASS' : 'FAIL', d);
const J = (n, ok, d) => add('jsT', n, ok ? 'PASS' : 'FAIL', d);

async function call(action, method, body, query = '') {
    const r = await fetch('api.php?action=' + action + query, {
        method, headers: {'Content-Type': 'application/json'},
        body: body ? JSON.stringify(body) : undefined
    });
    const text = await r.text();
    let json = null; try { json = JSON.parse(text); } catch (e) {}
    return {status: r.status, text, json};
}

(async () => {
    // ----- JS layer -----
    try {
        const r = await fetch('script.js', {cache: 'no-store'});
        J('script.js is reachable', r.ok, 'HTTP ' + r.status);
        const src = await r.text();
        try { new Function(src); J('script.js has no syntax errors', true); }
        catch (e) { J('script.js has no syntax errors', false, e.message); }
        for (const f of ['auth', 'logout', 'newGame', 'setSize', 'clickTile', 'apply', 'render', 'api']) {
            J('defines function ' + f + '()', new RegExp('function\\s+' + f + '\\s*\\(').test(src));
        }
        J('file not truncated (ends with startup block)', /\}\)\(\);\s*$/.test(src.trim()),
          'Last chars: ' + JSON.stringify(src.trim().slice(-30)));
    } catch (e) { J('script.js is reachable', false, e.message); }

    try {
        const html = await (await fetch('index.php', {cache: 'no-store'})).text();
        J('index.php output has no PHP errors', !/(Warning|Fatal error|Parse error)/.test(html.slice(0, 500)));
        const doc = new DOMParser().parseFromString(html, 'text/html');
        for (const id of ['auth','user','email','pass','game','profile','size','board','moves','timer','message']) {
            J('index.php has #' + id, !!doc.getElementById(id));
        }
        J('index.php loads script.js', !!doc.querySelector('script[src="script.js"]'));
    } catch (e) { J('index.php fetch', false, e.message); }

    // ----- API layer -----
    let cookieOk = true;
    try {
        let r = await call('me', 'GET');
        A('GET api.php?action=me returns JSON', !!r.json, r.json ? '' : 'Got: ' + r.text.slice(0, 200));
        if (!r.json) return add('apiT', 'Stopping', 'FAIL', 'Fix the JSON problem first (usually a PHP/DB error printed before the JSON).');
        A('me returns ok:true', r.json.ok === true, JSON.stringify(r.json).slice(0, 150));

        r = await call('nope', 'POST', {});
        A('unknown action gives 404 + error JSON', r.status === 404 && r.json && r.json.ok === false, 'HTTP ' + r.status);

        r = await call('register', 'POST', {username: 'a', email: 'bad', password: '1'});
        A('register validation rejects bad input (400)', r.status === 400, 'HTTP ' + r.status + ' ' + r.text.slice(0, 120));

        const u = 'zz_test_' + Math.floor(Math.random() * 1e6), pw = 'password123';
        r = await call('register', 'POST', {username: u, email: u + '@example.com', password: pw});
        A('register a test user (201)', r.status === 201 && r.json && r.json.ok,
          'HTTP ' + r.status + ' ' + (r.json && r.json.error ? r.json.error.message : r.text.slice(0, 150)));
        if (!(r.json && r.json.ok)) return;

        r = await call('register', 'POST', {username: u, email: u + '@example.com', password: pw});
        A('duplicate register is rejected (409)', r.status === 409, 'HTTP ' + r.status + ' (500 here = no UNIQUE index)');

        r = await call('me', 'GET');
        A('session cookie persists (me returns the user)', r.json && r.json.data && r.json.data.username === u,
          'If this fails, cookies/sessions are not surviving between requests.');

        await call('logout', 'POST', {});
        r = await call('login', 'POST', {username: u, password: 'wrongpass'});
        A('wrong password is rejected (401)', r.status === 401, 'HTTP ' + r.status);
        r = await call('login', 'POST', {username: u, password: pw});
        A('correct login works (200)', r.status === 200 && r.json && r.json.ok, 'HTTP ' + r.status + ' ' + r.text.slice(0, 120));

        r = await call('new', 'POST', {size: 3});
        const g = r.json && r.json.data;
        A('new 3x3 game (201)', r.status === 201 && g && g.board.length === 9,
          'HTTP ' + r.status + ' ' + (r.json && r.json.error ? r.json.error.message : ''));
        if (!g) return;
        A('board contains tiles 0-8 once each', JSON.stringify([...g.board].sort((a, b) => a - b)) === JSON.stringify([0,1,2,3,4,5,6,7,8]));

        r = await call('new', 'POST', {size: 5});
        A('invalid size 5 is rejected (400)', r.status === 400, 'HTTP ' + r.status);

        r = await call('new', 'POST', {size: 3});
        const g2 = r.json.data;
        const e = g2.board.indexOf(0), n = 3;
        const idx = g2.board.map((_, i) => i).find(i => i !== e && (Math.floor(i / n) === Math.floor(e / n) || i % n === e % n));
        r = await call('move', 'POST', {game_id: g2.game_id, index: idx});
        A('legal move accepted (200)', r.status === 200 && r.json && r.json.data.moves === 1, 'HTTP ' + r.status + ' ' + r.text.slice(0, 120));
        r = await call('move', 'POST', {game_id: g2.game_id, index: e});
        A('moving the empty square is rejected (422)', r.status === 422, 'HTTP ' + r.status);
        r = await call('state', 'GET', null, '&game_id=' + g2.game_id);
        A('state returns the game', r.json && r.json.ok && r.json.data.moves === 1, 'HTTP ' + r.status);

        await call('logout', 'POST', {});
        r = await call('new', 'POST', {size: 3});
        A('new game when logged out gives 401', r.status === 401, 'HTTP ' + r.status);
        add('apiT', 'Done', 'PASS', 'Click "Delete test users" at the top to remove the zz_test_ account.');
    } catch (e) { A('API test crashed', false, e.message); }
})();
</script>
</body></html>