// ---------- state (one source of truth) ----------
const state = {
    gameId: null, size: 4, mode: "reindeer", version: "4x4", difficulty: 1, hintsLeft: 0, previewsLeft: 0, boosts: 0,
    board: [], moves: 0, status: "idle", elapsed: 0, syncedAt: 0
};
let busy = false;
let previewing = false;   // true while showing the solved board

// ---------- puzzle logic ----------
// tiles in the same row or column as the empty spot
function movable() {
    const e = state.board.indexOf(0), n = state.size;
    return state.board.map((_, i) => i).filter(i =>
        i !== e && (Math.floor(i / n) === Math.floor(e / n) || i % n === e % n));
}

// ---------- api ----------
async function api(action, method, body, query = "") {
    // give up after 10 secs so a stuck request shows a timeout message instead of hanging
    const ctrl = new AbortController();
    const timer = setTimeout(() => ctrl.abort(), 10000);
    let res;
    try {
        res = await fetch("api.php?action=" + action + query, {
            method,
            headers: { "Content-Type": "application/json" },
            body: body ? JSON.stringify(body) : undefined,
            signal: ctrl.signal
        });
    } catch (e) {
        if (e.name === "AbortError")   // status 0 = timeout, not "server down"
            throw Object.assign(new Error("The server took too long (10 s). Refresh to see what was saved, then try again."), { status: 0 });
        throw e;   // no status = network down
    } finally { clearTimeout(timer); }
    const text = await res.text();
    let json;
    try { json = JSON.parse(text); }
    catch (e) { throw new Error("Server did not return JSON: " + text.slice(0, 120)); }   // no status = down
    if (!json.ok) throw Object.assign(new Error(json.error.message), { status: res.status });
    return json.data;
}

// server counts as down if fetch failed, reply wasn't json, or it was a 5xx
function serverDown(e) {
    return e.status === undefined || e.status >= 500;
}

// ---------- ui ----------
function fmt(sec) {
    sec = Math.floor(sec);
    return Math.floor(sec / 60) + ":" + String(sec % 60).padStart(2, "0");
}

function say(text) {
    document.getElementById("message").textContent = text;
}

function render(animate) {
    const boardDiv = document.getElementById("board");

    // old spots, for the slide animation
    const old = {};
    boardDiv.querySelectorAll(".tile").forEach(b => old[b.dataset.tile] = b.getBoundingClientRect());

    // tile size: normal max size, but shrink to fit narrow screens
    // (46px = page padding + board frame, 5px per gap between tiles)
    const n = state.size, px = n >= 8 ? 45 : 70;
    boardDiv.style.setProperty("--t", `min(${px}px, calc((100vw - ${46 + 5 * (n - 1)}px) / ${n}))`);
    boardDiv.style.gridTemplateColumns = `repeat(${n}, var(--t))`;
    // remember which tile had keyboard focus so we can put it back after redrawing
    const focusIdx = [...boardDiv.children].indexOf(document.activeElement);
    boardDiv.innerHTML = "";
    boardDiv.dataset.mode = state.mode;   // css uses this for the number style
    boardDiv.dataset.level = state.difficulty;   // css colors the frame by level

    const canMove = state.status === "playing" && !previewing ? movable() : [];
    // during a preview, draw the solved board instead
    const shown = previewing
        ? state.board.map((_, i) => (i === state.board.length - 1 ? 0 : i + 1))
        : state.board;

    shown.forEach((tile, i) => {
        const b = document.createElement("button");
        b.className = "tile" + (tile === 0 ? " empty" : "") + (canMove.includes(i) ? " movable" : "");
        b.dataset.tile = tile;
        // once you win, the empty spot gets the last slice so the full picture shows
        const filled = !tile && state.status === "won";
        if (tile || filled) {
            // slice of the picture this tile shows = where it sits when solved
            const n = state.size, home = tile ? tile - 1 : n * n - 1;
            b.style.backgroundImage = `url(images/${state.mode}.png)`;
            b.style.backgroundSize = `${n * 100}% ${n * 100}%`;
            b.style.backgroundPosition = `${(home % n) / (n - 1) * 100}% ${Math.floor(home / n) / (n - 1) * 100}%`;
        }
        if (filled) {
            b.className = "tile" + (reducedMotion() ? "" : " fade-in");   // no fade if motion is off
            b.setAttribute("aria-label", "picture complete");
        } else if (tile) {
            const num = document.createElement("span");
            num.className = "num";
            num.textContent = tile;
            b.appendChild(num);
            b.setAttribute("aria-label", "tile " + tile + (canMove.includes(i) ? ", can move" : ""));
        } else {
            b.setAttribute("aria-label", "empty space");
        }
        b.onclick = () => clickTile(i);
        boardDiv.appendChild(b);

        if (animate && !reducedMotion() && tile && old[tile]) {   // no slide with reduced motion
            const n = b.getBoundingClientRect();
            b.animate(
                [{ transform: `translate(${old[tile].left - n.left}px, ${old[tile].top - n.top}px)` },
                 { transform: "none" }],
                { duration: 150, easing: "ease-out" }
            );
        }
    });

    if (focusIdx >= 0 && boardDiv.children[focusIdx]) boardDiv.children[focusIdx].focus();

    document.getElementById("moves").textContent = state.moves;
    document.getElementById("level").textContent = state.difficulty;
    intensify();
    const playing = state.status === "playing";
    $("btnHint").textContent = `Hint (${state.hintsLeft} left)`;
    $("btnPreview").textContent = `Preview (${state.previewsLeft} left)`;
    $("btnHint").disabled = !playing || previewing || state.hintsLeft <= 0;
    $("btnPreview").disabled = !playing || previewing || state.previewsLeft <= 0;
    $("btnReset").disabled = !playing || previewing;
    $("btnSleigh").textContent = `Guide My Sleigh Tonight! (${state.boosts})`;
    $("btnSleigh").disabled = !playing || previewing || state.boosts <= 0;
    document.getElementById("size").value = state.size;
    $("mode").value = state.mode;
    say(state.status === "won" ? `Solved in ${state.moves} moves and ${fmt(state.elapsed)}!` : "");
}

