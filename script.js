
let board = [];
let moves = 0;

// Start a new game
function startGame() {
    board = [];

    // Create tiles 1–15 and empty space (0)
    for (let i = 1; i <= 15; i++) {
        board.push(i);
    }

    board.push(0);

    // Shuffle using legal moves
    for (let i = 0; i < 500; i++) {
        let empty = board.indexOf(0);
        let possible = getNeighbors(empty);

        let random = possible[
            Math.floor(Math.random() * possible.length)
        ];

        [board[empty], board[random]] =
        [board[random], board[empty]];
    }

    moves = 0;
    renderBoard();
}

// Find tiles next to the empty space
function getNeighbors(index) {
    let neighbors = [];
    let row = Math.floor(index / 4);
    let col = index % 4;

    if (row > 0) neighbors.push(index - 4);
    if (row < 3) neighbors.push(index + 4);
    if (col > 0) neighbors.push(index - 1);
    if (col < 3) neighbors.push(index + 1);

    return neighbors;
}

// Display the board
function renderBoard() {
    let boardDiv = document.getElementById("board");
    boardDiv.innerHTML = "";

    board.forEach((tile, index) => {
        let button = document.createElement("button");

        button.className = tile === 0 ? "tile empty" : "tile";
        button.textContent = tile === 0 ? "" : tile;

        button.addEventListener("click", function() {
            moveTile(index);
        });

        boardDiv.appendChild(button);
    });

    document.getElementById("moves").textContent = moves;
}

// Move a tile
function moveTile(index) {
    let empty = board.indexOf(0);

    if (getNeighbors(empty).includes(index)) {
        [board[empty], board[index]] =
        [board[index], board[empty]];

        moves++;
        renderBoard();
    }
}

// Start when page loads
startGame();
