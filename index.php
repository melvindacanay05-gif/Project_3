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
        #board { display: grid; grid-template-columns: repeat(4, 70px); gap: 5px;
                 width: max-content; padding: 6px; border: 5px solid #ccc; border-radius: 10px; }
        /* board frame color = current level (from the server): green, amber, orange, red */
        #board[data-level="1"] { border-color: #2fa84f; }
        #board[data-level="2"] { border-color: #f2b233; }
        #board[data-level="3"] { border-color: #f07a1a; }
        #board[data-level="4"] { border-color: #d62d2d; }
        .tile { width: var(--t, 70px); height: var(--t, 70px); font-size: calc(var(--t, 70px) * .34); cursor: pointer; touch-action: manipulation;
                position: relative; image-rendering: pixelated; background-repeat: no-repeat; }
        .tile.movable { box-shadow: inset 0 0 0 3px #ffd400; }
        .empty { background: var(--panel); border: none; cursor: default; }
        .tile.hint { box-shadow: inset 0 0 0 5px #e00; }
        /* last piece fades in after the final slide */
        .fade-in { animation: fadeIn 1s ease-in .15s both; }
        @keyframes fadeIn { from { opacity: 0; } to { opacity: 1; } }
        .tile:focus-visible { outline: 3px solid var(--fg); outline-offset: 2px; }   /* keyboard focus ring */
        /* number badge: big on reindeer, small corner on elf, hidden on santa */
        .num { background: rgba(255,255,255,.85); color: #222; border-radius: 4px; padding: 0 4px; font-weight: bold; }
        #board[data-mode="elf"] .num { position: absolute; top: 2px; left: 2px; font-size: calc(var(--t, 70px) * .18); padding: 0 2px; }
        /* small screens: tables scroll sideways instead of stretching the page */
        #stats, #board-leaders { overflow-x: auto; }   /* tabindex=0 in the html so keyboard users can scroll them */
        #stats:focus-visible, #board-leaders:focus-visible { outline: 3px solid var(--fg); }
        #board[data-mode="santa"] .num { display: none; }
        /* snow on win: falling ❄ characters (js skips it when motion is off) */
        .flake { position: fixed; top: -2em; color: #7cc4ff; pointer-events: none; z-index: 50; animation: fall linear forwards; }
        @keyframes fall { to { transform: translateY(110vh) rotate(360deg); } }
        #board-leaders table, #stats table { border-collapse: collapse; margin: 6px 0 14px; font-size: 14px; }
        #board-leaders th, #board-leaders td, #stats th, #stats td { border: 1px solid var(--line); padding: 4px 8px; text-align: center; }
        #stats h2, #story h2 { font-size: 18px; margin-top: 18px; } #stats h3, #story h3 { font-size: 15px; margin: 10px 0 2px; }
        #story .locked { opacity: .6; font-style: italic; }
        /* each episode in a box, the current one gets a thick red border */
        .episode { border: 1px solid var(--line); border-radius: 8px; padding: 6px 12px; margin: 8px 0; }
        .episode p { margin: 4px 0; }
        .episode.current { border: 3px solid #d62d2d; background: var(--panel); }
    </style>
</head>
<body>
    <h1>Fifteen Puzzle</h1>

    <!-- if you can still see this line, script.js didn't run (it clears it on load) -->
    <p id="offline" role="status" hidden style="background:#fff3cd;color:#222;padding:8px;border-radius:6px"></p>
    <p id="message" role="status" aria-live="polite">JavaScript did not load. Press Ctrl+Shift+R to hard refresh, then check the browser console (F12).</p>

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

        <select id="mode" aria-label="picture">
            <option value="reindeer">Reindeer</option>
            <option value="elf">Elf</option>
            <option value="santa">Santa</option>
        </select>

        <select id="size" aria-label="board size">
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
            <button type="button" id="btnSleigh">Guide My Sleigh Tonight!</button>
            <button type="button" id="btnSound" aria-pressed="false">Sound: Off</button>
            <button type="button" id="btnMotion" aria-pressed="true">Motion: On</button>
            <button type="button" id="btnTheme" aria-pressed="false">Theme: Day</button>
        </div>

        <section id="story" aria-labelledby="storyHeading">
            <h2 id="storyHeading">Story Episodes: Rudolph vs. the Grinch</h2>
            <div id="storyChapters"></div>
        </section>

        <section id="stats" aria-labelledby="statsHeading" tabindex="0">
            <h2 id="statsHeading">Your Stats</h2>
            <table id="statsBySize"></table>
            <h3>Difficulty History (Last 10 Wins)</h3>
            <table id="statsHistory"></table>
            <h3>Puzzle Popularity (All Players)</h3>
            <table id="statsPopular"></table>
            <h3>Server Speed (Last 7 Days)</h3>
            <table id="statsSpeed"></table>
        </section>

        <section id="board-leaders" aria-labelledby="lbTitle" tabindex="0">
            <h2 id="lbTitle">Leaderboard</h2>
            <h3>No Help Used</h3>
            <table id="leaderboard"></table>
            <h3>With Hints, Previews or Sleigh</h3>
            <table id="leaderboardHelp"></table>
        </section>
    </div>

    <script src="script.js?v=<?= $v ?>"></script>
</body>
</html>