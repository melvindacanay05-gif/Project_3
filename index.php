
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
            width: 70px;
            height: 70px;
            font-size: 24px;
            cursor: pointer;
        }

        .empty {
            background-color: white;
            border: none;
        }
    </style>

    <h1>Fifteen Puzzle</h1>

    <div id="board"></div>

    <p>Moves: <span id="moves">0</span></p>

    <button onclick="startGame()">New Game</button>

    <script src="script.js"></script>
</body>
</html>
