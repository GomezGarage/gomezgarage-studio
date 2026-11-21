-- Timestamped aggregate pageview events enable exact rolling 24-hour reporting.
-- No IP, cookie, account, user-agent, or visitor identifier is retained.
CREATE TABLE IF NOT EXISTS page_view_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  page_type ENUM('catalog','product') NOT NULL,
  product_id INT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_page_view_events_type_time (page_type, created_at),
  KEY idx_page_view_events_product_time (product_id, created_at),
  CONSTRAINT fk_page_view_events_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Do not compare a partial pre-install window with a complete current window.
CREATE TABLE IF NOT EXISTS page_view_tracking_state (
  id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
  enabled_at DATETIME NOT NULL,
  CONSTRAINT chk_page_view_tracking_state_singleton CHECK (id = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO page_view_tracking_state(id, enabled_at) VALUES (1, UTC_TIMESTAMP());
