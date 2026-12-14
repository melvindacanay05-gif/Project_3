DROP TABLE IF EXISTS player_rewards, rewards, moves, games, player_progress, game_configs, players;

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