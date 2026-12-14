// ---------- STATE (single source of truth) ----------
const state = {
    gameId: null, size: 4, version: "4x4", difficulty: 1,
    board: [], moves: 0, status: "idle", elapsed: 0, syncedAt: 0
};
let busy = false;

// ---------- PUZZLE LOGIC ----------
// Tiles in the empty space's row or column
function movable() {
    const e = state.board.indexOf(0), n = state.size;
    return state.board.map((_, i) => i).filter(i =>
        i !== e && (Math.floor(i / n) === Math.floor(e / n) || i % n === e % n));
}

// ---------- API ----------
async function api(action, method, body, query = "") {
    const res = await fetch("api.php?action=" + action + query, {
        method,
        headers: { "Content-Type": "application/json" },
        body: body ? JSON.stringify(body) : undefined
    });
    const text = await res.text();
    let json;
    try { json = JSON.parse(text); }
    catch (e) { throw new Error("Server did not return JSON: " + text.slice(0, 120)); }
    if (!json.ok) throw new Error(json.error.message);
    return json.data;
}

// ---------- UI ----------
function fmt(sec) {
    sec = Math.floor(sec);
    return Math.floor(sec / 60) + ":" + String(sec % 60).padStart(2, "0");
}

function say(text) {
    document.getElementById("message").textContent = text;
}

function render(animate) {
    const boardDiv = document.getElementById("board");

    // Old positions, for the slide animation
    const old = {};
    boardDiv.querySelectorAll(".tile").forEach(b => old[b.dataset.tile] = b.getBoundingClientRect());

    const px = state.size >= 8 ? 45 : 70;
    boardDiv.style.setProperty("--t", px + "px");
    boardDiv.style.gridTemplateColumns = `repeat(${state.size}, ${px}px)`;
    boardDiv.innerHTML = "";

    const canMove = state.status === "playing" ? movable() : [];

    state.board.forEach((tile, i) => {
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
    document.getElementById("size").value = state.size;
    say(state.status === "won" ? `Solved in ${state.moves} moves and ${fmt(state.elapsed)}!` : "");
}

// Timer ticks locally; every server response re-syncs it
setInterval(() => {
    const t = state.status === "playing"
        ? state.elapsed + (performance.now() - state.syncedAt) / 1000
        : state.elapsed;
    document.getElementById("timer").textContent = fmt(t);
}, 250);

// ---------- GAME CONTROLLER ----------
function apply(data, animate) {
    Object.assign(state, {
        gameId: data.game_id, size: data.size, version: data.version, difficulty: data.difficulty,
        board: data.board, moves: data.moves, status: data.status,
        elapsed: data.elapsed, syncedAt: performance.now()
    });
    try { localStorage.setItem("gameId", state.gameId); } catch (e) {}
    render(animate);
}

// ---------- AUTH ----------
function showLoggedIn(profile) {
    document.getElementById("auth").style.display = profile ? "none" : "";
    document.getElementById("game").style.display = profile ? "" : "none";
    if (profile) {
        const rewards = profile.rewards.map(r => r.name).join(", ") || "none yet";
        document.getElementById("profile").textContent =
            `${profile.username} | Level ${profile.level} | XP ${profile.xp} | ` +
            `Played ${profile.games_played} | Won ${profile.games_won} | Rewards: ${rewards}`;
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
    try { localStorage.removeItem("gameId"); } catch (e) {}
    state.status = "idle";
    showLoggedIn(null);
    say("");
}

async function refreshProfile() {
    showLoggedIn(await api("me", "GET"));
}

// ---------- ADAPTIVE DIFFICULTY ----------
// Shows the last 3 wins at this size and the level the NEXT game will get.
async function showSkill() {
    try {
        const s = await api("skill", "GET", null, "&size=" + state.size);
        const runs = s.runs.map(r => fmt(r.duration) + (r.fast ? " (fast)" : "")).join(", ") || "no wins yet";
        document.getElementById("skill").textContent =
            `Last ${s.runs.length} win(s) at ${s.size}x${s.size}: ${runs}. Par ${fmt(s.par)}. Next game: Level ${s.next_level}.`;
    } catch (e) { document.getElementById("skill").textContent = ""; }
}

// ---------- GAME ACTIONS ----------
async function newGame(size = state.size) {
    if (busy) return;
    busy = true;
    try {
        apply(await api("new", "POST", { size: Number(size) }), false);
        await refreshProfile();
        showSkill();
    } catch (e) { say(e.message); }
    busy = false;
}

function setSize(v) { newGame(Number(v)); }

async function clickTile(i) {
    if (busy || state.status !== "playing" || !movable().includes(i)) return;
    busy = true;
    try {
        apply(await api("move", "POST", { game_id: state.gameId, index: i }), true);
        if (state.status === "won") { await refreshProfile(); showSkill(); }
    } catch (e) { say(e.message); }
    busy = false;
}

// Resume the saved game if it's still in progress, otherwise start a new one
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

// ---------- WIRING (no inline onclick attributes) ----------
const $ = id => document.getElementById(id);
$("btnLogin").addEventListener("click", () => auth("login"));
$("btnRegister").addEventListener("click", () => auth("register"));
$("btnLogout").addEventListener("click", logout);
$("btnNew").addEventListener("click", () => newGame());
$("size").addEventListener("change", e => setSize(e.target.value));
["user", "email", "pass"].forEach(id => $(id).addEventListener("keydown", e => {
    if (e.key === "Enter") auth($("email").value.trim() ? "register" : "login");
}));
// Any error now shows on the page instead of hiding in the console
window.addEventListener("error", e => say("Script error: " + e.message));
window.addEventListener("unhandledrejection", e => say("Error: " + ((e.reason && e.reason.message) || e.reason)));
say(""); // clears the "JavaScript did not load" banner from index.php

// ---------- STARTUP ----------
(async () => {
    try {
        const profile = await api("me", "GET");
        showLoggedIn(profile);
        if (profile) await resumeOrNew();
    } catch (e) { say(e.message); }
})();