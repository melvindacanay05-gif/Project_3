
<!DOCTYPE html>
<html>
<head>
    <title>Fifteen Puzzle</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
    <style>
        #board {
            display: grid;
            grid-template-columns: repeat(4, 70px);
            gap: 5px;
        }

        .tile {
            width: var(--t, 70px);
            height: var(--t, 70px);
            font-size: 24px;
            cursor: pointer;
        }

        /* .tile.movable {
            background-color: #ffe08a;
            border: 2px solid #e6a800;
        } */

        .empty {
            background-color: white;
            border: none;
        }
    </style>

    <h1>Fifteen Puzzle</h1>

    <select onchange="setSize(this.value)">
        <option value="3">3×3</option>
        <option value="4" selected>4×4</option>
        <option value="6">6×6</option>
        <option value="8">8×8</option>
        <option value="10">10×10</option>
    </select>

    <div id="board"></div>

    <p>Moves: <span id="moves">0</span></p>

    <button onclick="startGame()">New Game</button>

    <script src="script.js"></script>
</body>
</html>
