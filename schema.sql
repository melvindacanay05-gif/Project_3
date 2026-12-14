DROP VIEW IF EXISTS puzzles;
DROP TABLE IF EXISTS api_log, preferences, player_rewards, rewards, moves, games, player_progress, game_configs, players;

CREATE TABLE players (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    username      VARCHAR(30)  NOT NULL UNIQUE,
    email         VARCHAR(100) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    xp            INT UNSIGNED NOT NULL DEFAULT 0,
    games_played  INT UNSIGNED NOT NULL DEFAULT 0,
    games_won     INT UNSIGNED NOT NULL DEFAULT 0,
    bonus_hints   INT UNSIGNED NOT NULL DEFAULT 0,
    boosts        INT UNSIGNED NOT NULL DEFAULT 0,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_login    DATETIME NULL
) ENGINE=InnoDB;

CREATE TABLE games (
    id            CHAR(32) PRIMARY KEY,
    player_id     INT UNSIGNED NOT NULL,
    size          TINYINT UNSIGNED NOT NULL,
    mode          ENUM('reindeer','elf','santa') NOT NULL DEFAULT 'reindeer',
    difficulty    TINYINT UNSIGNED NOT NULL DEFAULT 1,
    initial_board TEXT NOT NULL,
    board         TEXT NOT NULL,
    moves         INT UNSIGNED NOT NULL DEFAULT 0,
    hints_used    TINYINT UNSIGNED NOT NULL DEFAULT 0,
    previews_used TINYINT UNSIGNED NOT NULL DEFAULT 0,
    assisted      TINYINT UNSIGNED NOT NULL DEFAULT 0,   -- 1 once a hint, preview or sleigh was used (reset keeps it)
    status        ENUM('playing','won','abandoned') NOT NULL DEFAULT 'playing',
    started_at    INT UNSIGNED NOT NULL,
    finished_at   INT UNSIGNED NULL,
    duration      INT UNSIGNED NULL,
    CHECK (size IN (3,4,6,8,10)),
    CHECK (difficulty BETWEEN 1 AND 4),
    FOREIGN KEY (player_id) REFERENCES players(id) ON DELETE CASCADE,
    KEY idx_player (player_id, status),
    KEY idx_best (size, status, duration),
    KEY idx_skill (player_id, size, status, finished_at)
) ENGINE=InnoDB;

CREATE TABLE moves (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    game_id     CHAR(32) NOT NULL,
    move_number INT UNSIGNED NOT NULL,
    tile_index  SMALLINT UNSIGNED NOT NULL,
    moved_at    INT UNSIGNED NOT NULL,
    UNIQUE KEY uq_game_move (game_id, move_number),
    FOREIGN KEY (game_id) REFERENCES games(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE player_rewards (
    player_id INT UNSIGNED NOT NULL,
    reward    VARCHAR(30) NOT NULL,
    earned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (player_id, reward),
    FOREIGN KEY (player_id) REFERENCES players(id) ON DELETE CASCADE
) ENGINE=InnoDB;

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
