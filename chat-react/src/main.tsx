import React from 'react';
import ReactDOM from 'react-dom/client';
import App from './App';
import './styles/globals.css';
import { installChunkReload } from './utils/chunkReload';
import { installConsoleCapture } from './services/consoleCapture';
import { setLanguage } from './i18n';
import { migrateLegacyStorageKeys } from './utils/legacyStorage';

// Pre-rename storage keys (wpcursor*) -> wpos*, before anything reads them.
migrateLegacyStorageKeys();
installChunkReload();
installConsoleCapture();

const root = document.getElementById('wpos-chat-root')
  || document.getElementById('wpchat-next-root');

if (root) {
  // Inject WordPress form element overrides BEFORE React renders anything.
  // This prevents the white textarea flash regardless of external CSS load state.
  const s = document.createElement('style');
  s.textContent = `
    #wpos-chat-root input:not([data-styled]), #wpos-chat-root textarea:not([data-styled]),
    #wpos-chat-root select:not([data-styled]), #wpos-chat-root button:not([data-styled]),
    #wpchat-next-root input:not([data-styled]), #wpchat-next-root textarea:not([data-styled]),
    #wpchat-next-root select:not([data-styled]), #wpchat-next-root button:not([data-styled]) {
      background: none !important;
      background-color: transparent !important;
      border: none !important;
      box-shadow: none !important;
      outline: none !important;
      color: inherit !important;
      -webkit-appearance: none !important;
      appearance: none !important;
    }
  `;
  document.head.appendChild(s);

  // Load the UI language before the first paint so a translated install never
  // flashes English. English is bundled, so the default path is synchronous;
  // any other catalog is one small chunk. A failed load still renders (in
  // English) rather than leaving a blank screen.
  const cfg = window.wposConfig ?? window.wpchatNext;
  const render = () => ReactDOM.createRoot(root).render(
    <React.StrictMode>
      <App />
    </React.StrictMode>
  );
  setLanguage(cfg?.uiLanguage || 'en').then(render, render);
}
