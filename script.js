// ---------- state (one source of truth) ----------
const state = {
    gameId: null, size: 4, version: "4x4", difficulty: 1, hintsLeft: 0, previewsLeft: 0,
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
    const res = await fetch("api.php?action=" + action + query, {
        method,
        headers: { "Content-Type": "application/json" },
        body: body ? JSON.stringify(body) : undefined
    });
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

    const px = state.size >= 8 ? 45 : 70;
    boardDiv.style.setProperty("--t", px + "px");
    boardDiv.style.gridTemplateColumns = `repeat(${state.size}, ${px}px)`;
    boardDiv.innerHTML = "";

    const canMove = state.status === "playing" && !previewing ? movable() : [];
    // during a preview, draw the solved board instead
    const shown = previewing
        ? state.board.map((_, i) => (i === state.board.length - 1 ? 0 : i + 1))
        : state.board;

    shown.forEach((tile, i) => {
        const b = document.createElement("button");
        b.className = "tile" + (tile === 0 ? " empty" : "") + (canMove.includes(i) ? " movable" : "");
        b.dataset.tile = tile;
        b.textContent = tile || "";
        b.onclick = () => clickTile(i);
        boardDiv.appendChild(b);

        if (animate && tile && old[tile]) {
            const n = b.getBoundingClientRect();
            b.animate(
                [{ transform: `translate(${old[tile].left - n.left}px, ${old[tile].top - n.top}px)` },
                 { transform: "none" }],
                { duration: 150, easing: "ease-out" }
            );
        }
    });

    document.getElementById("moves").textContent = state.moves;
    document.getElementById("level").textContent = state.difficulty;
    intensify();
    const playing = state.status === "playing";
    $("btnHint").textContent = `Hint (${state.hintsLeft} left)`;
    $("btnPreview").textContent = `Preview (${state.previewsLeft} left)`;
    $("btnHint").disabled = !playing || previewing || state.hintsLeft <= 0;
    $("btnPreview").disabled = !playing || previewing || state.previewsLeft <= 0;
    $("btnReset").disabled = !playing || previewing;
    document.getElementById("size").value = state.size;
    say(state.status === "won" ? `Solved in ${state.moves} moves and ${fmt(state.elapsed)}!` : "");
}

// timer ticks here, every server reply resyncs it
setInterval(() => {
    const t = state.status === "playing"
        ? state.elapsed + (performance.now() - state.syncedAt) / 1000
        : state.elapsed;
    document.getElementById("timer").textContent = fmt(t);
}, 250);

// ---------- game controller ----------
function apply(data, animate) {
    Object.assign(state, {
        gameId: data.game_id, size: data.size, version: data.version, difficulty: data.difficulty,
        hintsLeft: data.hints_left, previewsLeft: data.previews_left,
        board: data.board, moves: data.moves, status: data.status,
        elapsed: data.elapsed, syncedAt: performance.now()
    });
    try { localStorage.setItem("gameId", state.gameId); } catch (e) {}
    render(animate);
}

