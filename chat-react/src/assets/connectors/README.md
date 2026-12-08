# Connector logos

Drop an `.svg` here and the matching connector row picks it up. No import, no
registration — `SettingsPanel.tsx` globs this folder at build time, and a logo
found here beats the Composio catalog logo for that slug.

That precedence is the whole point. Composio carries catalog art for `stitch`
and `woocommerce`, so before this folder existed, changing a connector's icon
component updated the detail card and silently did nothing to the row.

## Naming

The filename is the key. Punctuation and case are ignored, and it's matched
against both the connector's `mcpId` and its display name, so any of these work:

| File | Matches |
|---|---|
| `google-stitch.svg` | name `Google Stitch` |
| `stitch.svg` | `mcpId: 'stitch'` |
| `woocommerce.svg` | `mcpId: 'woocommerce'` |

## What's here

- `google-stitch.svg`, `woocommerce.svg`: Figma brand tiles (below).
- `digitalocean.svg`: DigitalOcean's own logo mark in its brand blue (`#0080FF`),
  exactly as published (Simple Icons), unedited. It exists because the favicon
  every other hosting row uses is a solid BLACK mark for DigitalOcean, which
  disappears on the dark tile. Hosting rows match it by provider id
  (`digitalocean`).

The two Figma files are Shahmir's exports: a 512×512 rounded tile
(`rx="50"`) wrapping a bitmap — JPEG for Woo; Stitch's 400 px PNG was
re-encoded as a 160 px WebP (about 3 KB instead of 112 KB, still over 4x the
35 px row size) to keep the WordPress.org zip under its 10 MB cap. They are
brand *tiles*, not bare glyphs, which is why they carry a background.

An opaque background is fine here, and the reason is worth writing down so
nobody "fixes" it later: `ComposioToolkitIconStatic` renders every connector
mark at 35×35 on a `#1f1f1f` tile with `borderRadius: 6`. Every icon gets a
tile regardless — so a mark that brings its own just covers one that was
going to be drawn anyway. Verified by render at 16 / 24 / 35 / 64 / 128 / 256
on both light and dark: sharp at row size, consistent optical weight against
Jotform.

Size is not a bundle concern either. Vite's inline limit is 4 KB, so these are
emitted as separate hashed assets and fetched on demand — the Stitch
file added 0.4 KB to `chat.js` (just the URL string).

## Replacing one

Prefer a **true vector** export — paths, not an embedded bitmap. Open the file:
if it contains `<image ... xlink:href="data:image/png;base64,...">` then it's a
bitmap in an SVG wrapper. It works, but it won't gain detail above its native
400 px, and a JPEG payload can never be transparent (JPEG has no alpha channel)
should a future design need that.

From Figma: select the frame → Export → SVG, with **Outline text** on and
**image fills off**. Keep the artboard trimmed close to the mark — these sit at
35 px next to other glyphs, and extra dead margin makes a logo read smaller
than its neighbours.
