<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * The 12 canonical capabilities (CONTRACT §3). Every tool declares the
 * capability the Gate checks before any side effect.
 */
enum Capability: string
{
    case Read = 'wpos_seo_read';
    case Plan = 'wpos_seo_plan';
    case EditSeo = 'wpos_seo_edit_seo';
    case ManageRedirects = 'wpos_seo_manage_redirects';
    case ManageLinks = 'wpos_seo_manage_links';
    case SchemaWrite = 'wpos_seo_schema_write';
    case ApplyRobots = 'wpos_seo_apply_robots';
    case Bulk = 'wpos_seo_bulk';
    case Approve = 'wpos_seo_approve';
    case Rollback = 'wpos_seo_rollback';
    case Migrate = 'wpos_seo_migrate';
    case RenderAuthority = 'wpos_seo_render_authority';

    public static function tryFromWire(string $value): ?self
    {
        return self::tryFrom($value);
    }
}
