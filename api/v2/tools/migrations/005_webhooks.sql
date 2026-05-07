-- 005_webhooks.sql
-- Sales-only tables for webhook subscriptions and durable delivery log.
-- All schemas are portable to Cloudflare D1 (SQLite) with minimal changes
-- (DROP `ENGINE=`, replace ENUM with TEXT CHECK).

CREATE TABLE IF NOT EXISTS sales_webhooks (
    id                    INT UNSIGNED NOT NULL AUTO_INCREMENT,
    crm_user_id           INT UNSIGNED NOT NULL,
    url                   VARCHAR(500) NOT NULL,
    secret                VARCHAR(120) NOT NULL,
    events_json           TEXT         NOT NULL,
    description           VARCHAR(200) NOT NULL DEFAULT '',
    active                TINYINT      NOT NULL DEFAULT 1,
    created_at            INT UNSIGNED NOT NULL,
    last_delivery_ts      INT UNSIGNED DEFAULT NULL,
    last_delivery_status  SMALLINT     DEFAULT NULL,
    PRIMARY KEY (id),
    KEY idx_sales_webhooks_user (crm_user_id, active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sales_webhook_deliveries (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    webhook_id          INT UNSIGNED    NOT NULL,
    event               VARCHAR(60)     NOT NULL,
    payload_json        MEDIUMTEXT      NOT NULL,
    status              ENUM('pending','delivered','failed') NOT NULL DEFAULT 'pending',
    attempts            INT UNSIGNED    NOT NULL DEFAULT 0,
    next_retry_at       INT UNSIGNED    NOT NULL,
    last_response_code  SMALLINT        DEFAULT NULL,
    last_response_body  TEXT            DEFAULT NULL,
    created_at          INT UNSIGNED    NOT NULL,
    delivered_at        INT UNSIGNED    DEFAULT NULL,
    PRIMARY KEY (id),
    KEY idx_sales_wh_dispatch (status, next_retry_at),
    KEY idx_sales_wh_webhook  (webhook_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
