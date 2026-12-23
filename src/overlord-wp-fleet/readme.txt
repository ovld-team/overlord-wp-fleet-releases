=== Overlord WP Fleet ===
Contributors: overlordteam
Tags: ai, mcp, security, smtp, gutenberg
Requires at least: 6.0
Tested up to: 7.0
Requires PHP: 8.3
Stable tag: 2.3.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Signed, tiered remote management for WordPress with free SMTP, email templates, Gutenberg tools and security tools.

== Security model (read before pairing) ==

* Every request to this site is signed with Ed25519 by the master you paired with, carries a timestamp and a one-time nonce, and is rejected if the signature, the clock window (60 seconds) or the nonce is wrong. Replays are rejected. Responses are signed too.
* There is no shared token, no password and no IP allowlist. A leaked database cannot sign requests: the site's private key is encrypted with a key derived from wp-config.php salts. The plugin refuses to create keys when the salts are missing or default.
* Pairing needs a one-time code from the Fleet panel, plus a master key fingerprint you paste with it. You see exactly what is sent (a consent screen) before it goes out. Re-pairing a paired site is refused: you must Unpair here AND revoke it in the master.
* A tier cap that you control limits what the master can do, whatever it asks for. You approve it once, on the pairing consent screen, which states the tier being granted; you can lower it, open or close a timed god window, or unpair in Overlord Fleet > Settings at any time:
  * T0 read only
  * T1 safe edits (content, media, SEO fields) and the PHP error log. Every change is a two-step confirm: the first call only returns a plan and a short-lived token, the second call with that token applies it.
  * T2 structural: deactivate or delete plugins and themes (never the legacy wp-mcp-bridge plugin, see Uninstall), users, options, search-replace, cron, cache purge
  * T3 full control, no limit: ZIP uploads and plugin or theme install and activate (they run uploaded PHP), raw SQL, read, write and delete any file (including PHP, mu-plugins and this plugin's own folder), replace or delete this plugin, administrator login links. The one thing T3 can still not do is delete or change the `mcp_bridge_service` account, because WordPress deletes everything a user authored when that user is deleted.
* After pairing the cap equals the tier you approved on the consent screen (a pairing without a tier gives T1). There is an optional timed god window (1 to 1440 minutes). The master may lower the cap remotely and raise it back up to the tier you approved; it can go higher only when a person asked for it and confirmed it in the master. Once you set the cap in wp-admin your choice is final: the master can lower it but never raise it above that. Automatic updates are a separate setting that only wp-admin can change.
* Nothing is sent anywhere until you pair. After pairing the plugin sends a signed heartbeat (site facts and the plugin and theme list) every 6 hours to the master or relay you configured, and nothing else.
* Automatic updates and Fleet rollouts come only from the signed release index on GitHub: such a package is installed only if its Ed25519 signature verifies against a key pinned in the plugin, and it must be newer than the installed version. The one exception is effective tier T3: the master can also replace the plugin with any ZIP (no signature check; version 2.0.6 or newer, no uninstall.php that deletes users or posts, and only when the human asked for it). Since 2.0.8 this plugin (and only this plugin) updates itself automatically; an admin can turn that off in wp-admin, and nothing can change that setting remotely. "Check now" on the settings page only reads the signed index.

The plugin keeps an administrator account named `mcp_bridge_service` that verified, tier-authorised requests run as for the duration of that one request, so WordPress capability checks behave like a logged-in administrator. The account is listed under Users. Nobody can log in with it: login, application passwords and password reset are refused, and its address is on a domain that cannot receive mail.

== Description ==

Overlord WP Fleet lets an AI agent or a fleet panel manage a WordPress site through a signed, tier-limited REST API. Nothing is accepted until you pair the site, and you decide how much the master may do.

**What the master can do (by tier)**

* Content and media: posts, pages, terms, menus, media upload, rename and regenerate; Elementor, Gutenberg and WPBakery page apply; Yoast SEO fields and redirects.
* Structure: plugins and themes (list, deactivate, delete; install and activate at T3), users, options, search-replace, cron, cache purge, database tools, file read and write, backups, site clone and migration.
* Operations: updates status, PHP error logs, a fatal-error drop-in, signed self-update of this plugin.
* Gutenberg tools: parse block markup, validate it against the block types registered on the site, list block patterns, insert blocks into a post.
* Mail: SMTP settings with an encrypted password that is never shown, a test mail, and an email template manager with preview and test send.
* AI agent connect: the AI agent page and a read-only tool show the MCP URL and ready-to-paste snippets for Claude Code, Cursor and other MCP clients. No stored secret is shown.

**In wp-admin: the Overlord Fleet menu**

Everything below also works from wp-admin, for administrators (manage_options), without the master:

* Dashboard: pairing status, site id, tier cap, last heartbeat, plugin version and latest signed release, a live security summary, SMTP status, and links to this site in your Fleet panel.
* SMTP: server, port, encryption, login, From address, and a test email. The password field is write-only.
* Email templates: create, edit, delete, preview (in a sandboxed frame) and send a test with placeholder values.
* Security: the audit, the core file check (only when you press the button), hardening switches and the failed-login lockout.
* Gutenberg: the registered block patterns and a block markup validator.
* AI agent: MCP connect snippets and, on a paired site, site agent keys: tokens that work for this site only, up to the tier you choose (never above the site cap). A new key's token is shown once and is not stored on the site.
* Settings: connection, pairing, tier cap, god window, unpair, updates and the request log. The old Settings > Overlord WP Fleet address still works and opens this page.

**Free security tools (no account, no subscription)**

* Security audit: WordPress and PHP versions, debug flags, XML-RPC, file editor, a user named admin, salts, file permissions, https, outdated plugins.
* Core file integrity check against the official api.wordpress.org checksums.
* One-call hardening: disable XML-RPC and the file editor, hide user names from visitors, send security headers.
* Failed-login lockout per IP address and user name.

Connection modes: local (an agent on your own machine), remote (the master calls your site and your site calls the master), direct, and proxy (your site reaches the master only through a relay you host).

REST namespace: `/wp-json/ovp/v1/`. Every route verifies the signed envelope and the tier.

== Frequently Asked Questions ==

= Does it work without a master? =

The plugin is inert until you pair it: no signed request is accepted and nothing is sent. The security, SMTP, email template and Gutenberg pages in the Overlord Fleet menu work without pairing. The master (or a local agent) needs a paired site, and so do site agent keys.

= Is the SMTP password safe? =

It is stored encrypted with a key derived from your wp-config.php salts, in its own option, and no route, page, log line or error message returns it. The SMTP page never fills the password field: leave it empty to keep the stored one. If your salts are missing or default the plugin refuses to store it.

= How do I connect Claude Code or Cursor? =

Open Overlord Fleet > AI agent. On a paired site, create a site agent key there: the token is shown once, with the Claude Code and Cursor snippets already filled in, and it works for this site only. Or create a personal API token in the Fleet panel and paste it in place of YOUR_FLEET_API_TOKEN in the snippet. The agent talks to the master, never to this site directly.

= What can the master change on my site? =

Only what your tier cap allows. T0 reads, T1 edits content after a two-step confirmation, T2 changes structure (plugins, users, options, mail, hardening), T3 has no limit. Lower the cap in wp-admin at any time.

= Does hardening break anything? =

Disabling XML-RPC stops the WordPress mobile app, Jetpack and pingbacks. The X-Frame-Options header stops other sites from framing yours. Every setting can be switched back.

= Does the plugin send data to third parties? =

Three things, all described in the security section above. The core file check contacts api.wordpress.org, only when you run it. After pairing, a signed heartbeat goes to the master or relay you configured. By default (Overlord Fleet > Settings can turn it off) the plugin reads the signed release index on GitHub to update itself.

== Installation ==

1. Upload and activate the plugin.
2. Overlord Fleet > Settings (in the wp-admin menu): choose the mode and enter the master (or relay) URL, save.
3. In the Fleet panel, add the site and copy the pairing string. Paste it into the plugin, review, approve.
4. Check the tier on the consent screen before you approve; it is the cap from then on. Lower it here whenever you want.

== Upgrading from 1.x (Overlord Team Management interface) ==

Plugin folder and slug changed (`overlord-wp-fleet`), so WordPress treats this as a new plugin. Both plugins can be active at the same time (every class and constant here is `Ovp_*` / `OVP_*`, the old ones are `MCP_Bridge_*` / `WP_MCP_BRIDGE_*`), so a site can stay controlled by the old bridge while it is migrated. While the old plugin is active this plugin leaves its token, hop and enroll options and its drop-in files alone.

Manual migration: activate this plugin, pair it in Overlord Fleet > Settings, then deactivate and delete the old one. If the old plugin is not active, its bearer token, hop token and enroll state are deleted on first load, the old out-of-band hash files are removed, the old `mcp-bridge/v1` API answers 410, and the settings page asks you to pair. The emergency out-of-band endpoint of 1.x is disabled in 2.0.

Unattended migration (autopair): a master that already manages the site installs this plugin and stores ONE option, `ovp_autopair`, as a JSON string or array `{code, fp, master_url, expires, mode?, relay_url?, relay_token?}`. The pairing string parts are the usual one-time code and master fingerprint; `expires` is a Unix time at most 15 minutes ahead. On plugin activation, and on wp-admin requests at most once a minute, the option is consumed: it is deleted first (so it is one-shot, whatever happens), then the normal pairing runs with consent implied. Writing that option already needs administrator-level access to the site, so the consent screen is skipped; the fingerprint pin, proof of possession and master signature checks are unchanged, and a paired site is never re-bound. The code is never stored or logged; the outcome (without secrets) shows in the settings page status panel. Pairing never touches the old plugin: it keeps serving the site until the master retires it with the signed `fleet/legacy-retire` route (T3), which deactivates it, wipes its token, hop and enroll options, and deletes its files only when asked (never this plugin's own directory).

PHP: this plugin needs PHP 8.3. On an older PHP it loads nothing and shows an admin notice instead of crashing the site.

== Uninstall ==

Deleting the plugin removes only what it created, on every site of a multisite: its own `ovp_*` options and transients, its replay table, its scheduled events, its private folder with snapshots, backups and staged uploads (`.ovp-data` beside the WordPress folder, or `uploads/ovp-stage`) and, once the old 1.x plugin (wp-mcp-bridge) is no longer active, the 1.x credentials (`mcp_bridge_*` options) the snapshots in `uploads/mcp-bridge` and the fatal-error drop-ins and state files that carry this plugin's marker. It never deletes, trashes or reassigns a post, page, attachment, menu, term or user. The `mcp_bridge_service` account and everything it authored stay; remove the account by hand in Users if you want to (WordPress then asks where its content goes). What else stays: `.ovp-data` when another WordPress folder lies beside this one (both sites may use it), files of others in those folders, and copies you downloaded. Download a backup that you still need before you delete the plugin. Deactivating the plugin only stops its scheduled events.

== Upgrade Notice ==

= 2.3.0 =
2.3.0: security and data safety fixes. Private snapshots move out of the uploads folder, deletes use the trash or keep a copy, failed updates roll back more safely, and clones and backups name every file they could not read. The bridge account can no longer log in. Update the Fleet master first.

= 2.2.0 =
2.2.0: a new top-level "Overlord Fleet" menu with Dashboard, SMTP, Email templates, Security, Gutenberg, AI agent and Settings pages, so the 2.1.0 tools can be used from wp-admin. A site admin can create an AI-agent key that reaches only this site. The relay token is now stored encrypted. The old Settings > Overlord WP Fleet address still works.

= 2.1.0 =
2.1.0: new free tools. SMTP and email templates, Gutenberg parse, validate, patterns and insert, a security audit, core file integrity check, one-call hardening and a login lockout, plus an AI-agent connect card in Settings. Nothing changes until the master calls the new routes; all new write routes need T2 (block insert needs T1).

= 2.0.10 =
2.0.10: the plugin can now update itself even when another plugin switches WordPress's background updater off (only this plugin, only signed newer releases, still switched off by Settings > Overlord WP Fleet). T3 callers can run risky core-table SQL and the other tier-gated operations behind the confirm; deleting or deactivating this plugin through Fleet always takes a backup and never touches content.

= 2.0.9 =
2.0.9: the Fleet site list can show your site's icon (a PNG, JPEG, WebP, GIF or ICO of at most 20 KB, never SVG, read from disk). A site paired before 2.0.7 that has no stored tier cap now says so in Settings > Overlord WP Fleet and reports it to the master. Installing from a GitHub release URL works again.

= 2.0.8 =
2.0.8: the plugin now updates itself automatically; turn it off in Settings > Overlord WP Fleet. Only this plugin is affected, and only signed newer releases are installed. Sites that never explicitly chose are switched on.

= 2.0.7 =
A site that was paired by 2.0.6 and has remote raising switched on but no stored ceiling is no longer allowed to be raised back to T3 by the master on its own: its ceiling is now its current cap. To allow T3 again, re-pair the site or set the tier in wp-admin (Settings > Overlord WP Fleet).

== Changelog ==

= 2.3.0 =
* Added: tables of a restore-grade backup can be restored from Fleet (`site_restore`, T3). They are loaded beside the live tables, checked by row count and checksum, and swapped in at once; when the front page fails after the swap, the previous tables come back. The options of this plugin stay as they are.
* Added: plugin and theme updates from Fleet (`updates_apply`, T3). When the site fails with the new version, the previous folder comes back and the plugin stays active. On a multisite, up to 3 sites that use the plugin or theme are checked.
* Changed: pages created with `apply_elementor`, `apply_gutenberg`, `apply_wpbakery` or `apply_wxr` are drafts unless the call sends a status. The answer holds the status and a preview link. An update keeps the status of the page.
* Changed: the tier cap you set in wp-admin is final. The Fleet master can no longer raise the site above it, and lowering the cap closes an open T3 window at once.
* Changed: reading the PHP error log needs T1. The answer holds at most 200 lines, without e-mail addresses and credentials.
* Fixed: backslashes in post content, titles and excerpts are kept. Block attributes with `\u0022` and Windows paths were damaged before. An update with an unknown category or tag now changes nothing.
* Fixed: `apply_elementor` keeps the template type and version of an existing template, accepts nested widgets and atomic elements, and clears all Elementor caches of the page.
* Fixed: a plugin version that was rolled back is not installed again automatically. The next newer version is. You can still install the skipped version by hand.
* Security: `options_sync` shows only a hash and the size of a secret value. Every wp-config copy and `.env` file is served with its secrets masked. Backups and clones leave out all options and private folders of this plugin.
* Security: the values that `options_sync`, redirect writes, imports and `media_push` replace are no longer written below `uploads/`. They go into the private snapshot store under a random name, and existing files are moved there. A write whose snapshot cannot be saved is refused. `meta_rollback` restores all of them by `snapshot_id`, for 30 days (was 7).
* Changed: deleting the plugin also removes its snapshots, its staging folder and its transients, on every site of a multisite. See Uninstall for what stays.
* Security: database tools refuse, below T3, every table whose name ends in a protected name (`wp_2_options`, `wp_shop_users`), and at every tier the tables of another WordPress in the same database.
* Fixed: a direct write to a core table clears the object cache, so WordPress no longer shows or saves back the old value. `db/rollback` refuses with 409 when a row changed after the write and counts only rows that changed.
* Fixed: the host search-replace also finds a host before `<`, `)`, a space, a comma, `&` and every other character that cannot be part of a host name, in any letter case. It reports what it skipped (also files over 2 MB or in a `vendor` folder that hold the old host) and what failed, stores old values and a copy of each file first, and can be undone with `meta_rollback`. The copies that an undo needs stay for 30 days, however often a file changes.
* Fixed: a media rename replaces the path below the uploads folder (`2026/02/hero.jpg`), not the bare file name, so an image with the same name from another month keeps its file, row and pages. Edits of only the title or alt text work, large images (`-scaled`) can be renamed, the redirect keeps the month folder, and a rename can be undone with `meta_rollback` until the old files are cleaned up.
* Fixed: deleting a user who owns content is refused with the count, unless `reassign` or `delete_content: true` is sent. An empty or unknown role is refused.
* Fixed: `files_delete` checks that the path is gone and never deletes a file without a copy. Plugin and theme deletes keep a zipped copy first.
* Fixed: uploading a different image under a used name stores it with a unique name and says so; before, it answered with the old image.
* Fixed: the clone SQL kept a 64-digit hash in the place of every percent sign. Clone and plugin or theme exports keep empty files. Tables without a primary key are paged in a fixed order.
* Changed: clone and backup answers have `complete` and `problems`. A file that cannot be read, a file that changes while it is read, a dropped table and a row over 4 MB are named there; the backup tar has a `.NOT-BACKED-UP.txt` note in the place of an unreadable file.
* Security: the `mcp_bridge_service` administrator is listed under Users and cannot log in: login, application passwords and password reset are refused, and its address moves from the domain of the site to one that cannot receive mail.
* Fixed: a fatal error no longer switches off the recovery mode of WordPress. The owner gets the recovery mail and the broken plugin can be paused, as without this plugin. The last fatal is recorded in the private data folder, not below `uploads/`.
* Security: the disabled `mcp-bridge-oob.php` and `mcp-bridge-oob-lib.php` files are gone, and an update removes them from `wp-content`.
* Fixed: an activation that takes longer than 30 seconds is no longer rolled back by the recovery while it runs. If the previous copy is missing, a rollback leaves the new files in place and says so.
* Fixed: an update stops with `loopback_unavailable` before anything changes when the site cannot reach itself. Before, the new version was installed, rolled back and blamed.
* Security: downloads also refuse carrier NAT and cloud metadata addresses (`100.64.0.0/10`), benchmark, multicast and protocol ranges, and IPv6 addresses that carry an IPv4 address.
* Changed: the login lockout counts per address and user name, so one bot cannot lock out everyone at the same address. It cannot be turned on behind a proxy, and the audit warns if it is on there.
* Fixed: WooCommerce prices. WooCommerce computes the current price, so a future sale does not start early. An empty value ends a sale and clears weight or stock. A sale price that is not below the regular price is refused.
* Fixed: a content import maps the image ids of cover, gallery, media and text, file, audio and video blocks and of block backgrounds. A post with an unknown id is refused and the id is named. `example.com` no longer matches `example.com.au`.
* Fixed: a new menu keeps its page, post and term items, and answers with a result per item. Items can have a parent, the menu a location, and `menu_id` adds items to an existing menu.
* Fixed: themes in folders with capital letters (`Divi`, `Avada`) can be activated, exported and deleted.
* Fixed: a single cron event that is run by hand runs once. An event without a callback is an error.
* Fixed: a forced update check asks WordPress.org now. The answer has `last_checked` from the real check, and `refresh_failed` when there was no answer.
* Changed: `content/media` answers `{media, total, next_page}` instead of a plain list. Update the Fleet master before this plugin.
* Fixed: `content/posts` deletes without `force` move every post type to the trash. Before, a product, template or other custom type was deleted for good and the answer said it was in the trash.
* Fixed: `apply_gutenberg` and `apply_wpbakery` return a snapshot id for a changed page template and warn when it is refused.
* Changed: the builder catalog lists only Elementor, Gutenberg and WPBakery. Creating a user says when a random password was set. ZIP uploads are shown as T3, which they need.

= 2.2.0 =
* New: top-level wp-admin menu "Overlord Fleet": Dashboard (status, tier cap, heartbeat, updates, security and SMTP summary, links to every page and to this site in the Fleet panel), SMTP (write-only password, test send), Email templates (edit, sandboxed preview, test send), Security (audit, core file integrity on demand, hardening switches, login limit), Gutenberg (patterns, markup validator), AI agent, Settings. The old Settings > Overlord WP Fleet URL redirects to Settings.
* New: site agent keys. On the AI agent page an administrator creates an MCP API key that works only for this site, never above the site's tier cap, and only for the per-site tool allowlist on the master. The plugin generates the secret and sends only its SHA-256 over the signed channel; the token is shown once and never stored. Keys can be listed and revoked there; the master revokes them when the site is revoked or removed. Needs a Fleet master with the `/agent/v1/agent-token` route.
* Changed: the relay token is stored encrypted (`relay_token_sealed`); a plain value from an older version is encrypted on first read. On a rollback to 2.1.x a proxy-mode site must enter the relay token again.
* Changed: SMTP, template and security logic shared between the REST routes and the admin pages; REST behaviour is unchanged.
* New: build flavor support for a wordpress.org edition (capped at T2, built by `npm run build:wporg`); this GitHub edition is unchanged.

= 2.1.0 =
* New: SMTP (`smtp_get`, `smtp_set`, `smtp_test`). Settings in `ovp_mail_smtp`; the password is encrypted in `ovp_mail_smtp_pass` and never returned, logged or echoed. `phpmailer_init` routes mail through the server only when SMTP is enabled with a host.
* New: email template manager (`email_template_list`, `get`, `set`, `delete`, `preview`, `send_test`). Bodies are sanitised with `wp_kses_post`; placeholders are HTML-escaped; at most 50 templates; `wp_mail` is not hooked.
* New: AI-agent connect helper: read-only route `agent/connect` and tool `agent_connect_info` (MCP URL and Claude Code, Cursor and generic snippets with a token placeholder) and a card in Settings > Overlord WP Fleet.
* New: Gutenberg tools `gutenberg_parse`, `gutenberg_validate`, `gutenberg_patterns` (T0) and `gutenberg_insert_block` (T1, through the same adapter and snapshot path as `apply_gutenberg`).
* New: free security tools `security_audit` and `file_integrity` (T0), `security_harden` (T2, confirm: disable XML-RPC and the file editor, hide author names, security headers) and `login_limit_set` (T2).
* Changed: plugin header description and readme describe every toolset.

= 2.0.10 =
* New: own twice-daily update tick (`ovp_self_update_tick`) for this plugin only, independent of `automatic_updater_disabled`; explicit OFF still wins; at most one attempt per 6 hours, paused 24 hours after 3 failures.
* New: one heartbeat about 10 seconds after this plugin is updated or activated, so the site icon and version reach the Fleet right away.
* New: `db_exec` on core tables (DDL, UPDATE, DELETE) at effective T3 with human request and the two-call confirm; the plan names the tables and rows.
* New: `files_write` `patch` for wp-config.php (append_define / replace_define); `set_site_cap` can raise caps again at T3 with human request and confirm.
* Fixed: tier-gated keys, administrator users and unscheduled cron hooks no longer fail at T3; `db_query` can read sensitive tables at T3.
* Fixed: `files_delete` of a directory takes a backup; deleting or deactivating this plugin through Fleet needs the confirm and a backup.
* Fixed: Yoast writes no longer duplicate indexable rows; Yoast meta_delete; ACF options keys; post create is atomic; invalid Elementor JSON is refused; oob missing drop-in message; media search and import folders; directory listing names; several smaller gate and schema issues (see docs/TOOL-BEHAVIOUR.md).
* Fixed: wp-config `remove_define`; deactivating the legacy wp-mcp-bridge plugin needs the two-call confirm and activating it really activates; `db_query` reports SQL errors; every `.user.ini` needs the confirm; `UPDATE STRAIGHT_JOIN` is classified like any core-table write; deleting an empty folder works.

= 2.0.9 =
* New: the heartbeat carries the site icon (WordPress site icon, then ABSPATH/favicon.ico, then the active theme's favicon.ico / favicon.png) as `{mime, b64, sha256}`, only when the file really is a PNG, JPEG, WebP, GIF or ICO (magic bytes) and at most 20 KB; a larger raster is downscaled to 64x64 PNG with the WordPress image editor. SVG is never sent. Any error sends nothing.
* New: the heartbeat and the info route carry `cap_unset` (true when no tier cap is stored, which is the case for a site paired before 2.0.7). The refusal message and the settings page explain it: set the cap in wp-admin or re-pair to grant T3. Nothing raises the cap implicitly.
* Fixed: a refused re-pair (the site is already paired) no longer deletes the stored tier cap.
* Fixed: `files_write` into a new subdirectory creates the missing parents inside the site root (never through a symlink out of it, never above the root).
* Fixed: `db_exec` DDL (CREATE/ALTER/DROP TABLE) returned an HTTP 500 type error although the statement ran; it now returns rows_affected 0. DDL on the users, usermeta and options tables is still refused.
* Fixed: `plugins_install` / `themes_install` from a GitHub release URL follow up to 3 redirects, only to github.com, objects.githubusercontent.com and release-assets.githubusercontent.com (https, no credentials, public addresses only).
* Fixed: `apply_elementor` clears the written page's own Elementor CSS and page-cache entries (LiteSpeed and WP Rocket purge-by-post when present) and nothing site-wide.
* Updating, replacing or rolling back never deletes or changes content.

= 2.0.8 =
* Changed: this plugin, and only this plugin, now updates itself automatically by default, through WordPress's own unattended update path. Nothing else is automatic: WordPress core, other plugins, themes, translations and content are untouched, and the `auto_update_plugin` filter returns every other plugin's decision unchanged.
* Safety is unchanged: only a newer release with a valid Ed25519 signature from a pinned key, sha256 and size checks, host allowlist, PHP and WordPress requirement checks, folder and main-file checks, previous version kept outside the plugins directory, loopback probe and automatic rollback. An unsigned, tampered, older or otherwise unverifiable offer installs nothing.
* A site admin can turn it off (the button in Settings > Overlord WP Fleet, or the auto-updates controls on the Plugins screen) and the choice is respected until an admin turns it on again. Migration: only an explicit admin choice (stored with `set_by: human`) counts; a value written by 2.0.7 or no value means "never chose", so the default (on) applies.
* Fleet remote rollout tools are unchanged and remain a separate, human-requested path.

= 2.0.7 =
* Changed (upgrade): a 2.0.6 tier state with remote raising on and no stored ceiling now has its ceiling set to the current cap instead of the build maximum; a re-pair or a wp-admin set is needed to reach T3 again. `Ovp_Tiers::remote_set_cap()` no longer has a default signed tier.
* Changed (tiers): consent happens once, at pairing. The pairing string carries the tier (`code.fingerprint.t3`), the consent screen states it, the master repeats it under its Ed25519 signature, and the plugin cap becomes that tier. Nobody has to visit wp-admin afterwards to raise it. A wp-admin lower, a timed god window and Unpair work as before; the master can lower the cap and raise it back up to the granted tier only.
* Changed (tiers): T3 has no self-protection. At effective T3 the plugin's own folder and mu-plugins can be read and written, the plugin can be replaced in place (zip folder exactly `overlord-wp-fleet`; previous version kept outside the plugins directory, rolled back by itself if the new copy does not answer), deactivated and deleted (the folder is removed directly; `uninstall.php` and `delete_plugins()` are never run). Below T3 every guard stays. The `mcp_bridge_service` account stays protected at every tier.
* Signed self-update. Releases are published as a signed index on GitHub; the plugin checks the Ed25519 signature against keys pinned in the code and offers the update through the normal WordPress Plugins screen (Update URI). This signed path is for automatic updates and Fleet rollouts; the T3 in-place replace with an arbitrary ZIP does not check a signature.
* (Superseded in 2.0.8: automatic updates of this plugin are now on by default and an admin can turn them off.) In 2.0.7 they were an opt-in in wp-admin.
* Fleet can ask for the latest signed release or a rollback (signed, tier 3). It cannot supply a URL or a file; a rollout installs only the release the site verified itself, with the native WordPress upgrader. (Separately, at effective T3 the master can replace the plugin with any ZIP: no signature check, version floor 2.0.6, human-requested.)
* Every update keeps the previous version aside, probes the site afterwards and rolls back by itself if the new copy does not answer. A "Restore previous version" button is on the settings page.
* Updating, replacing or rolling back never deletes or changes content.
* Bootstrap: sites on 2.0.5 or 2.0.6 cannot self-update yet. Replace in place with Plugins > Add New > Upload Plugin > "Replace current with uploaded". Never delete the plugin first.

= 2.0.6 =
* Fixed (data loss): `uninstall.php` ended with `wp_delete_user( mcp_bridge_service )` without reassigning its content, so deleting the plugin (also when a migration replaced an older copy) deleted every page and attachment created through the bridge. Uninstall now never deletes, trashes or reassigns posts, pages, attachments, menus, terms or users, and touches no table except `wp_options` (own prefixes only) and its own replay table. While the legacy 1.x plugin is still active, its credentials, drop-ins and state files are left in place. Regression suite `tests/uninstall`.
* Changed: `plugins/delete` refuses the legacy wp-mcp-bridge plugin (also a renamed folder, by text domain) with `ovp_legacy_delete_unsafe` (409): its own uninstall.php deletes the service user and all content it authored. Its files are removed only by `fleet/legacy-retire` with `delete_files`, which does not run uninstall.php. A renamed copy of this plugin is refused like the plugin itself.

= 2.0.5 =
* Fixed: on hosts without the PHP sodium extension (WordPress falls back to the sodium_compat polyfill) pairing failed with `pair_error` and signing would have failed on every request: `sodium_memzero()` throws `SodiumException` in the polyfill. Key wiping is now best-effort (`Ovp_Keys::zero`). Found live on a Hostinger site (PHP 8.5.12, no ext-sodium).

= 2.0.4 =
* Changed: the secret-free autopair outcome is also stored as the option `ovp_autopair_result` (the transient alone is lost behind a persistent object cache, which left a failed pairing unexplained). `scripts/migrate-local.mjs` reads it.

= 2.0.3 =
* Fixed: `dropins/000-mcp-bridge-fatal.php` carried a `Plugin Name:` header. WordPress `get_plugins()` scans one folder level deep and `Plugin_Upgrader::plugin_info()` returns the first plugin sorted by Name, so the legacy bridge's `plugins/install` reported the drop-in ("Overlord MCP fatal probe" sorts before "Overlord WP Fleet") as the plugin file and activating it failed with "The plugin does not have a valid header". The drop-in no longer has a plugin header (the marker `MCP_BRIDGE_FATAL_DROPIN` is unchanged).

= 2.0.2 =
* Fixed: on a real WordPress every master-to-site response went out unsigned (Fleet reported `unverified_response`, inventory stayed empty). WordPress core re-runs the route's permission callbacks after dispatch (`rest_send_allow_header`, to build the `Allow` header); the second `authorize()` call was rejected as a nonce replay and cleared the verified state. `authorize()` is now idempotent per request: the byte-identical request (method, path, query, body, OVP headers) already verified in the same PHP request reuses the first verdict without touching the replay store, the tier gate is evaluated again for each caller, and the idempotency window closes once the signed response has been sent. A replay from another PHP request is still rejected.
* Tests: new `tests/reentry` suite drives the dispatch, post-dispatch filter and `rest_pre_serve_request` path including the second `authorize()` call.

= 2.0.1 =
* Fixed: autopair no longer deactivates the legacy 1.x plugin or wipes its credentials when it pairs (a live production connection was being cut). The old bridge keeps working until the operator finalizes the migration.
* New: signed T3 route `POST fleet/legacy-retire` ({cmd:legacy_retire, site_id, delete_files}) that deactivates the legacy plugin, wipes its mcp_bridge options, and deletes its files only when `delete_files` is true (realpath-contained in the plugins directory, never this plugin's directory). Idempotent. Answers {retired, deactivated, options_wiped, files_deleted}.

= 2.0.0 =
* New product: Overlord WP Fleet. Ed25519 signed requests and responses, replay table, tier cap with T1 two-call confirm, one-time-code pairing with consent screen, signed heartbeat with plugin/theme inventory, key rotation and signed revoke.
* Removed: bearer token, hop header, IP allowlist, shared enroll token, phone-home enrollment, the self-updater that fetched code from the old proxy, remote crash reporting, legacy `mcp-bridge/v1` routes, the 1.x out-of-band endpoint.
* Requires PHP 8.3 and ext-sodium (every PHP file declares strict_types and carries a GPL-2.0-or-later license header).
* Master-facing routes completed: `upload/begin|chunk|finalize|abort` (T3 for zips and files; abort is T2), `rotate-keys` (T2, plugin-initiated key rotation with a verified master ack), `inventory?kind=plugins|themes`.
* The T1 confirm token is accepted from the `X-OVP-Confirm` header, the JSON body field `confirm_token`, or the `confirm_token` query parameter.
* Reading files through the API now needs T2 (wp-config stays masked). Reading users is T0 with email addresses masked below T2. Installing the fatal-error drop-in (`debug/fatals`), `media/push`, media regeneration and the clone plan are tiered to match the master.
* Crash recovery of interrupted plugin activations no longer runs on every REST request: it runs on activation, from wp-admin (at most every 5 minutes) and in the daily maintenance event.
