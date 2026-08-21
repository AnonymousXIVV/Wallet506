-- Track silent admin edits on messages.
-- edited_at is set when an admin changes a message body.
-- It is intentionally NOT returned to the client endpoint — the client
-- always sees the current body with no indication that it was changed.
-- The admin list endpoint includes it so supervisors can see which
-- messages were modified and when.
ALTER TABLE messages ADD COLUMN edited_at TEXT DEFAULT NULL;
