CREATE TABLE IF NOT EXISTS rb_follows (
  member_id INT UNSIGNED NOT NULL,
  topic_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (member_id,topic_id),
  FOREIGN KEY (member_id) REFERENCES rb_members(id),
  FOREIGN KEY (topic_id) REFERENCES rb_topics(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS rb_reports (
  id INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
  post_id BIGINT UNSIGNED NOT NULL,
  reporter_id INT UNSIGNED NOT NULL,
  reason VARCHAR(500) NOT NULL,
  created_at DATETIME NOT NULL,
  handled_by INT UNSIGNED NULL,
  handled_at DATETIME NULL,
  UNIQUE KEY (post_id,reporter_id),
  INDEX (handled_at,id),
  FOREIGN KEY (post_id) REFERENCES rb_posts(id),
  FOREIGN KEY (reporter_id) REFERENCES rb_members(id),
  FOREIGN KEY (handled_by) REFERENCES rb_members(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS rb_admin_log (
  id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
  actor_id INT UNSIGNED NOT NULL,
  detail VARCHAR(400) NOT NULL,
  created_at DATETIME NOT NULL,
  FOREIGN KEY (actor_id) REFERENCES rb_members(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS rb_poll_options (
  id INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
  topic_id INT UNSIGNED NOT NULL,
  label VARCHAR(100) NOT NULL,
  UNIQUE KEY (topic_id,id),
  FOREIGN KEY (topic_id) REFERENCES rb_topics(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS rb_votes (
  topic_id INT UNSIGNED NOT NULL,
  member_id INT UNSIGNED NOT NULL,
  option_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (topic_id,member_id),
  FOREIGN KEY (topic_id,option_id) REFERENCES rb_poll_options(topic_id,id),
  FOREIGN KEY (member_id) REFERENCES rb_members(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
