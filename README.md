[README.md](https://github.com/user-attachments/files/36357452/README.md)
# Fifteen Puzzle: Santa's Workshop

CSC 4370 Project 3
Fall 2026
Version: Santa's Workshop
Track: Undergraduate

- App: https://codd.cs.gsu.edu/~psaetang1/WEB/PW/PW3/
- GitHub: https://github.com/melvindacanay05-gif/Project_3/tree/master
- Video: https://youtu.be/nXEfSErUp0w

## Team

| Member | Contribution |
|---|---|
| Melvin Dacanay | Game logic, tile movement, database setup and validation |
| Parker Saetang | Styling, themes, game modes, audio, effects, gifts, powerups |

## Files

- `index.php` - the page
- `script.js` - drawing the board, timer, sound, sending moves to the server
- `style.css` - styles
- `api.php` - the server. checks every move and saves everything
- `db.php` - connects to MySQL using `db_config.php`
- `schema.sql` - all the tables
- `migration_*.sql` - changes for a database that already has data
- `tests/api_test.php` - tests
- `images/`, `audio/` - pictures and sounds

## Setup

1. Copy `db_config.example.php` to `db_config.php` and fill in `host` (localhost on Codd), `user`, `pass` and `name` (on Codd the database name is the same as your username). Don't commit `db_config.php`, it has the real password.
2. New database: `mysql -u USER -p DBNAME < schema.sql`
   Database that already has data: run each `migration_*.sql` once instead. Don't run `schema.sql` on it, it deletes every table first.
3. Upload `api.php`, `db.php`, `db_config.php`, `index.php`, `script.js`, `style.css`, `images/` and `audio/` to `public_html`.
4. Test it from your Codd home folder: `php api_test.php https://codd.cs.gsu.edu/~psaetang1/WEB/PW/PW3/`. It should end with "all checks passed".

## How it works

- You can only slide tiles in the same row or column as the empty space. The server checks every move.
- Boards are shuffled with real slides from the solved board, so they can always be solved. Level x 8 slides.
- Difficulty: your next level is 1 + how many of your last 3 wins at that size were fast (under size x size x 3 seconds). Abandoned games don't count.
- Hints: harder levels get more (level, max 3). Previews: 1 on levels 1-2, 2 on levels 3-4.
- Gifts: First Win, Five Wins, Ten Wins, 10 Games Played and 25 Tiles Solved. Each one gives 1 extra hint you can save. You can only get each gift once.
- Guide My Sleigh Tonight!: win on level 3 or 4 to earn one. It makes 3 moves for you.
- Story: 4 episodes of Rudolph vs. the Grinch. They unlock at 1, 3, 5 and 8 wins.
- Theme: the board border changes color with your level (green to red). Night mode turns on from 7pm to 7am, or use the Theme button.
- Picture modes: reindeer (big numbers), elf (small numbers), santa (no numbers).
- Music speeds up as you make more moves. Sound only starts when you press the button, and it's off again after a reload.
- Timer starts on your first move. Reset puts the board back to the start, sets moves to 0, restarts the timer and gives your free hints back.
- Leaderboard: one board size and level at a time. Games where you used a hint, preview or the sleigh are listed separately.
- If the server or database is down, you can still play, but nothing gets saved and the page says so.

## API

Everything goes to `api.php?action=...`. Replies look like `{"ok": true, "data": ...}` or `{"ok": false, "error": {"code": ..., "message": ...}}`. Bad JSON gets a 400. The page gives up after 10 seconds and shows a timeout message.

| Action | Method | Send | Errors |
|---|---|---|---|
| register | POST | username, email, password | 400, 409 name taken |
| login / logout / me | POST / POST / GET | username, password | 401 |
| new | POST | size (3, 4, 6, 8, 10), mode | 400, 401 |
| move | POST | game_id, index | 422 illegal move, 409 game over |
| hint / preview / sleigh | POST | game_id | 409 none left |
| reset | POST | game_id | 409 game over |
| state / skill | GET | game_id / size | 400, 404 |
| stats / leaderboard | GET | (none) / size, difficulty | 400, 401 |
| prefs / save_prefs | GET / POST | theme, motion, mode | 400 |

Game replies have: game_id, size, mode, difficulty, board, moves, status, started, elapsed, hints_left, previews_left, boosts.

## Database

- `players` - accounts (passwords are hashed), wins, saved bonus hints, sleigh boosts
- `preferences` - theme, motion and picture mode for each player
- `games` - every game: start board, current board, moves, level, hints used, time, status
- `moves` - every move in order
- `player_rewards` - gifts (one of each per player)
- `api_log` - how long each request took
- `puzzles` view - start board, level and the moves that solved it, for every won game

All SQL is written by hand and run in the MySQL CLI on Codd. Every query uses prepared statements. Moves, hints and the sleigh use transactions with row locks.

## Tests

`php tests/api_test.php APP_URL` makes a new test account and checks:
- logged out request gets 401
- bad JSON, size 5, size "4" as text and a fake mode all get 400
- every board size has the right tiles, one blank, and is solvable
- an illegal move gets 422 and the board doesn't change
- a legal move works and counts as 1 move
- hints work, previews run out (409)
- reset goes back to the start board
- solving a 3x3 marks it won, and another move after that gets 409
- the First Win gift only shows up once
- sleigh with no boosts gets 409
- an abandoned game doesn't change your next level

Regression test: the hint check failed (500) when the `hints_used` column was missing, and passed after running `migration_hints.sql`. Last run on Dec 14: all 22 checks passed.

Theme check: at 6:59pm the page is in day mode, at 7:00pm it switches to night.

## Known limitations

- Hints only look one move ahead, so they aren't always the best move.
- The sleigh can finish an easy board for you. That still counts as a win (listed with the helped games).
- The puzzles view cuts off really long solution paths (about 1,000 characters).

## Q&A index
| Question - Video time | 
| Q1 - 1:04 |
| Q2 - 3:24 |
| Q3 - 5:05 |
| Q4 - 8:21 |
| Q5-Q6 - 11:07 |
| Q7 & Q9 - 16:11 |
| Q8 - 18:00 |
| Q10 - 20:31 |
| Adaptive Difficulty (Demo) - 21:57 |
| Power-ups, gifts, balancing, rejects - 24:58 |
| Picture modes, themes, story (demo) - 30:31 |
| D1 - 35:17 |
| D2 - 36:51 |
| D3 - 40:21 |
| D4 - 44:30 |
| D5 - 47:10 |
| Q11 - 51:08 |




## Ai Disclosure
We used Chatgpt to give us a baseline of the presentation slides, as well as this README document and sourcing background and icon photos.

## Credits

- music.mp3: https://www.youtube.com/watch?v=JZCEPQWCVrM (TODO title, creator, license)
- win.mp3: https://www.youtube.com/watch?v=VuaUHJFbtkI (TODO title, creator, license)
