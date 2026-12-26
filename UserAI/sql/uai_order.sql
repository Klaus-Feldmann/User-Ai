CREATE TABLE /*_*/uai_order (
  uaio_id BIGINT UNSIGNED NOT NULL,
  uaio_actor INT UNSIGNED NOT NULL,
  uaio_owner INT UNSIGNED NOT NULL,
  uaio_task VARBINARY(120) NOT NULL,
  uaio_state VARBINARY(24) NOT NULL,
  uaio_draft MEDIUMBLOB NOT NULL,
  uaio_review VARBINARY(36) NOT NULL,
  uaio_plan MEDIUMBLOB NOT NULL,
  uaio_checkpoint MEDIUMBLOB NOT NULL,
  uaio_results MEDIUMBLOB NOT NULL,
  uaio_next INT UNSIGNED NOT NULL DEFAULT 0,
  uaio_updated BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (uaio_actor, uaio_id)
) /*$wgDBTableOptions*/;
CREATE INDEX /*i*/uaio_active ON /*_*/uai_order (uaio_actor, uaio_state);
