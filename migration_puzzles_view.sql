-- run once in the mysql cli on codd:
--   mysql -u mdacanay2 -p mdacanay2 < migration_puzzles_view.sql
-- puzzle storage: every solved puzzle with its setup, difficulty rating and solution path.
-- it's a view, so it just reads games + moves (no copied data)
CREATE OR REPLACE VIEW puzzles AS
SELECT g.id            AS game_id,
       g.size,
       g.mode,
       g.difficulty    AS difficulty_rating,
       g.initial_board AS configuration,
       g.moves         AS solution_length,
       GROUP_CONCAT(m.tile_index ORDER BY m.move_number SEPARATOR ',') AS solution_path,
       g.duration
FROM games g
LEFT JOIN moves m ON m.game_id = g.id
WHERE g.status = 'won'
GROUP BY g.id;
