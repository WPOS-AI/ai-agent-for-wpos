<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * Read-only DDL for the four WPOS SEO tables (CONTRACT §2 — authoritative).
 *
 * The journal `wpos_seo_facts` is truth; `wpos_seo_state` and `wpos_seo_render` are
 * projections rebuilt from it; `wpos_seo_redirects` is a standalone domain table.
 *
 * Frozen by the kernel: M1 (Journal & projections) USES these strings via
 * dbDelta() — it does NOT redefine them. Substitute `{prefix}` with
 * `$wpdb->prefix . 'wpos_seo_'`'s base (the literal `{$wpdb->prefix}` value) before
 * running. SCHEMA_VERSION bumps only via a spec revision.
 */
final class Schema
{
    public const SCHEMA_VERSION = 1;

    public const TABLE_FACTS = 'wpos_seo_facts';
    public const TABLE_STATE = 'wpos_seo_state';
    public const TABLE_RENDER = 'wpos_seo_render';
    public const TABLE_REDIRECTS = 'wpos_seo_redirects';

    /** TRUTH: append-only fact journal. */
    public const DDL_FACTS = <<<'SQL'
CREATE TABLE {prefix}wpos_seo_facts (
  fact_id        BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  event_ulid     CHAR(26)     NOT NULL,
  subject_urn    VARCHAR(191) NOT NULL,
  stream_version INT UNSIGNED NOT NULL,
  field_id       VARCHAR(64)  NOT NULL,
  intent         ENUM('set','clear','inherit') NOT NULL,
  value_json     LONGTEXT     NULL,
  prev_json      LONGTEXT     NULL,
  value_hash     CHAR(64)     NOT NULL,
  approval_state ENUM('auto','pending','approved','rejected','expired','superseded') NOT NULL,
  provenance     LONGTEXT     NOT NULL,
  run_id         CHAR(26)     NULL,
  plan_id        VARCHAR(255) NULL,
  schema_version SMALLINT     NOT NULL,
  superseded_by  BIGINT UNSIGNED NULL,
  created_at     DATETIME(6)  NOT NULL,
  PRIMARY KEY  (fact_id),
  UNIQUE KEY uq_event (event_ulid),
  UNIQUE KEY uq_stream_version (subject_urn, stream_version),
  KEY k_subject_field (subject_urn, field_id),
  KEY k_approval (approval_state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
SQL;

    /** PROJECTION: current materialized state. */
    public const DDL_STATE = <<<'SQL'
CREATE TABLE {prefix}wpos_seo_state (
  subject_urn   VARCHAR(191) NOT NULL,
  field_id      VARCHAR(64)  NOT NULL,
  intent        ENUM('set','clear','inherit') NOT NULL,
  value_json    LONGTEXT     NULL,
  value_hash    CHAR(64)     NOT NULL,
  set_by_kind   ENUM('human','agent','system','import') NOT NULL,
  confidence    TINYINT UNSIGNED NULL,
  head_fact_id  BIGINT UNSIGNED NOT NULL,
  stream_version INT UNSIGNED NOT NULL,
  updated_at    DATETIME(6)  NOT NULL,
  PRIMARY KEY  (subject_urn, field_id),
  KEY k_head (head_fact_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
SQL;

    /** PROJECTION: frozen render head. */
    public const DDL_RENDER = <<<'SQL'
CREATE TABLE {prefix}wpos_seo_render (
  subject_urn  VARCHAR(191) NOT NULL,
  render_html  LONGTEXT     NOT NULL,
  json_ld      LONGTEXT     NULL,
  render_hash  CHAR(64)     NOT NULL,
  doc_hash     CHAR(64)     NOT NULL,
  rendered_at  DATETIME(6)  NOT NULL,
  PRIMARY KEY  (subject_urn)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
SQL;

    /** Domain: redirects (own table; not facts). */
    public const DDL_REDIRECTS = <<<'SQL'
CREATE TABLE {prefix}wpos_seo_redirects (
  redirect_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  source_urn  VARCHAR(191) NOT NULL,
  target      VARCHAR(2048) NOT NULL,
  status_code SMALLINT NOT NULL DEFAULT 301,
  is_regex    TINYINT(1) NOT NULL DEFAULT 0,
  is_active   TINYINT(1) NOT NULL DEFAULT 1,
  provenance  LONGTEXT NOT NULL,
  created_at  DATETIME(6) NOT NULL,
  PRIMARY KEY  (redirect_id),
  KEY k_source (source_urn)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
SQL;

    /**
     * All four DDL strings, in dependency-safe creation order.
     *
     * @return array<string, string> table-base-name => DDL
     */
    public static function all(): array
    {
        return [
            self::TABLE_FACTS => self::DDL_FACTS,
            self::TABLE_STATE => self::DDL_STATE,
            self::TABLE_RENDER => self::DDL_RENDER,
            self::TABLE_REDIRECTS => self::DDL_REDIRECTS,
        ];
    }
}