// timer ticks here, every server reply resyncs it
setInterval(() => {
    const t = state.status === "playing" && state.started   // no ticking before the first move
        ? state.elapsed + (performance.now() - state.syncedAt) / 1000
        : state.elapsed;
    document.getElementById("timer").textContent = fmt(t);
}, 250);

// ---------- game controller ----------
function apply(data, animate) {
    Object.assign(state, {
        gameId: data.game_id, size: data.size, mode: data.mode, version: data.version, difficulty: data.difficulty,
        hintsLeft: data.hints_left, previewsLeft: data.previews_left, boosts: data.boosts, started: data.started,
        board: data.board, moves: data.moves, status: data.status,
        elapsed: data.elapsed, syncedAt: performance.now()
    });
    try { localStorage.setItem("gameId", state.gameId); } catch (e) {}
    render(animate);
}

// ---------- auth ----------
let giftsShown = null;   // null = first load, so old gifts aren't announced
function showLoggedIn(profile) {
    document.getElementById("auth").style.display = profile ? "none" : "";
    document.getElementById("game").style.display = profile ? "" : "none";
    if (!profile) { chaptersShown = null; giftsShown = null; }   // next login starts fresh
    if (profile) {
        const rewards = profile.rewards.map(r => r.name).join(", ") || "none yet";
        document.getElementById("profile").textContent =
            `${profile.username} | Level ${profile.level} | XP ${profile.xp} | ` +
            `Played ${profile.games_played} | Won ${profile.games_won} | Gifts: ${rewards} | ` +
            `Bonus hints: ${profile.bonus_hints} | Sleigh boosts: ${profile.boosts}`;
        // a new gift showed up: say which one
        if (giftsShown !== null && profile.rewards.length > giftsShown) {
            say($("message").textContent + ` New gift: ${profile.rewards[profile.rewards.length - 1].name}! +1 bonus hint.`);
        }
        giftsShown = profile.rewards.length;
        showStats();
        showLeaderboard();
        showStory(profile.games_won);
    }
}

async function auth(action) {
    try {
        const body = {
            username: document.getElementById("user").value.trim(),
            password: document.getElementById("pass").value
        };
        if (action === "register") body.email = document.getElementById("email").value.trim();
        const profile = await api(action, "POST", body);
        say("");
        showLoggedIn(profile);
        await loadPrefs();
        await resumeOrNew();
    } catch (e) { say(e.message); }
}

