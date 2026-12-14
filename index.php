<?php
// stop browsers from using an old copy of the page or script.js
header('Cache-Control: no-store, max-age=0');
$v = @filemtime(__DIR__ . '/script.js') ?: time();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Fifteen Puzzle</title>
    <link rel="stylesheet" href="style.css">
    <style>
        #board { display: grid; grid-template-columns: repeat(4, 70px); gap: 5px; }
        .tile { width: var(--t, 70px); height: var(--t, 70px); font-size: 24px; cursor: pointer; }
        .tile.movable { background-color: #ffe08a; border: 2px solid #e6a800; }
        .empty { background-color: white; border: none; cursor: default; }
        .tile.hint { background-color: #ff9aa2; border: 3px solid #c00; }
        #board-leaders table, #stats table { border-collapse: collapse; margin: 6px 0 14px; font-size: 14px; }
        #board-leaders th, #board-leaders td, #stats th, #stats td { border: 1px solid #ccc; padding: 4px 8px; text-align: center; }
        #stats h2 { font-size: 18px; margin-top: 18px; } #stats h3 { font-size: 15px; }
    </style>
</head>
<body>
    <h1>Fifteen Puzzle</h1>

    <!-- if you can still see this line, script.js didn't run (it clears it on load) -->
    <p id="offline" role="status" hidden style="background:#fff3cd;padding:8px;border-radius:6px"></p>
    <p id="message" style="color:#c00">JavaScript did not load. Press Ctrl+Shift+R to hard refresh, then check the browser console (F12).</p>

    <div id="auth">
        <input id="user" placeholder="username" autocomplete="username">
        <input id="email" placeholder="email (register only)" autocomplete="email">
        <input id="pass" type="password" placeholder="password (8+ characters)" autocomplete="current-password">
        <button type="button" id="btnLogin">Log in</button>
        <button type="button" id="btnRegister">Register</button>
    </div>

    <div id="game" style="display:none">
        <p id="profile"></p>
        <button type="button" id="btnLogout">Log out</button>

        <select id="size">
            <option value="3">3×3</option>
            <option value="4" selected>4×4</option>
            <option value="6">6×6</option>
            <option value="8">8×8</option>
            <option value="10">10×10</option>
        </select>

        <div id="board"></div>

        <p>Moves: <span id="moves">0</span> | Time: <span id="timer">0:00</span> | Difficulty: Level <span id="level">1</span> of 4</p>
        <p id="skill"></p>

        <!-- game controls -->
        <div id="controls">
            <button type="button" id="btnNew">New Game</button>
            <button type="button" id="btnReset">Reset</button>
            <button type="button" id="btnHint">Hint</button>
            <button type="button" id="btnPreview">Preview</button>
            <button type="button" id="btnSound" aria-pressed="false">Sound: off</button>
        </div>

        <section id="stats" aria-labelledby="statsHeading">
            <h2 id="statsHeading">your stats</h2>
            <table id="statsBySize"></table>
            <h3>difficulty history (last 10 wins)</h3>
            <table id="statsHistory"></table>
        </section>

        <section id="board-leaders" aria-labelledby="lbTitle">
            <h2 id="lbTitle">leaderboard</h2>
            <table id="leaderboard"></table>
        </section>
    </div>

    <script src="script.js?v=<?= $v ?>"></script>
</body>
</html>