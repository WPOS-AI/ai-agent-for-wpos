# AI Agent for WPOS

Source code of **AI Agent for WPOS**, the free WordPress plugin published on WordPress.org.

AI Agent for WPOS adds a chat screen to wp-admin. You describe what you want, and the agent builds pages and sections, edits content, sets up SEO and checks the result, in the block editor (Gutenberg) or Elementor. The AI runs on the WPOS service (https://wpos.ai); the SEO engine, undo, JS/CSS snippets and diagnostics run on your site without an account.

- Plugin page: https://wordpress.org/plugins/ai-agent-for-wpos/
- Pricing: https://wpos.ai/pricing/
- Support: https://wpos.ai/contact-us/

## What is in this repository

This repository mirrors each release of the plugin as it ships on WordPress.org, plus the human-readable source of everything that ships compiled:

| Path | What it is |
|---|---|
| `ai-agent-for-wpos.php`, `src/`, `views/`, `templates/`, `migrations/` | The plugin's PHP. It is not compiled; what you see is what runs. |
| `chat-react/` | TypeScript/React source of the chat screen, compiled into `assets/chat-react/`. |
| `assets/chat-react/` | The compiled chat screen, exactly as shipped. |
| `assets/frontend/css/widget-utilities.css` | Compiled from `chat-react/src/styles/widget-utilities.css`. |
| `vendor/` | Composer dependencies, as shipped. |

## Building the chat screen

Requirements: Node.js 20 or later, PHP 8.1 or later.

```sh
cd chat-react
npm ci
npm run build              # writes ../assets/chat-react/
npm run build:widget-css   # writes ../assets/frontend/css/widget-utilities.css
```

The build is reproducible: `assets/chat-react/chat.asset.php` records a content hash, and a clean build of a release tag produces the same hash.

## Third-party libraries

All bundled libraries are GPL-compatible. React comes from WordPress itself. The full list, with licences, is in the "Which third-party libraries are bundled?" entry of `readme.txt`.

## Licence

GPLv2 or later. See `LICENSE`.

## Contributing and security

Bug reports are welcome in the plugin's WordPress.org support forum or through https://wpos.ai/contact-us/. Please report security issues privately through the same contact page, not in a public issue.
