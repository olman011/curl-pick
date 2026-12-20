-- The Hog Line - weekly picks league
-- MySQL 8 / MariaDB 10.4+

CREATE TABLE users (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(80) NOT NULL,
  email VARCHAR(190) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  is_admin TINYINT(1) NOT NULL DEFAULT 0,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_login_at DATETIME NULL,
  demo_kind ENUM('seed','guest') NULL DEFAULT NULL,
  UNIQUE KEY uq_users_email (email),
  KEY idx_users_demo (demo_kind, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- A club (e.g. St. Paul Curling Club) owns leagues.
CREATE TABLE clubs (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  slug VARCHAR(60) NOT NULL,
  status ENUM('active','disabled') NOT NULL DEFAULT 'active',
  league_cap INT UNSIGNED NOT NULL DEFAULT 10,
  default_timezone VARCHAR(64) NOT NULL DEFAULT 'America/Chicago',
  time_format ENUM('12','24') NOT NULL DEFAULT '12',
  is_demo TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_clubs_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- A league is one recurring pick'em contest: its own members, seasons and time zone.
CREATE TABLE leagues (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  club_id INT UNSIGNED NOT NULL,
  name VARCHAR(120) NOT NULL,
  slug VARCHAR(60) NOT NULL,
  timezone VARCHAR(64) NOT NULL DEFAULT 'America/Chicago',
  status ENUM('active','archived') NOT NULL DEFAULT 'active',
  games_per_week TINYINT UNSIGNED NOT NULL DEFAULT 8,
  default_lock_time CHAR(5) NOT NULL DEFAULT '20:45',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_leagues_club_slug (club_id, slug),
  CONSTRAINT fk_leagues_club FOREIGN KEY (club_id) REFERENCES clubs(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Who plays in which league. One account can be in many leagues; one row per pair.
CREATE TABLE league_members (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  league_id INT UNSIGNED NOT NULL,
  joined_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  status ENUM('active','removed') NOT NULL DEFAULT 'active',
  UNIQUE KEY uq_members_user_league (user_id, league_id),
  KEY idx_members_league_user (league_id, user_id),
  CONSTRAINT fk_members_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_members_league FOREIGN KEY (league_id) REFERENCES leagues(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Who may administer what. role 'platform' (scope_id 0), 'club' (scope_id = clubs.id) or 'league'
-- (scope_id = leagues.id). A role covers its node and everything beneath it. One row per person per node.
-- users.is_admin is no longer read by the app; it is kept in step as a one-release rollback aid.
CREATE TABLE admin_roles (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  role ENUM('platform','club','league') NOT NULL,
  scope_id INT UNSIGNED NOT NULL DEFAULT 0,
  granted_by INT UNSIGNED NULL,
  granted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_roles_user_node (user_id, role, scope_id),
  KEY idx_roles_node (role, scope_id),
  CONSTRAINT fk_roles_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_roles_granter FOREIGN KEY (granted_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Who did what, where, and when. Append-only: the app never updates or deletes rows. actor_name is a
-- snapshot so the record still reads correctly after an account is deleted.
CREATE TABLE audit_log (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  actor_user_id INT UNSIGNED NULL,
  actor_name VARCHAR(80) NOT NULL DEFAULT '',
  action VARCHAR(60) NOT NULL,
  scope_type ENUM('platform','club','league') NOT NULL,
  scope_id INT UNSIGNED NOT NULL DEFAULT 0,
  target_type VARCHAR(30) NULL,
  target_id INT UNSIGNED NULL,
  details TEXT NULL,
  ip VARCHAR(45) NOT NULL DEFAULT '',
  KEY idx_audit_scope (scope_type, scope_id, created_at),
  KEY idx_audit_action (action, created_at),
  KEY idx_audit_actor (actor_user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE invites (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  league_id INT UNSIGNED NOT NULL,
  code CHAR(32) NOT NULL,
  label VARCHAR(120) NULL,
  max_uses INT UNSIGNED NOT NULL DEFAULT 1,
  used_count INT UNSIGNED NOT NULL DEFAULT 0,
  expires_at DATETIME NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_invites_code (code),
  KEY idx_invites_league (league_id),
  CONSTRAINT fk_invites_league FOREIGN KEY (league_id) REFERENCES leagues(id) ON DELETE CASCADE,
  CONSTRAINT fk_invites_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- A member asks for a reset; an admin issues a one-time link (no SMTP required).
CREATE TABLE password_resets (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  token_hash CHAR(64) NULL,
  requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  issued_at DATETIME NULL,
  expires_at DATETIME NULL,
  used_at DATETIME NULL,
  KEY idx_resets_user (user_id),
  KEY idx_resets_token (token_hash),
  CONSTRAINT fk_resets_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- A season is the unit of play: teams and weeks both belong to exactly one.
-- Each league has exactly one active season at a time (enforced in app code, see
-- season_activate() in src/league.php). Picks and the live standings/leaderboard only
-- ever operate on a league's active season; past seasons remain as a read-only archive.
CREATE TABLE seasons (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  league_id INT UNSIGNED NOT NULL,
  name VARCHAR(80) NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 0,
  drop_weeks TINYINT UNSIGNED NOT NULL DEFAULT 0,
  is_hidden TINYINT(1) NOT NULL DEFAULT 0,
  closed_at DATETIME NULL DEFAULT NULL,
  closed_by INT UNSIGNED NULL DEFAULT NULL,
  picks_trimmed_at DATETIME NULL DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_seasons_league_name (league_id, name),
  KEY idx_seasons_league_active (league_id, is_active),
  CONSTRAINT fk_seasons_league FOREIGN KEY (league_id) REFERENCES leagues(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE teams (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  season_id INT UNSIGNED NOT NULL,
  name VARCHAR(80) NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_teams_season_name (season_id, name),
  CONSTRAINT fk_teams_season FOREIGN KEY (season_id) REFERENCES seasons(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE weeks (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  season_id INT UNSIGNED NOT NULL,
  week_number INT UNSIGNED NOT NULL,
  game_date DATE NOT NULL,
  lock_at DATETIME NOT NULL,
  is_published TINYINT(1) NOT NULL DEFAULT 1,
  notes VARCHAR(255) NULL,
  UNIQUE KEY uq_weeks_season_number (season_id, week_number),
  CONSTRAINT fk_weeks_season FOREIGN KEY (season_id) REFERENCES seasons(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE games (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  week_id INT UNSIGNED NOT NULL,
  slot INT UNSIGNED NOT NULL,
  location VARCHAR(80) NULL,
  home_team_id INT UNSIGNED NOT NULL,
  away_team_id INT UNSIGNED NOT NULL,
  home_score INT NULL,
  away_score INT NULL,
  status ENUM('scheduled','final') NOT NULL DEFAULT 'scheduled',
  UNIQUE KEY uq_games_week_slot (week_id, slot),
  KEY idx_games_week (week_id),
  CONSTRAINT fk_games_week FOREIGN KEY (week_id) REFERENCES weeks(id) ON DELETE CASCADE,
  CONSTRAINT fk_games_home FOREIGN KEY (home_team_id) REFERENCES teams(id) ON DELETE CASCADE,
  CONSTRAINT fk_games_away FOREIGN KEY (away_team_id) REFERENCES teams(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE picks (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  game_id INT UNSIGNED NOT NULL,
  picked_team_id INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_picks_user_game (user_id, game_id),
  KEY idx_picks_game (game_id),
  CONSTRAINT fk_picks_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_picks_game FOREIGN KEY (game_id) REFERENCES games(id) ON DELETE CASCADE,
  CONSTRAINT fk_picks_team FOREIGN KEY (picked_team_id) REFERENCES teams(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Phase 4: the permanent record of a closed season. Written when a season is closed; read instead of the picks,
-- so it survives the pick trimming. A deleted account keeps its row (user_id becomes NULL: "Former member").
CREATE TABLE season_results (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  season_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NULL,
  member_name VARCHAR(120) NOT NULL,
  position INT UNSIGNED NOT NULL,
  rank_no INT UNSIGNED NOT NULL,
  correct INT UNSIGNED NOT NULL DEFAULT 0,
  weeks_counted INT UNSIGNED NOT NULL DEFAULT 0,
  perfect_weeks INT UNSIGNED NOT NULL DEFAULT 0,
  medal TINYINT UNSIGNED NOT NULL DEFAULT 0,
  KEY idx_results_season (season_id, position),
  CONSTRAINT fk_results_season FOREIGN KEY (season_id) REFERENCES seasons(id) ON DELETE CASCADE,
  CONSTRAINT fk_results_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE season_team_results (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  season_id INT UNSIGNED NOT NULL,
  team_name VARCHAR(120) NOT NULL,
  position INT UNSIGNED NOT NULL,
  played INT UNSIGNED NOT NULL DEFAULT 0,
  wins INT UNSIGNED NOT NULL DEFAULT 0,
  losses INT UNSIGNED NOT NULL DEFAULT 0,
  KEY idx_team_results_season (season_id, position),
  CONSTRAINT fk_team_results_season FOREIGN KEY (season_id) REFERENCES seasons(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Phase 4: a platform admin invites the first admin of a club by email. The link carries a random token
-- (only its hash is stored); claiming it creates the account if needed and grants the club role.
CREATE TABLE club_admin_invites (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  club_id INT UNSIGNED NOT NULL,
  email VARCHAR(190) NOT NULL,
  token_hash CHAR(64) NOT NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  UNIQUE KEY uq_cai_token (token_hash),
  KEY idx_cai_club (club_id),
  CONSTRAINT fk_cai_club FOREIGN KEY (club_id) REFERENCES clubs(id) ON DELETE CASCADE,
  CONSTRAINT fk_cai_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Phase 6: counters behind the sign-in and password-reset throttling (see src/ratelimit.php). The key is a hash,
-- so no email address or IP address is stored here. Old rows are swept by bin/retention.php.
CREATE TABLE rate_limits (
  bucket VARCHAR(40) NOT NULL,
  key_hash CHAR(64) NOT NULL,
  window_start DATETIME NOT NULL,
  hits INT UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (bucket, key_hash),
  KEY idx_rate_window (window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Settings, scoped: 'platform' (id 0), 'club' and 'league'. A lookup walks
-- league -> club -> platform (see src/settings.php). Existing databases: run db/MIGRATION_phase1_settings.sql.
CREATE TABLE settings (
  scope_type VARCHAR(10) NOT NULL DEFAULT 'platform',
  scope_id INT UNSIGNED NOT NULL DEFAULT 0,
  name VARCHAR(64) NOT NULL,
  value VARCHAR(255) NOT NULL,
  PRIMARY KEY (scope_type, scope_id, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Fresh installs store times in UTC from day one (existing sites switch with bin/migrate_phase1_utc.php).
INSERT INTO settings (scope_type, scope_id, name, value) VALUES ('platform', 0, 'time_utc', '1');

-- A fresh install starts with one club and league to rename. Existing sites get theirs from
-- bin/migrate_phase2_leagues.php.
INSERT INTO clubs (name, slug) VALUES ('My Curling Club', 'my-club');
INSERT INTO leagues (club_id, name, slug) VALUES (1, 'My League', 'my-league');

-- Interest forms from the public landing page ("we would like to know more about Curl Pick for our club").
CREATE TABLE contact_requests (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  name VARCHAR(120) NOT NULL,
  club VARCHAR(160) NOT NULL DEFAULT '',
  email VARCHAR(190) NOT NULL,
  message TEXT NOT NULL,
  emailed TINYINT(1) NOT NULL DEFAULT 0,
  KEY idx_contact_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
