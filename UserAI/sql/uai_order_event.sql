CREATE TABLE /*_*/uai_order_event (
  uaie_id BIGINT UNSIGNED NOT NULL PRIMARY KEY AUTO_INCREMENT,
  uaie_task VARBINARY(120) NOT NULL,
  uaie_user INT UNSIGNED NULL,
  uaie_action VARBINARY(255) NOT NULL,
  uaie_time BIGINT UNSIGNED NOT NULL
) /*$wgDBTableOptions*/;
CREATE INDEX /*i*/uaie_task ON /*_*/uai_order_event (uaie_task, uaie_id);
