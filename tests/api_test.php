<?php
// repeatable api tests. run from a terminal (on codd or your own pc):
//   php tests/api_test.php https://codd.cs.gsu.edu/~psaetang1/WEB/PW/PW3/
// it makes a fresh test account each run, so it never touches real players' games
// prints PASS/FAIL per check and exits 1 if anything failed

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8099', '/') . '/api.php?action=';
$cookie = '';
$fails = 0;

// one request. returns [http status, decoded json]
function call($action, $body = null, $query = '', $raw = null) {
    global $base, $cookie;
    $ctx = stream_context_create(['http' => [
        'method' => ($body === null && $raw === null) ? 'GET' : 'POST',
        'header' => "Content-Type: application/json\r\n" . ($cookie ? "Cookie: $cookie\r\n" : ''),
        'content' => $raw ?? ($body === null ? '' : json_encode($body)),
        'ignore_errors' => true, 'timeout' => 15,
    ]]);
    $text = file_get_contents($base . $action . $query, false, $ctx);
    preg_match('/ (\d{3})/', $http_response_header[0], $m);
    foreach ($http_response_header as $h) {
        if (preg_match('/^Set-Cookie: (PHPSESSID=[^;]+)/i', $h, $c)) $cookie = $c[1];
    }
    return [(int)$m[1], json_decode($text, true)];
}
function check($name, $ok, $detail = '') {
    global $fails;
    if (!$ok) $fails++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($detail !== '' ? "  ($detail)" : '') . "\n";
}

// same rule as the game: a tile in the blank's row or column slides toward it
function slideLocal(&$b, $n, $i) {
    $e = array_search(0, $b, true);
    $sameRow = intdiv($i, $n) === intdiv($e, $n);
    if ($i === $e || (!$sameRow && $i % $n !== $e % $n)) return false;
    $step = $sameRow ? ($i > $e ? 1 : -1) : ($i > $e ? $n : -$n);
    for ($k = $e; $k !== $i; $k += $step) $b[$k] = $b[$k + $step];
    $b[$i] = 0;
    return true;
}
// independent solvability check (inversion parity), not the game's own code
function solvable($b, $n) {
    $t = array_values(array_filter($b));
    $inv = 0;
    for ($i = 0; $i < count($t); $i++) for ($j = $i + 1; $j < count($t); $j++) if ($t[$i] > $t[$j]) $inv++;
    if ($n % 2) return $inv % 2 === 0;
    $rowFromBottom = $n - intdiv(array_search(0, $b, true), $n);
    return ($inv + $rowFromBottom) % 2 === 1;
}
// breadth-first search for a 3x3 solution using legal slides (fine for small shuffles)
function solve3($start) {
    $goal = implode(',', [1, 2, 3, 4, 5, 6, 7, 8, 0]);
    $seen = [implode(',', $start) => null];
    $queue = [$start];
    while ($queue) {
        $b = array_shift($queue);
        $key = implode(',', $b);
        if ($key === $goal) {
            $path = [];
            while ($seen[$key] !== null) { [$prev, $i] = $seen[$key]; $path[] = $i; $key = $prev; }
            return array_reverse($path);
        }
        for ($i = 0; $i < 9; $i++) {
            $c = $b;
            if (!slideLocal($c, 3, $i)) continue;
            $k = implode(',', $c);
            if (!array_key_exists($k, $seen)) { $seen[$k] = [$key, $i]; $queue[] = $c; }
        }
    }
    return null;
}
function winGame() {
    [, $g] = call('new', ['size' => 3, 'mode' => 'santa']);
    $id = $g['data']['game_id'];
    $r = null;
    foreach (solve3($g['data']['board']) as $i) $r = call('move', ['game_id' => $id, 'index' => $i]);
    return [$id, $r];
}

echo "testing $base\n\n";

// 1. not logged in
[$s] = call('new', ['size' => 4]);
check('logged-out request is rejected', $s === 401, "got $s");

// 2. account
$user = 'test_' . bin2hex(random_bytes(4));
[$s] = call('register', ['username' => $user, 'email' => "$user@example.com", 'password' => 'testpass123']);
check('register a fresh test account', $s === 201, "got $s, user $user");

