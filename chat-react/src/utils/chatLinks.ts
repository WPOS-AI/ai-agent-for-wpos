/**
 * Where a link in an assistant reply goes.
 *
 * A link on the user's own site opens in the right-panel page preview; anything
 * else is left to the browser (the anchor already carries target=_blank and
 * rel=noopener). "Own site" is decided by parsing the URL, not by a string
 * prefix: the old `href.startsWith(siteUrl) || href.startsWith('/')` check
 * missed relative links (`?page_id=42&preview=true`, the shape WordPress gives
 * an unpublished page), links that differ only by http/https or `www.`, and
 * links on the wp-admin host when the configured site URL is a different
 * address for the same install. It also took `//other.host/x` for a site path.
 */

const IMAGE_RE = /\.(png|jpe?g|gif|webp|svg|avif)$/i;

const bareHost = (host: string): string => host.toLowerCase().replace(/^www\./, '');

function originOf(url: string | undefined | null): URL | null {
  if (!url) return null;
  try {
    const u = new URL(url);
    return /^https?:$/.test(u.protocol) ? u : null;
  } catch {
    return null;
  }
}

/**
 * The URL to open in the page preview for `href`, or null when the link is not
 * a page on the user's own site (external host, non-http scheme, in-page
 * anchor, image file).
 *
 * @param siteUrl  the connected site's URL (wposConfig.siteUrl)
 * @param pageOrigin  the origin the plugin is running on (wp-admin of the same site)
 */
export function resolveSitePreviewUrl(href: string, siteUrl?: string | null, pageOrigin?: string | null): string | null {
  const raw = (href || '').trim();
  if (!raw || raw.startsWith('#')) return null;
  const site = originOf(siteUrl);
  const admin = originOf(pageOrigin);
  const base = site || admin;
  if (!base) return null;

  let u: URL;
  try {
    // Relative links resolve against the site's home, not wp-admin.
    u = new URL(raw, `${base.origin}${site ? site.pathname.replace(/\/?$/, '/') : '/'}`);
  } catch {
    return null;
  }
  if (!/^https?:$/.test(u.protocol)) return null;
  if (IMAGE_RE.test(u.pathname)) return null;

  // Same install = same host (ignoring www.) and port as the site or wp-admin.
  // The preview loads it on that known origin, so an http link on an https
  // site does not become a blocked mixed-content frame.
  const match = [site, admin].find((o) => o && bareHost(o.hostname) === bareHost(u.hostname) && o.port === u.port);
  if (!match) return null;
  return `${match.origin}${u.pathname}${u.search}${u.hash}`;
}
