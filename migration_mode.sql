-- run once in the mysql cli on codd:
--   mysql -u mdacanay2 -p mdacanay2 < migration_mode.sql
ALTER TABLE games
    ADD COLUMN mode ENUM('reindeer','elf','santa') NOT NULL DEFAULT 'reindeer' AFTER size;
