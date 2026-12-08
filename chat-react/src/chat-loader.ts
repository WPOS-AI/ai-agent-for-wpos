/* The file WordPress enqueues as chat.js. Its only job is to load the app,
   which lives in a hashed chunk so lazy chunks can import shared code without
   naming chat.js; see the rollupOptions comment in vite.config.ts. */
import('./main');
