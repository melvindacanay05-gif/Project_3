-- run once in the mysql cli on codd:
--   mysql -u mdacanay2 -p mdacanay2 < migration_gifts.sql
ALTER TABLE players
    ADD COLUMN bonus_hints INT UNSIGNED NOT NULL DEFAULT 0 AFTER games_won,
    ADD COLUMN boosts      INT UNSIGNED NOT NULL DEFAULT 0 AFTER bonus_hints;
