CREATE TABLE IF NOT EXISTS rb_live_sessions (
    member_id BIGINT NOT NULL,
    session_key CHAR(64) NOT NULL,
    last_seen TIMESTAMP(6) NOT NULL,
    page_kind VARCHAR(12) NOT NULL DEFAULT 'other',
    page_id BIGINT NOT NULL DEFAULT 0,
    PRIMARY KEY (member_id,session_key),
    FOREIGN KEY (member_id) REFERENCES rb_members(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS rb_live_sessions_last_seen_idx ON rb_live_sessions (last_seen);
