-- WolfTV Panel — database schema (MySQL / MariaDB, utf8mb4)

CREATE TABLE IF NOT EXISTS `users` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `username`      VARCHAR(64)  NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `role`          ENUM('admin','operator','viewer') NOT NULL DEFAULT 'operator',
  `created_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_login`    DATETIME     NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `settings` (
  `k` VARCHAR(64)  NOT NULL,
  `v` TEXT         NULL,
  PRIMARY KEY (`k`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `events` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `title`      VARCHAR(160) NOT NULL,
  `addr`       VARCHAR(120) NOT NULL,
  `server_id`  INT UNSIGNED NULL,
  `starts_at`  DATETIME     NOT NULL,
  `ends_at`    DATETIME     NOT NULL,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_time` (`starts_at`, `ends_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `activity_log` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `level`      ENUM('info','warn','error') NOT NULL DEFAULT 'info',
  `message`    VARCHAR(500) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `login_attempts` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `ip`           VARCHAR(45)  NOT NULL,
  `username`     VARCHAR(64)  NOT NULL,
  `attempted_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ip_time` (`ip`, `attempted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Chat bridge: what public web visitors sent (moderation, pruned after 30 days)
CREATE TABLE IF NOT EXISTS `chat_web` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `name`       VARCHAR(32)  NOT NULL,
  `text`       VARCHAR(255) NOT NULL,
  `ip_id`      CHAR(16)     NOT NULL,
  `result`     VARCHAR(64)  NOT NULL DEFAULT 'ok',
  PRIMARY KEY (`id`),
  KEY `idx_created` (`created_at`),
  KEY `idx_ip` (`ip_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Statistics (tick.php, one sample a minute) and viewer votes (stats.php)

CREATE TABLE IF NOT EXISTS `stats_samples` (
  `ts`          DATETIME     NOT NULL,
  `on_air`      TINYINT(1)   NOT NULL DEFAULT 0,
  `twitch_live` TINYINT(1)   NULL,
  `viewers`     INT UNSIGNED NULL,
  `server_addr` VARCHAR(120) NOT NULL DEFAULT '',
  `hostname`    VARCHAR(160) NOT NULL DEFAULT '',
  `map`         VARCHAR(64)  NOT NULL DEFAULT '',
  `players`     SMALLINT UNSIGNED NULL,
  `following`   VARCHAR(64)  NOT NULL DEFAULT '',
  PRIMARY KEY (`ts`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `stats_kills` (
  `day`    DATE         NOT NULL,
  `player` VARCHAR(64)  NOT NULL,
  `kills`  INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`day`, `player`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `stats_highlights` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `at`          DATETIME     NOT NULL,
  `recv`        BIGINT       NOT NULL,
  `kind`        VARCHAR(24)  NOT NULL,
  `player`      VARCHAR(64)  NOT NULL DEFAULT '',
  `score`       SMALLINT     NOT NULL DEFAULT 0,
  `label`       VARCHAR(160) NOT NULL DEFAULT '',
  `map`         VARCHAR(64)  NOT NULL DEFAULT '',
  `server_addr` VARCHAR(120) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_hl` (`recv`, `kind`, `player`),
  KEY `idx_at` (`at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `votes` (
  `id`           BIGINT       NOT NULL,
  `started_at`   DATETIME     NOT NULL,
  `title`        VARCHAR(120) NOT NULL DEFAULT '',
  `options`      TEXT         NULL,
  `total`        INT UNSIGNED NOT NULL DEFAULT 0,
  `winner_label` VARCHAR(160) NOT NULL DEFAULT '',
  `winner_addr`  VARCHAR(120) NOT NULL DEFAULT '',
  `result`       VARCHAR(64)  NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `idx_started` (`started_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
