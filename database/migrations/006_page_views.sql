-- 006: privacy-first storefront traffic analytics.
-- Stores the page path, referring host, coarse device class and a salted
-- one-way hash of the IP address only. Raw IPs and personal data are never
-- written. Safe to run more than once.
CREATE TABLE IF NOT EXISTS page_views (
  id TEXT PRIMARY KEY,
  session_id TEXT,
  path TEXT NOT NULL,
  referrer_host TEXT,
  device TEXT,
  user_agent TEXT,
  ip_hash TEXT,
  is_bot INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS page_views_created_idx ON page_views (created_at);
CREATE INDEX IF NOT EXISTS page_views_path_idx ON page_views (path);
