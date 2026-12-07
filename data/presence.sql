CREATE TABLE IF NOT EXISTS rb_live_sessions (
    member_id INT UNSIGNED NOT NULL,
    session_key CHAR(64) CHARACTER SET ascii NOT NULL,
    last_seen DATETIME(6) NOT NULL,
    page_kind VARCHAR(12) NOT NULL DEFAULT 'other',
    page_id INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (member_id,session_key),
    INDEX (last_seen),
    FOREIGN KEY (member_id) REFERENCES rb_members(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
