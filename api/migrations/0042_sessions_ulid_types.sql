-- Migration 0042: Fix sessions / tracked_sessions FK columns from INTEGER to TEXT
--
-- Migration 0029 defined sessions.user_id, sessions.admin_id,
-- tracked_sessions.tracked_by_admin_id, and tracked_sessions.tracked_user_id
-- as INTEGER. Every other table in the schema uses TEXT ULIDs for user/admin IDs.
-- While SQLite's dynamic typing stores TEXT ULIDs in INTEGER columns without error,
-- the declared type mismatch causes confusion and can silently break typed queries
-- or ORM layers that rely on column affinity for type coercion.
--
-- This migration recreates both tables with TEXT for all ULID FK columns.
-- The INTEGER PRIMARY KEY AUTOINCREMENT column (id) is unchanged.
-- session_page_visits references sessions(id) which is unchanged, so no cascade needed.

PRAGMA foreign_keys = OFF;

-- ── sessions ─────────────────────────────────────────────────────────────────
CREATE TABLE sessions_new (
  id            INTEGER PRIMARY KEY AUTOINCREMENT,
  user_type     TEXT NOT NULL CHECK(user_type IN ('admin','client')),
  user_id       TEXT,                -- TEXT ULID — FK to users(id)
  admin_id      TEXT,                -- TEXT ULID — FK to admins(id)
  session_key   TEXT UNIQUE NOT NULL,
  ip            TEXT,
  user_agent    TEXT,
  country       TEXT,
  country_code  TEXT,
  city          TEXT,
  region        TEXT,
  lat           REAL,
  lon           REAL,
  logged_in_at  INTEGER NOT NULL DEFAULT (strftime('%s','now')),
  last_seen_at  INTEGER NOT NULL DEFAULT (strftime('%s','now')),
  logged_out_at INTEGER,
  current_page  TEXT               -- added by migration 0030
);

INSERT INTO sessions_new
  SELECT id, user_type, CAST(user_id AS TEXT), CAST(admin_id AS TEXT),
         session_key, ip, user_agent, country, country_code, city, region,
         lat, lon, logged_in_at, last_seen_at, logged_out_at, current_page
    FROM sessions;

DROP TABLE sessions;
ALTER TABLE sessions_new RENAME TO sessions;

CREATE INDEX IF NOT EXISTS idx_sess_admin  ON sessions(admin_id);
CREATE INDEX IF NOT EXISTS idx_sess_user   ON sessions(user_id);
CREATE INDEX IF NOT EXISTS idx_sess_active ON sessions(last_seen_at) WHERE logged_out_at IS NULL;
CREATE INDEX IF NOT EXISTS idx_sess_key    ON sessions(session_key);

-- ── tracked_sessions ─────────────────────────────────────────────────────────
CREATE TABLE tracked_sessions_new (
  id                  INTEGER PRIMARY KEY AUTOINCREMENT,
  tracked_by_admin_id TEXT NOT NULL,   -- TEXT ULID — FK to admins(id)
  user_type           TEXT NOT NULL CHECK(user_type IN ('admin','client')),
  tracked_user_id     TEXT NOT NULL,   -- TEXT ULID — FK to users or admins
  created_at          INTEGER NOT NULL DEFAULT (strftime('%s','now')),
  UNIQUE(tracked_by_admin_id, user_type, tracked_user_id)
);

INSERT INTO tracked_sessions_new
  SELECT id,
         CAST(tracked_by_admin_id AS TEXT),
         user_type,
         CAST(tracked_user_id AS TEXT),
         created_at
    FROM tracked_sessions;

DROP TABLE tracked_sessions;
ALTER TABLE tracked_sessions_new RENAME TO tracked_sessions;

CREATE INDEX IF NOT EXISTS idx_tracked_by ON tracked_sessions(tracked_by_admin_id);

PRAGMA foreign_keys = ON;

INSERT INTO schema_migrations (version, applied_at)
VALUES (42, strftime('%Y-%m-%dT%H:%M:%fZ', 'now'));
