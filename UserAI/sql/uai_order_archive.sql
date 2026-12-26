CREATE TABLE /*_*/uai_order_archive (
  uaia_owner INT UNSIGNED NOT NULL,
  uaia_actor INT UNSIGNED NOT NULL,
  uaia_task VARBINARY(120) NOT NULL,
  uaia_archived BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (uaia_owner, uaia_actor, uaia_task)
) /*$wgDBTableOptions*/;
