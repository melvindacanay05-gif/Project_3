-- Run ONCE in the MySQL CLI on Codd if your games table already exists:
--   mysql -u YOUR_USER -p YOUR_DB < migration_difficulty.sql
ALTER TABLE games
    ADD COLUMN difficulty TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER size,
    ADD CONSTRAINT chk_difficulty CHECK (difficulty BETWEEN 1 AND 4),
    ADD KEY idx_skill (player_id, size, status, finished_at);
