// Shared attachment file-type detection.
//
// Browsers are unreliable about the MIME type they attach to a File — fonts in
// particular are frequently reported with an empty type or a generic
// `application/octet-stream`, so a MIME-only check misclassifies a real .ttf/
// .otf as a plain "other" file. That produced the wrong icon in the chat
// attachment strip and a blank tile in the gallery modal. Detection here falls
// back to the filename extension whenever the MIME is missing or unhelpful.

function extOf(name: string | undefined): string {
  if (!name) return '';
  const dot = name.lastIndexOf('.');
  return dot >= 0 ? name.slice(dot + 1).toLowerCase() : '';
}

const FONT_EXTENSIONS = new Set(['ttf', 'otf', 'woff', 'woff2', 'eot', 'ttc', 'pfb', 'pfa']);

/** True for any font upload — recognised by MIME prefix OR font extension. */
export function isFontFile(name: string | undefined, type: string | undefined): boolean {
  if (type && (type.startsWith('font/') || type.startsWith('application/font-')
    || type.startsWith('application/x-font-') || type === 'application/vnd.ms-fontobject')) {
    return true;
  }
  return FONT_EXTENSIONS.has(extOf(name));
}

// Code / source files — mirrors MediaGalleryPanel's CODE_RE (the extensions the
// Files panel treats as code and hides from every tab). Attachment upload
// rejects these outright with a "code files aren't allowed" notice instead of
// silently accepting a file that then shows up in no tab at all.
const CODE_FILE_RE = /\.(js|jsx|ts|tsx|mjs|cjs|css|scss|sass|less|html?|xml|ya?ml|json|toml|ini|conf|env|sh|bash|zsh|fish|py|rb|go|rs|java|c|cpp|cc|cxx|h|hpp|php|sql|graphql|gql|vue|svelte|astro|swift|kt|kts|dart|lua|pl|r|jl|ex|exs|erl|hs|clj|cljs|elm|fs|fsx|nim|zig|sol|map|lock|gitignore|gitattributes|editorconfig|dockerfile|makefile)$/i;
// Extensionless build/config files that are still code — a bare "Dockerfile" /
// "Makefile" has no dot for CODE_FILE_RE to anchor on.
const CODE_FILE_NAMES = new Set(['dockerfile', 'makefile']);

/** True for source/code files — the ones the Files panel hides as code.
 *  Filename-based (extension or well-known extensionless name); the browser's
 *  MIME for source text is too unreliable to key on. */
export function isCodeFile(name: string | undefined): boolean {
  if (!name) return false;
  if (CODE_FILE_RE.test(name)) return true;
  return CODE_FILE_NAMES.has(name.toLowerCase());
}
