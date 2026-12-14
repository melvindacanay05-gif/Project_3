-- run once on codd: mysql -u USER -p DBNAME < migration_assist.sql
-- marks games where a hint, preview or sleigh was used, so the leaderboard ranks them apart
ALTER TABLE games ADD COLUMN assisted TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER previews_used;
UPDATE games SET assisted = 1 WHERE hints_used > 0 OR previews_used > 0;