async function logout() {
    try { await api("logout", "POST", {}); } catch (e) {}
    if (soundOn) toggleSound();   // stop music on logout
    try { localStorage.removeItem("gameId"); } catch (e) {}
    state.status = "idle";
    showLoggedIn(null);
    say("");
}

async function refreshProfile() {
    showLoggedIn(await api("me", "GET"));
}

// ---------- audio ----------
// sound starts off every time (even after reload). same button turns it on and off
// win sound only plays if sound is on
const music = new Audio("audio/music.mp3");
music.loop = true;
const winSound = new Audio("audio/win.mp3");
let soundOn = false;

function toggleSound() {
    soundOn = !soundOn;
    if (soundOn) {
        music.play().catch(() => { soundOn = false; say("Your browser blocked audio."); updateSoundButton(); });
    } else {
        music.pause();
    }
    updateSoundButton();
}

function updateSoundButton() {
    $("btnSound").textContent = "Sound: " + (soundOn ? "On" : "Off");
    $("btnSound").setAttribute("aria-pressed", String(soundOn));
}

// music gets faster + louder the more moves you make, resets on new game
function intensify() {
    const playing = state.status === "playing";
    music.playbackRate = playing ? Math.min(1.3, 1 + state.moves / 150) : 1;
    music.volume = playing ? Math.min(0.8, 0.4 + state.moves / 250) : 0.4;
}

// night from 7pm to 7am by default, the theme button flips it
const hour = new Date().getHours();
let night = hour >= 19 || hour < 7;

function applyTheme() {
    document.body.classList.toggle("night", night);
    $("btnTheme").textContent = "Theme: " + (night ? "Night" : "Day");
    $("btnTheme").setAttribute("aria-pressed", String(night));
}
function toggleTheme() {
    night = !night;
    applyTheme();
    prefs.theme = night ? "night" : "day";
    savePrefs();
}

// motion starts from the system setting, the motion button flips it
let motionOn = !matchMedia("(prefers-reduced-motion: reduce)").matches;
const reducedMotion = () => !motionOn;

function toggleMotion() {
    motionOn = !motionOn;
    updateMotionButton();
    prefs.motion = motionOn ? "on" : "off";
    savePrefs();
}

// ---------- saved preferences ----------
// theme, motion and picture mode are saved per player on the server (sound isn't, so it never autoplays)
let prefs = { theme: "auto", motion: "auto", mode: "reindeer" };

async function loadPrefs() {
    try { prefs = await api("prefs", "GET"); } catch (e) { return; }   // keep defaults if it fails
    night = prefs.theme === "auto" ? (hour >= 19 || hour < 7) : prefs.theme === "night";
    motionOn = prefs.motion === "auto" ? !matchMedia("(prefers-reduced-motion: reduce)").matches : prefs.motion === "on";
    state.mode = prefs.mode;
    applyTheme();
    updateMotionButton();
}

function savePrefs() {
    if (state.offline || $("game").style.display === "none") return;   // only when logged in + online
    api("save_prefs", "POST", prefs).catch(() => {});   // saving is extra, never blocks play
}
function updateMotionButton() {
    $("btnMotion").textContent = "Motion: " + (motionOn ? "On" : "Off");
    $("btnMotion").setAttribute("aria-pressed", String(motionOn));
}

// drop ~40 ❄ from the top on a win, no images needed. skipped with reduced motion
function snow() {
    if (reducedMotion()) return;
    for (let i = 0; i < 40; i++) {
        const f = document.createElement("span");
        f.className = "flake";
        f.textContent = "❄";
        f.setAttribute("aria-hidden", "true");
        f.style.left = Math.random() * 100 + "vw";
        f.style.fontSize = 12 + Math.random() * 20 + "px";
        f.style.animationDuration = 2 + Math.random() * 2 + "s";
        f.style.animationDelay = Math.random() + "s";
        document.body.appendChild(f);
        setTimeout(() => f.remove(), 5000);
    }
}

function playWin() {
    if (!soundOn) return;
    winSound.currentTime = 0;
    winSound.play().catch(() => {});
}

