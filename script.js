let board = [];
let moves = 0;
let size = 4; // 3, 4, 6, 8 or 10

function startGame() {
    board = [];
    for (let i = 1; i < size * size; i++) board.push(i);
    board.push(0);

    // Shuffle using row/column slides
    for (let i = 0; i < size * size * 20; i++) {
        let options = getMovable();
        slide(options[Math.floor(Math.random() * options.length)]);
    }

    moves = 0;
    renderBoard(false);
}

function setSize(n) {
    size = Number(n);
    startGame();
}

// Every tile in the empty space's row or column can slide
function getMovable() {
    let empty = board.indexOf(0);
    let list = [];
    for (let i = 0; i < board.length; i++) {
        if (i === empty) continue;
        if (Math.floor(i / size) === Math.floor(empty / size) || i % size === empty % size) {
            list.push(i);
        }
    }
    return list;
}

// Slide tile at index (and everything between it and the empty space)
function slide(index) {
    let empty = board.indexOf(0);
    if (!getMovable().includes(index)) return false;

    let sameRow = Math.floor(index / size) === Math.floor(empty / size);
    let step = sameRow ? (index > empty ? 1 : -1) : (index > empty ? size : -size);

    for (let i = empty; i !== index; i += step) {
        board[i] = board[i + step];
    }
    board[index] = 0;
    return true;
}

function renderBoard(animate = true) {
    let boardDiv = document.getElementById("board");

    // Remember old tile positions (for animation)
    let old = {};
    boardDiv.querySelectorAll(".tile").forEach(b => {
        old[b.dataset.tile] = b.getBoundingClientRect();
    });

    boardDiv.innerHTML = "";
    let tileSize = size >= 8 ? 45 : 70;
    boardDiv.style.setProperty("--t", tileSize + "px");
    boardDiv.style.gridTemplateColumns = `repeat(${size}, ${tileSize}px)`;

    let movable = getMovable();

    board.forEach((tile, index) => {
        let button = document.createElement("button");

        button.className = tile === 0 ? "tile empty" : "tile";
        if (movable.includes(index)) button.classList.add("movable");
        button.dataset.tile = tile;
        button.textContent = tile === 0 ? "" : tile;

        button.addEventListener("click", function() {
            moveTile(index);
        });

        boardDiv.appendChild(button);

        // Animate from the old position to the new one
        if (animate && tile !== 0 && old[tile]) {
            let now = button.getBoundingClientRect();
            let dx = old[tile].left - now.left;
            let dy = old[tile].top - now.top;
            if (dx || dy) {
                button.animate(
                    [{ transform: `translate(${dx}px, ${dy}px)` }, { transform: "none" }],
                    { duration: 150, easing: "ease-out" }
                );
            }
        }
    });

    document.getElementById("moves").textContent = moves;
}

function moveTile(index) {
    if (slide(index)) {
        moves++;
        renderBoard();
    }
}

startGame();