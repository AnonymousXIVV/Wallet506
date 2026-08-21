-- Migration 0052: order leverage and explicit risk settings.

ALTER TABLE orders ADD COLUMN leverage REAL NOT NULL DEFAULT 1;
ALTER TABLE orders ADD COLUMN margin_required_minor INTEGER NOT NULL DEFAULT 0;

INSERT INTO schema_migrations (version, applied_at)
VALUES (52, strftime('%Y-%m-%dT%H:%M:%fZ', 'now'));