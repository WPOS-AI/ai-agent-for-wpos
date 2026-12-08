# Safety and billing

## Three gates on every call

1. The site is licensed and agents are allowed on it: for a token minted on this site, the
   site's MCP switch is on; for an account-wide (fleet) token, the site has not blocked
   account-wide agents or paused all agents. Otherwise the call is refused.
2. Your token is live and its **scope** covers the call. `read` fetches; `write` changes
   content, media, builder elements and SEO; `admin` adds users, options, code, plugins and
   themes, and raw file/database access. A refusal names the scope that would have worked; the
   only fix is a wider token. Ask the site administrator, or the account owner for an
   account-wide token, to contact WPOS support. Token-management screens are currently hidden.
3. Each `tools/call` **that runs** spends **one WPOS credit** from the account, and the account
   is confirmed active first. A tool that runs and reports its own failure (a missing post, a
   rejected value) still ran and is billed. Free: `wpos_site_profile`, `wpos_guide`,
   `initialize`, `tools/list`, resources and prompts, and calls that never run (an unknown tool,
   a scope refusal, a walled-off route, a crash). Out of credits or a cancelled account come
   back as a JSON-RPC error with a plain sentence; stop and report it.

## Walled off, whatever the scope

Routes that manage the site's own WPOS licence, keys, handover, migrations and MCP tokens.
They are neither callable nor listed. Do not look for a way around; there is none by design.

## Destructive actions

- Permanent deletion (`force:true`, `wp_delete_media`, `wp_delete_user`, `wp_delete_option`), emptying an Elementor page (`el_push` with no elements, `el_apply` remove of everything, `el_discard`), and anything that changes many rows
  through `wp_run_php` or `wp_db_query`-informed edits: only when the request asks for exactly
  that. Otherwise trash, deactivate, or draft, and say what you chose.
- Before a bulk change, print what will change (count, a few examples) in your message.
- Every write you make is recorded with its previous value. If you break something, `wpos_undo_list` shows what a run changed and `wpos_undo_restore` puts it back (it refuses and shows a diff if the object changed since; `dry_run` first).
- Never change the site URL, permalink structure, active theme or the front page as a side
  effect of another task.

## Credits

Spend them like money. Plan the calls, batch reads with `per_page`, and avoid read-modify-write
loops on objects you already hold. A typical page build is 5–15 calls; an SEO pass on ten
pages is 30–40. Tell the user the approximate count for large jobs before starting.

## Privacy

Users, customers, orders and comments contain personal data. Read them only when the task
needs them, quote the minimum, and never copy them into content, options or external tools.