// ---------- adaptive difficulty ----------
// show last 3 wins at this size + what level the next game will be
async function showSkill() {
    try {
        const s = await api("skill", "GET", null, "&size=" + state.size);
        const runs = s.runs.map(r => fmt(r.duration) + (r.fast ? " (fast)" : "")).join(", ") || "no wins yet";
        document.getElementById("skill").textContent =
            `Last ${s.runs.length} win(s) at ${s.size}×${s.size}: ${runs}. Par ${fmt(s.par)}. Next game: Level ${s.next_level}.`;
    } catch (e) { document.getElementById("skill").textContent = ""; }
}

// ---------- visit-only fallback ----------
// if the server is down you can still play here, but nothing gets saved
function localSlide(b, n, i) {
    const e = b.indexOf(0);
    const sameRow = Math.floor(i / n) === Math.floor(e / n);
    if (i === e || (!sameRow && i % n !== e % n)) return false;
    const step = sameRow ? (i > e ? 1 : -1) : (i > e ? n : -n);
    for (let k = e; k !== i; k += step) b[k] = b[k + step];
    b[i] = 0;
    return true;
}
function localSolved(b) {
    return b.every((t, i) => t === (i === b.length - 1 ? 0 : i + 1));
}
function localShuffle(n) {
    const b = [...Array(n * n - 1).keys()].map(x => x + 1).concat(0);
    let done = 0;
    while (done < 8 || localSolved(b)) {   // level 1 = 8 slides, same as the server
        if (localSlide(b, n, Math.floor(Math.random() * n * n))) done++;
    }
    return b;
}

// start a fresh local board (no hints/previews offline)
function goOffline(size = state.size) {
    Object.assign(state, {
        offline: true, gameId: null, size, difficulty: 1, hintsLeft: 0, previewsLeft: 0, boosts: 0, started: false,
        board: localShuffle(size), moves: 0, status: "playing", elapsed: 0, syncedAt: performance.now()
    });
    state.initial = state.board.slice();
    $("auth").style.display = "none";
    $("game").style.display = "";
    $("offline").hidden = false;
    $("offline").textContent = "Server unavailable: playing offline for this visit only. Nothing is saved. Reload to try the server again.";
    render(false);
}

function localMove(i) {
    if (!localSlide(state.board, state.size, i)) return;
    if (!state.started) { state.started = true; state.elapsed = 0; state.syncedAt = performance.now(); }   // first move starts the clock
    state.moves++;
    if (localSolved(state.board)) {
        state.elapsed += (performance.now() - state.syncedAt) / 1000;
        state.syncedAt = performance.now();
        state.status = "won";
        playWin();
        snow();
    }
    render(true);
}

// ---------- story mode ----------
// each episode unlocks after this many total wins (wins come from the server)
const STORY = [
    { wins: 1, title: "EPISODE 1 - A Bad Wake-Up Call",
      text: "Rudolph wakes up on December 23rd locked in the Grinch's cave, and the only way out is a door covered in sliding tiles." },
    { wins: 3, title: "EPISODE 2 - Another One",
      text: "Behind the first door is, of course, a second door, while the Grinch heckles him through a stolen megaphone and throws a chicken wing bone at Rudolph, promptly missing and getting irritated." },
    { wins: 5, title: "EPISODE 3 - Whose Side Is This Guy On?",
      text: "An elf who woke up late to catch the Polar Express ride to his shift at the toy factory in 2011 is now giving awful tile advice." },
    { wins: 8, title: "EPISODE 4 - Just in Time",
      text: "The last door swings open onto Santa's hangar just in time, and Christmas is back on (the Grinch throws another chicken wing bone at Santa's sleigh as he takes off and misses again)." }
]
let chaptersShown = null;   // null = first load, so we don't announce old chapters

