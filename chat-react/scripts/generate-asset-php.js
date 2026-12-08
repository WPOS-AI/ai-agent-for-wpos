/**
 * Generate chat.asset.php for WordPress compatibility.
 * This mimics the output format of @wordpress/scripts.
 */
import { createHash } from 'crypto';
import { readFileSync, writeFileSync } from 'fs';
import { resolve, dirname } from 'path';
import { fileURLToPath } from 'url';

const __dirname = dirname(fileURLToPath(import.meta.url));
const outDir = resolve(__dirname, '../../assets/chat-react');

// Compute a content hash over BOTH the built JS and CSS. Hashing JS alone
// meant a CSS-only change (e.g. a light-mode fix in globals.css) produced the
// same version, so WordPress served the old cached chat.css and the fix never
// reached the browser. Include chat.css so CSS-only changes bust the cache too.
const jsContent = readFileSync(resolve(outDir, 'chat.js'));
let cssContent = Buffer.alloc(0);
try { cssContent = readFileSync(resolve(outDir, 'chat.css')); } catch { /* css optional */ }
const hash = createHash('md5').update(jsContent).update(cssContent).digest('hex').slice(0, 20);

// React is not in the bundle: vite.config.ts (wordpressReact) maps it to the
// copies WordPress core registers, so they must print before chat.js.
// wp-element supplies createRoot (react-dom/client).
const dependencies = ['react', 'react-dom', 'react-jsx-runtime', 'wp-element'];
const assetPhp = `<?php return array('dependencies' => array(${dependencies.map((d) => `'${d}'`).join(', ')}), 'version' => '${hash}');
`;

writeFileSync(resolve(outDir, 'chat.asset.php'), assetPhp);
console.log(`Generated chat.asset.php (version: ${hash})`);
