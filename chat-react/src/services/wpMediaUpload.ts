import { REST_NS_V1_SUFFIX_RE } from '../constants/legacyProtocol';
/**
 * Direct upload into the WordPress media library.
 *
 * Deliberately NOT the wp.media modal: the caller wants a file dialog straight
 * to an uploaded URL, with no library browser in between. That also means the
 * ~200KB of wp.media JS never has to load.
 *
 * Posts to WP core's own `wp/v2/media` rather than the plugin's backend upload
 * route, so the file becomes a normal attachment in Media — visible, reusable
 * and deletable through the WordPress UI like anything else the user uploaded.
 */

/* Read the PHP-injected config directly. api.ts keeps its own private
   getConfig(); exporting that just to reach two fields would widen its API for
   no gain, and this tolerates either global name exactly as it does. */
const getConfig = () => window.wposConfig ?? window.wpchatNext;

export type UploadedMedia = {
  id: number;
  url: string;
  filename: string;
};

/** WP core media endpoint, derived from the plugin's own REST base. */
function mediaEndpoint(): string | null {
  const restUrl = getConfig()?.restUrl;
  if (!restUrl) return null;
  // restUrl is `<site>/wp-json/wpcursor/v1` — swap the namespace, keep the host
  // and whatever rest_url() decided the permalink shape is (plain or pretty).
  return restUrl.replace(REST_NS_V1_SUFFIX_RE, 'wp/v2/media');
}

/**
 * Upload one file and resolve with its public URL.
 *
 * Throws with a human-readable message on failure — the caller surfaces it
 * inline, so the user learns *why* (file too large, wrong type, no permission)
 * rather than watching the field silently not change.
 */
export async function uploadToMediaLibrary(file: File): Promise<UploadedMedia> {
  const endpoint = mediaEndpoint();
  const config = getConfig();
  if (!endpoint || !config) {
    throw new Error('WordPress REST API is not configured on this page.');
  }

  const body = new FormData();
  body.append('file', file, file.name);

  const response = await fetch(endpoint, {
    method: 'POST',
    // No Content-Type header on purpose: the browser has to set it so the
    // multipart boundary is included. Setting it by hand breaks the parse.
    headers: { 'X-WP-Nonce': config.nonce || '' },
    body,
    credentials: 'same-origin',
  });

  if (!response.ok) {
    const err = await response.json().catch(() => ({}));
    throw new Error(
      (err as { message?: string }).message
        || `Upload failed (${response.status}).`
    );
  }

  const json = await response.json() as {
    id?: number;
    source_url?: string;
    media_details?: { file?: string };
  };

  if (!json.source_url) {
    throw new Error('Upload succeeded but WordPress returned no file URL.');
  }

  return {
    id: Number(json.id) || 0,
    url: json.source_url,
    filename: json.media_details?.file || file.name,
  };
}
