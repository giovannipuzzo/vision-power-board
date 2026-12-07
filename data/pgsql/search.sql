CREATE INDEX IF NOT EXISTS rb_ft_title ON rb_topics USING GIN (to_tsvector('simple', title));
CREATE INDEX IF NOT EXISTS rb_ft_body ON rb_posts USING GIN (to_tsvector('simple', body));