// 3. rejected api requests
[$s, $j] = call('new', null, '', '{"size": 4,');   // broken json
check('malformed JSON is rejected with 400', $s === 400 && $j['error']['code'] === 'invalid_json', "got $s");
[$s] = call('new', ['size' => 5]);
check('board size 5 is rejected', $s === 400, "got $s");
[$s] = call('new', ['size' => '4']);
check('size as a string is rejected (no silent coercion)', $s === 400, "got $s");
[$s] = call('new', ['size' => 4, 'mode' => 'grinch']);
check('unknown picture mode is rejected', $s === 400, "got $s");

// 4. every size: right tile count, one blank, solvable
foreach ([3, 4, 6, 8, 10] as $n) {
    [$s, $j] = call('new', ['size' => $n]);
    $b = $j['data']['board'];
    $ok = $s === 201 && count($b) === $n * $n && count(array_keys($b, 0, true)) === 1
          && count(array_unique($b)) === $n * $n && solvable($b, $n);
    check("{$n}x{$n} board: " . ($n * $n) . " tiles, one blank, solvable", $ok);
}

// 5. legal and illegal moves on a 4x4
[, $j] = call('new', ['size' => 4]);
$g = $j['data']; $id = $g['game_id']; $start = $g['board'];
$e = array_search(0, $start, true);
$illegal = null;
for ($i = 0; $i < 16; $i++) if (intdiv($i, 4) !== intdiv($e, 4) && $i % 4 !== $e % 4) { $illegal = $i; break; }
[$s, $j] = call('move', ['game_id' => $id, 'index' => $illegal]);
check('illegal move is rejected with 422', $s === 422, "tile index $illegal, got $s");
[, $j] = call('state', null, "&game_id=$id");
check('after the illegal move the board and move count are unchanged',
      $j['data']['board'] === $start && $j['data']['moves'] === 0);
$legal = ($e % 4 > 0) ? $e - 1 : $e + 1;
$expect = $start; slideLocal($expect, 4, $legal);
[$s, $j] = call('move', ['game_id' => $id, 'index' => $legal]);
check('legal move is accepted, board matches the slide rule, 1 move counted',
      $s === 200 && $j['data']['board'] === $expect && $j['data']['moves'] === 1 && $j['data']['started']);

// 6. regression pair for the hints bug (D2): before migration_hints.sql this returned 500
$before = $j['data']['hints_left'];
[$s, $j] = call('hint', ['game_id' => $id]);
check('hint works and uses one hint (regression: was 500 when hints_used was missing)',
      $s === 200 && isset($j['data']['hint_index']) && $j['data']['hints_left'] === $before - 1, "got $s");

// 7. previews run out: exhaustion is rejected
do { [$s] = call('preview', ['game_id' => $id]); } while ($s === 200);
check('previews run out with 409 none_left', $s === 409);

// 8. reset: start board, 0 moves, timer waiting, free hints back
[$s, $j] = call('reset', ['game_id' => $id]);
check('reset restores the start board, 0 moves, timer not started, hints back',
      $s === 200 && $j['data']['board'] === $start && $j['data']['moves'] === 0
      && !$j['data']['started'] && $j['data']['hints_left'] === $before);

// 9. solved board: win a 3x3, then no second completion
[$id, [$s, $j]] = winGame();
check('solving a 3x3 marks the game won', $s === 200 && $j['data']['status'] === 'won');
[$s] = call('move', ['game_id' => $id, 'index' => 0]);
check('a move after winning is rejected (only one completion record)', $s === 409, "got $s");

// 10. gifts: First Win shows up once, even after another win
winGame();
[, $j] = call('me');
$names = array_column($j['data']['rewards'], 'name');
check('First Win gift is in the inventory exactly once after two wins',
      count(array_keys($names, 'First Win', true)) === 1, implode(', ', $names));

// 11. sleigh with no boosts is rejected
[, $j] = call('new', ['size' => 4]);
[$s] = call('sleigh', ['game_id' => $j['data']['game_id']]);
check('Guide My Sleigh Tonight! with 0 boosts is rejected with 409', $s === 409, "got $s");

// 12. difficulty only counts won games: abandon one and the estimate stays the same
[, $a] = call('skill', null, '&size=3');
call('new', ['size' => 3]);   // start a game...
call('new', ['size' => 4]);   // ...and abandon it by starting another
[, $b] = call('skill', null, '&size=3');
check('an abandoned game does not change the next level', $a['data'] === $b['data'],
      'next level ' . $b['data']['next_level']);

echo "\n" . ($fails ? "$fails check(s) FAILED" : 'all checks passed') . "\n";
exit($fails ? 1 : 0);