function showStory(wins) {
    const box = $("storyChapters");
    box.innerHTML = "";
    const unlocked = STORY.filter(c => wins >= c.wins).length;
    const current = Math.max(unlocked - 1, 0);   // latest unlocked episode (or episode 1 if none yet)
    STORY.forEach((c, i) => {
        // every episode gets a box, the current one gets a thick border
        const ep = document.createElement("div");
        ep.className = "episode" + (i === current ? " current" : "");
        if (i === current) ep.setAttribute("aria-current", "step");
        if (wins >= c.wins) {
            const h = document.createElement("h3");
            h.textContent = c.title;
            const p = document.createElement("p");
            p.textContent = c.text;
            ep.append(h, p);
        } else {
            const p = document.createElement("p");
            p.className = "locked";
            p.textContent = `${c.title.split(" - ")[0]}: win ${c.wins - wins} more game${c.wins - wins === 1 ? "" : "s"} to unlock`;
            ep.append(p);
        }
        box.append(ep);
    });
    // a win just unlocked a new episode: tell the player
    if (chaptersShown !== null && unlocked > chaptersShown) {
        say($("message").textContent + " New story episode unlocked!");
    }
    chaptersShown = unlocked;
}

// ---------- stats panel ----------
// fill a table from a header row + data rows (textContent only, no html injection)
function fillTable(id, head, rows) {
    const t = $(id);
    t.innerHTML = "";
    [head, ...rows].forEach((cells, r) => {
        const tr = t.insertRow();
        cells.forEach(c => {
            const cell = document.createElement(r === 0 ? "th" : "td");
            cell.textContent = c;
            tr.appendChild(cell);
        });
    });
}

async function showLeaderboard() {
    try {
        const lb = await api("leaderboard", "GET", null, "&size=" + state.size + "&difficulty=" + state.difficulty);
        $("lbTitle").textContent = `Leaderboard: ${lb.size}×${lb.size}, Level ${lb.difficulty} (Fastest Wins)`;
        const fill = (id, rows) => fillTable(id, ["#", "Player", "Mode", "Moves", "Time (m:ss)", "Date"],
            rows.map((r, i) => [i + 1, r.username, cap(r.mode), r.moves, fmt(r.duration),
                                new Date(r.finished_at * 1000).toLocaleDateString()]));
        fill("leaderboard", lb.no_help);
        fill("leaderboardHelp", lb.with_help);
    } catch (e) { /* extra, don't block the game */ }
}

// "reindeer" -> "Reindeer" for tables
const cap = w => w ? w[0].toUpperCase() + w.slice(1) : w;

async function showStats() {
    try {
        const s = await api("stats", "GET");
        const t = v => (v === null ? "-" : fmt(v));
        fillTable("statsBySize",
            ["Size", "Played", "Won (n)", "Abandoned", "Avg. Moves (of n wins)", "Avg. Time (m:ss)", "Best Time (m:ss)"],
            s.by_size.map(r => [`${r.size}×${r.size}`, r.played, r.won, r.abandoned, r.avg_moves ?? "-", t(r.avg_time), t(r.best_time)]));
        fillTable("statsHistory",
            ["Date", "Size", "Mode", "Level", "Moves", "Time (m:ss)", "Hints", "Any Help"],
            s.history.map(r => [new Date(r.finished_at * 1000).toLocaleDateString(), `${r.size}×${r.size}`, cap(r.mode),
                                r.difficulty, r.moves, fmt(r.duration), r.hints_used, Number(r.assisted) ? "Yes" : "No"]));
        fillTable("statsPopular", ["Mode", "Size", "Games", "Wins"],
            (s.popular || []).map(r => [cap(r.mode), `${r.size}×${r.size}`, r.games, r.wins]));
        fillTable("statsSpeed", ["Action", "Requests (n)", "Avg. ms", "Max ms"],
            (s.speed || []).map(r => [r.action, r.requests, r.avg_ms, r.max_ms]));
    } catch (e) { /* stats are extra, don't block the game */ }
}

// ---------- game actions ----------
async function newGame(size = state.size, mode = state.mode) {
    state.mode = mode;
    if (state.offline) return goOffline(Number(size));
    if (busy) return;
    busy = true;
    try {
        apply(await api("new", "POST", { size: Number(size), mode }), false);
        await refreshProfile();
        showSkill();
    } catch (e) { serverDown(e) ? goOffline(Number(size)) : say(e.message); }
    busy = false;
}

function setSize(v) { newGame(Number(v)); }

async function clickTile(i) {
    if (previewing || busy || state.status !== "playing" || !movable().includes(i)) return;
    if (state.offline) return localMove(i);
    busy = true;
    try {
        apply(await api("move", "POST", { game_id: state.gameId, index: i }), true);
        if (state.status === "won") { playWin(); snow(); await refreshProfile(); showSkill(); }
    } catch (e) { serverDown(e) ? goOffline() : say(e.message); }
    busy = false;
}