// ---------- auth ----------
function showLoggedIn(profile) {
    document.getElementById("auth").style.display = profile ? "none" : "";
    document.getElementById("game").style.display = profile ? "" : "none";
    if (profile) {
        const rewards = profile.rewards.map(r => r.name).join(", ") || "none yet";
        document.getElementById("profile").textContent =
            `${profile.username} | Level ${profile.level} | XP ${profile.xp} | ` +
            `Played ${profile.games_played} | Won ${profile.games_won} | Rewards: ${rewards}`;
        showStats();
        showLeaderboard();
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
const music = new Audio("music.mp3");
music.loop = true;
const winSound = new Audio("win.mp3");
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
    $("btnSound").textContent = "Sound: " + (soundOn ? "on" : "off");
    $("btnSound").setAttribute("aria-pressed", String(soundOn));
}

// music gets faster + louder the more moves you make, resets on new game
function intensify() {
    const playing = state.status === "playing";
    music.playbackRate = playing ? Math.min(1.3, 1 + state.moves / 150) : 1;
    music.volume = playing ? Math.min(0.8, 0.4 + state.moves / 250) : 0.4;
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
            `Last ${s.runs.length} win(s) at ${s.size}x${s.size}: ${runs}. Par ${fmt(s.par)}. Next game: Level ${s.next_level}.`;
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
    while (done < (n * n) / 2 || localSolved(b)) {   // level 1 amount of slides
        if (localSlide(b, n, Math.floor(Math.random() * n * n))) done++;
    }
    return b;
}

// start a fresh local board (no hints/previews offline)
function goOffline(size = state.size) {
    Object.assign(state, {
        offline: true, gameId: null, size, difficulty: 1, hintsLeft: 0, previewsLeft: 0,
        board: localShuffle(size), moves: 0, status: "playing", elapsed: 0, syncedAt: performance.now()
    });
    state.initial = state.board.slice();
    $("auth").style.display = "none";
    $("game").style.display = "";
    $("offline").hidden = false;
    $("offline").textContent = "server unavailable: playing offline for this visit only. nothing is saved. reload to try the server again.";
    render(false);
}

function localMove(i) {
    if (!localSlide(state.board, state.size, i)) return;
    state.moves++;
    if (localSolved(state.board)) {
        state.elapsed += (performance.now() - state.syncedAt) / 1000;
        state.syncedAt = performance.now();
        state.status = "won";
        playWin();
    }
    render(true);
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
        const rows = await api("leaderboard", "GET", null, "&size=" + state.size);
        $("lbTitle").textContent = `leaderboard ${state.size}x${state.size} (fastest wins)`;
        fillTable("leaderboard", ["#", "player", "level", "moves", "time", "date"],
            rows.map((r, i) => [i + 1, r.username, r.difficulty, r.moves, fmt(r.duration),
                                new Date(r.finished_at * 1000).toLocaleDateString()]));
    } catch (e) { /* extra, don't block the game */ }
}

async function showStats() {
    try {
        const s = await api("stats", "GET");
        const t = v => (v === null ? "-" : fmt(v));
        fillTable("statsBySize",
            ["size", "played", "won", "abandoned", "avg moves", "avg time", "best time"],
            s.by_size.map(r => [`${r.size}x${r.size}`, r.played, r.won, r.abandoned, r.avg_moves ?? "-", t(r.avg_time), t(r.best_time)]));
        fillTable("statsHistory",
            ["date", "size", "level", "moves", "time", "hints"],
            s.history.map(r => [new Date(r.finished_at * 1000).toLocaleDateString(), `${r.size}x${r.size}`,
                                r.difficulty, r.moves, fmt(r.duration), r.hints_used]));
    } catch (e) { /* stats are extra, don't block the game */ }
}

// ---------- game actions ----------
async function newGame(size = state.size) {
    if (state.offline) return goOffline(Number(size));
    if (busy) return;
    busy = true;
    try {
        apply(await api("new", "POST", { size: Number(size) }), false);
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
        if (state.status === "won") { playWin(); await refreshProfile(); showSkill(); }
    } catch (e) { serverDown(e) ? goOffline() : say(e.message); }
    busy = false;
}

// back to the starting board, moves go to 0
async function reset() {
    if (busy || previewing || state.status !== "playing") return;
    if (state.offline) { state.board = state.initial.slice(); state.moves = 0; return render(false); }
    busy = true;
    try { apply(await api("reset", "POST", { game_id: state.gameId }), false); }
    catch (e) { serverDown(e) ? goOffline() : say(e.message); }
    busy = false;
}

// server picks the move and counts the hint, tile glows for 3 secs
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
$("btnPreview").addEventListener("click", preview);
$("btnSound").addEventListener("click", toggleSound);
$("size").addEventListener("change", e => setSize(e.target.value));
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
        if (profile) await resumeOrNew();
    } catch (e) { serverDown(e) ? goOffline() : say(e.message); }
})();