-- run once in the mysql cli on codd:
--   mysql -u mdacanay2 -p mdacanay2 < migration_prefs.sql
-- only adds new tables, nothing existing is changed

-- saved settings per player (sound is left out on purpose: audio must never autoplay after reload)
CREATE TABLE IF NOT EXISTS preferences (
    player_id  INT UNSIGNED PRIMARY KEY,
    theme      ENUM('auto','day','night')     NOT NULL DEFAULT 'auto',
    motion     ENUM('auto','on','off')        NOT NULL DEFAULT 'auto',
    mode       ENUM('reindeer','elf','santa') NOT NULL DEFAULT 'reindeer',
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- system performance: one row per api request
CREATE TABLE IF NOT EXISTS api_log (
    id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    action     VARCHAR(20) NOT NULL,
    status     SMALLINT UNSIGNED NOT NULL,
    ms         INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_action_time (action, created_at)
) ENGINE=InnoDB;

-- link preferences to players last, so the tables above still exist even if this step complains
ALTER TABLE preferences
    ADD CONSTRAINT fk_pref_player FOREIGN KEY (player_id) REFERENCES players(id) ON DELETE CASCADE;