// back to the starting board: moves 0, timer waits for the next move, free hints + previews come back
async function reset() {
    if (busy || previewing || state.status !== "playing") return;
    if (state.offline) { state.board = state.initial.slice(); state.moves = 0; return render(false); }
    busy = true;
    try { apply(await api("reset", "POST", { game_id: state.gameId }), false); }
    catch (e) { serverDown(e) ? goOffline() : say(e.message); }
    busy = false;
}

// server picks the move and counts the hint, tile glows for 3 secs
// guide my sleigh tonight! spends 1 boost, server makes the next 3 best moves
async function sleigh() {
    if (busy || previewing || state.status !== "playing") return;
    busy = true;
    try {
        apply(await api("sleigh", "POST", { game_id: state.gameId }), true);
        say("Your sleigh made the next moves for you!");
        if (state.status === "won") { playWin(); snow(); }
        await refreshProfile();
        showSkill();
    } catch (e) { serverDown(e) ? goOffline() : say(e.message); }
    busy = false;
}

async function hint() {
    if (busy || previewing) return;
    busy = true;
    try {
        const data = await api("hint", "POST", { game_id: state.gameId });
        apply(data, false);
        const tile = $("board").children[data.hint_index];
        if (tile) {
            tile.classList.add("hint");
            say("Magic hint: try the glowing tile.");
            setTimeout(() => { tile.classList.remove("hint"); say(""); }, 3000);
        }
    } catch (e) { say(e.message); }
    busy = false;
}

// server counts it, solved board shows for 3 secs, no moves meanwhile
async function preview() {
    if (busy || previewing) return;
    busy = true;
    try {
        apply(await api("preview", "POST", { game_id: state.gameId }), false);
        previewing = true;
        render(false);
        say("Preview: this is the solved board.");
        setTimeout(() => { previewing = false; render(false); }, 3000);
    } catch (e) { say(e.message); }
    busy = false;
}

// pick up the saved game if it's still going, otherwise start fresh
async function resumeOrNew() {
    let id = null;
    try { id = localStorage.getItem("gameId"); } catch (e) {}
    if (id) {
        try {
            const data = await api("state", "GET", null, "&game_id=" + encodeURIComponent(id));
            if (data.status === "playing") { apply(data, false); showSkill(); return; }
        } catch (e) {}
    }
    await newGame();
}

// ---------- wiring (no inline onclicks) ----------
const $ = id => document.getElementById(id);
$("btnLogin").addEventListener("click", () => auth("login"));
$("btnRegister").addEventListener("click", () => auth("register"));
$("btnLogout").addEventListener("click", logout);
$("btnNew").addEventListener("click", () => newGame());
$("btnHint").addEventListener("click", hint);
$("btnReset").addEventListener("click", reset);
$("btnSleigh").addEventListener("click", sleigh);
$("btnPreview").addEventListener("click", preview);
$("btnSound").addEventListener("click", toggleSound);
$("btnMotion").addEventListener("click", toggleMotion);
updateMotionButton();   // show the starting state from the system setting
$("size").addEventListener("change", e => setSize(e.target.value));
$("mode").addEventListener("change", e => {
    prefs.mode = e.target.value;
    savePrefs();
    newGame(state.size, e.target.value);
});
$("btnTheme").addEventListener("click", toggleTheme);
applyTheme();   // starts from the real time of day
["user", "email", "pass"].forEach(id => $(id).addEventListener("keydown", e => {
    if (e.key === "Enter") auth($("email").value.trim() ? "register" : "login");
}));
// show errors on the page instead of only in the console
window.addEventListener("error", e => say("Script error: " + e.message));
window.addEventListener("unhandledrejection", e => say("Error: " + ((e.reason && e.reason.message) || e.reason)));
say(""); // clears the "js did not load" warning

// ---------- startup ----------
(async () => {
    try {
        const profile = await api("me", "GET");
        showLoggedIn(profile);
        if (profile) { await loadPrefs(); await resumeOrNew(); }
    } catch (e) { serverDown(e) ? goOffline() : say(e.message); }
})();