/**
 * Fail the build if any chunk imports the entry (chat.js).
 *
 * WordPress loads the entry as `chat.js?ver=<hash>`. ES modules are keyed by
 * full URL, so a chunk importing `../chat.js` gets a second copy of the whole
 * app — a second React, a second root mounted over the first. vite.config.ts
 * keeps the entry a bare loader so this cannot happen; this check is what
 * notices if that ever stops being true.
 */
import { readdirSync, readFileSync } from 'fs';
import { resolve, dirname, join } from 'path';
import { fileURLToPath } from 'url';

/** Chunks (by name) whose code imports chat.js, statically or via import(). */
export function findEntryImports(chunks) {
  const re = /(?:from\s*|import\s*\(?\s*)["'](?:\.\.?\/)+chat\.js["']/;
  return chunks.filter((c) => re.test(c.code)).map((c) => c.name);
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  const assets = resolve(dirname(fileURLToPath(import.meta.url)), '../../assets/chat-react/assets');
  const chunks = readdirSync(assets)
    .filter((f) => /\.m?js$/.test(f))
    .map((f) => ({ name: f, code: readFileSync(join(assets, f), 'utf8') }));
  const bad = findEntryImports(chunks);
  if (bad.length) {
    console.error(`These chunks import chat.js, which would evaluate the app twice:\n  ${bad.join('\n  ')}`);
    process.exit(1);
  }
  console.log(`check-entry-imports: ${chunks.length} chunks, none import chat.js`);
}
