/* Which files the composer accepts. Kept out of ChatInput.tsx on purpose: a component file that also exports a plain
   value cannot be hot-replaced, so every edit to the prompt box reloaded the whole page in dev. */

export const ALLOWED_EXTENSIONS = [
  // images / media (normally matched by MIME prefix; listed for the
  // accept attr and for drag-dropped files with a missing MIME type)
  '.png', '.jpg', '.jpeg', '.jfif', '.gif', '.webp', '.svg',
  '.mp4', '.mov', '.webm', '.mkv', '.mp3', '.m4a', '.ogg', '.wav',
  // fonts — custom font uploads (kanban #859)
  '.woff', '.woff2', '.ttf', '.otf', '.eot',
  // archives / documents / spreadsheets
  '.zip', '.pdf', '.doc', '.docx', '.txt', '.md', '.json', '.csv',
  '.xlsx', '.xls', '.ods', '.xlsb',
  // code / text (backend TEXT_EXTENSIONS)
  '.js', '.mjs', '.cjs', '.ts', '.tsx', '.jsx', '.py', '.php',
  '.html', '.htm', '.css', '.scss', '.sass', '.less', '.xml',
  '.yaml', '.yml', '.sql', '.sh', '.bash', '.zsh', '.vue', '.svelte',
  '.go', '.rs', '.rb', '.java', '.kt', '.swift',
  '.c', '.cpp', '.h', '.hpp', '.cs', '.conf', '.ini', '.cfg', '.log',
];

/** accept attr for the hidden file input: MIME wildcards keep every
 * image/video/audio variant visible; extensions cover the rest, .zip
 * included. Zips are extracted server-side by the hardened path (backend
 * utils/secureZip: validated, sandboxed, media-only). */
export const FILE_ACCEPT_ATTR = ['image/*', 'video/*', 'audio/*', ...ALLOWED_EXTENSIONS].join(',');
