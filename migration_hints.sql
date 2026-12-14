-- run once in the mysql cli on codd:
--   mysql -u mdacanay2 -p mdacanay2 < migration_hints.sql
ALTER TABLE games
    ADD COLUMN hints_used    TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER moves,
    ADD COLUMN previews_used TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER hints_used;
