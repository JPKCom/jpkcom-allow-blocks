# JPKCom Allow Block Types

**Plugin Name:** JPKCom Allow Block Types  
**Plugin URI:** https://github.com/JPKCom/jpkcom-allow-blocks  
**Description:** Only allow certain types of blocks in Gutenberg for non admins.  
**Version:** 3.1.5  
**Author:** Jean Pierre Kolb <jpk@jpkc.com>  
**Author URI:** https://www.jpkc.com  
**Contributors:** JPKCom  
**Tags:** Admin, Block, Bootstrap, Editor, Gutenberg  
**Requires at least:** 7.0  
**Tested up to:** 7.2  
**Requires PHP:** 8.3  
**Stable tag:** 3.1.5  
**License:** GPL-2.0-or-later  
**License URI:** https://www.gnu.org/licenses/gpl-2.0.html  
**Update URI:** https://github.com/JPKCom/jpkcom-allow-blocks

Only allow certain types of blocks in Gutenberg for non admins.


## Description

Restrict, per WordPress role, which block types the block editor offers.
Administrators always see every block and are never affected.

### The settings screen

Under **Appearance → Block permissions** is a matrix: every block type known
to the site as a row, every non-administrator role as a column. Unticking a
box blocks that block for that role; a freshly installed site starts with
nothing blocked, so every block stays available until you switch it off.

Blocks are grouped by their block category. A block that belonged to a
plugin which is currently deactivated is still listed, under an
"Unregistered" group with a warning marker, so a permission set up earlier
is never silently lost — it can be removed deliberately once you know the
block is really gone for good. Roles that cannot use the block editor at
all (no `edit_posts` capability, e.g. Subscriber on a default install) are
hidden by default; a toggle above the table brings them back for sites with
custom roles.

A search box, a category filter and per-role column toggles narrow the
table down without a page reload — useful once the list runs into the
hundreds of rows on a site with many block plugins.

The page works on sites with many blocks and roles whatever the PHP setting
`max_input_vars` is, because the browser sends the whole table as one field.
Only with JavaScript turned off is every checkbox a form field of its own; if
the server then accepts fewer fields than the page has, nothing is saved and
the page says so.

The restriction only affects the block editor's inserter. It is not a
security or content-validation boundary.

### Export and import

**Export** downloads the current settings as a JSON file, so a permission
matrix built on one site can be moved to another.

**Import** never writes anything on upload alone: choosing a file first
shows a preview — how many roles would change, how many block entries that
touches, and any role or block name in the file that this site does not
currently know about — and only writes the settings once that preview is
confirmed. Importing merges per role: for every role present in the file,
that role's whole list of blocked blocks replaces what was stored;
any role the file does not mention is left exactly as it was.

For more details on WordPress' built-in block types visit: https://developer.wordpress.org/block-editor/reference-guides/core-blocks/


### Documentation

**API Documentation:** Complete PHPDoc-generated API documentation is available at:
[https://jpkcom.github.io/jpkcom-allow-blocks/docs/](https://jpkcom.github.io/jpkcom-allow-blocks/docs/)


## Installation

1. In your admin panel, go to 'Plugins' > and click the 'Add New' button.
2. Click Upload Plugin and 'Choose File', then select the Plugin's .zip file. Click 'Install Now'.
3. Click 'Activate' to use the plugin right away.


## Changelog

### 3.2.0 (unreleased)
* **Please check your block permissions once after this update** if the site has many blocks or roles, for example every site with WooCommerce. Saving the page there could block blocks nobody had unticked (see below), and an update cannot tell these entries from intended ones. Look for unticked boxes under **Appearance → Block permissions**, especially around the row where the table was cut off
* Fixed: with more than about 1,000 checkboxes, PHP dropped the end of the form (`max_input_vars`, 1000 by default). The page reported success, but changes in the lower rows were lost and the row at the cut was stored as blocked for the remaining roles. The table is now sent as a single field. Without JavaScript an incomplete form is refused with an error message, and nothing is changed. A page that was open during the update has to be reloaded before saving; the message says so
* Fixed: a role that was added while the page was open (for example by activating WooCommerce) had every block blocked when the page was saved
* Fixed: the block search did not react to the clear button of the field or to text pasted with the mouse
* Fixed: every JPKCom plugin looked up the address of the update server on every page view. That normally takes milliseconds, but while the name service (DNS) of the server did not answer, each plugin delayed every page by up to ten seconds. The lookup now only happens when updates are actually requested (updater 1.5.2)
* Fixed: after a failed request to the update server, "View details" and a clicked update of a JPKCom plugin were refused for up to an hour with a message about a failed security verification, and `wp plugin update <plugin>` answered "already updated". All three now ask the server again, and say that the update information is not available if that is the reason; `wp plugin update <plugin>` then ends with an error (exit code 1) instead of success. The checksum check of every package is unchanged
* Added: "Check again" on the Updates screen now also asks for new versions of the JPKCom plugins. Until now a new release could take up to 30 hours to appear there

### 3.1.5
* Added: on WordPress 7.2 the ability declares the capability it needs (`edit_posts`, or what the `jpkcom_allow_blocks_ability_capability` filter returns) as `required_capabilities`. WordPress checks it before the permission check of the ability, which stays as it is, and the abilities list over REST with `has_required_capabilities=true` shows each user only the abilities they may run. Nothing changes on WordPress 7.0 and 7.1
* Fixed: a JPKCom plugin installed as a Git worktree or submodule, where `.git` is a file rather than a folder, is now recognised as a version-control checkout and is no longer offered the release package, which would have replaced the working tree. WordPress 7.2's own automatic updater checks the same way (updater 1.5.1)
* Changed: `Tested up to` raised to WordPress 7.2 (tested against 7.2-RC6), and tested with WP-CLI 3.0.1

### 3.1.4
* Added: updates for inactive JPKCom plugins. WordPress never runs the code of a deactivated plugin, so its own updater never ran and it was never offered an update. Every JPKCom plugin now ships updater 1.5.0; one copy answers for all installed JPKCom plugins, active or not, with the update row, the icon and "View details". The SHA-256 check applies to an inactive plugin exactly as to an active one. On multisite, at least one JPKCom plugin must be network-active or active on the main site
* Security: the stored list of plugin updates no longer contains JPKCom download URLs; they are added back only while a JPKCom updater is loaded, so a request without one cannot install an unverified package. The checksum check now also verifies a package another plugin supplied instead of accepting it, and recognises every GitHub address of a release file
* Changed: plugins installed as a Git (or other version-control) checkout or in a renamed folder are told about a new release but never updated automatically, because an update would delete the checkout or the renamed folder. Update information is fetched only for users who can update plugins, in WordPress's update cron and in WP-CLI, never for anonymous visitors

### 3.1.3
* Added: a plugin icon. The update manifest now points WordPress to the JPKCom logo, so the Updates screen (Dashboard → Updates) shows it next to this plugin instead of the generic pattern wordpress.org generates from the slug

### 3.1.2
* Security: the plugin header now carries `Update URI: https://github.com/JPKCom/jpkcom-allow-blocks`. Without it, WordPress also asks wordpress.org for updates under this plugin's slug, so a same-named plugin published there with a higher version would be offered as an update of this one. With the header, wordpress.org answers nothing for this plugin and updates come only from this repository
* Changed: the updater keeps its manifest cache, its failure marker and its fetch lock in site transients. On multisite the network now fetches the manifest once instead of once per site; on a single site nothing changes. The old per-site entries expire on their own within a day
* Changed: the release workflow downloads phpDocumentor from a fixed GitHub release and verifies its SHA-256 before running it, instead of executing whatever phpdoc.org serves that day. No effect on the shipped plugin
* CI: `shivammathur/setup-php` pinned to 2.40.0

### 3.1.1
* Fixed: the kill switch published with 3.1.0 did nothing. The release note above and the developer documentation both named `JPKCOM_ALLOW_BLOCKS_ABILITIES`, while the code checked `JPKCOM_ALLOWBLOCKS_ABILITIES`, without the separator. Anyone who followed the documentation to switch the ability off got no error and no effect: the ability stayed registered. Both spellings are now honoured, so a site that diagnosed the discrepancy and worked around it keeps working, and the documented spelling is the authoritative one
* Hardened: the test suite now calls the kill switch instead of reading the source for it — once per spelling, each in its own process, plus the no-constant baseline that proves the switch is what closes the gate. Nothing compared the documented constant against the one the code reads before, which is why a kill switch that never fired shipped as a feature

### 3.1.0
* Added: a read-only WordPress Ability, `jpkcom-allow-blocks/list-allowed-blocks`, so an AI assistant, an MCP client or REST automation can ask which blocks it may actually insert before it writes content that the editor would refuse. The answer is produced by the same filter the editor is handed, so it cannot disagree with what the editor accepts
* Added: the answer also reports how the restriction is configured for every role, clearly separated from the effective answer for the calling user. Those are two different questions: a user holding several roles is blocked only from what **all** of their roles block, and an exempt user gets everything regardless of what any role lists
* Added: the ability requires the `edit_posts` capability and can be switched off entirely with `define( 'JPKCOM_ALLOW_BLOCKS_ABILITIES', false )`, or narrowed through a filter
* Changed: WordPress 7.0 is now the minimum

### 3.0.0
* **Breaking:** `jpkcom_allowed_block_types()` has been removed with no deprecated shim. It always returned the same hard-coded array regardless of its arguments, so a shim could only return that same stale list — code calling it directly will now fatal instead of silently getting outdated data
* Changed: the fixed 17-block allow-list is gone. Block permissions are now configured per role from a new settings screen under **Appearance → Block permissions**, with every currently registered block available to every role by default
* Fixed: the previous restriction never actually took effect. It was registered inside `if ( ! is_admin() )`, but the block editor *is* part of wp-admin, so `allowed_block_types_all` was never filtered there. Every block was available to everyone regardless of the plugin's hard-coded list
* Added: export block permissions to a JSON file and re-import them elsewhere, with a preview step before anything is written
* Added: `jpkcom_allow_blocks_is_exempt` filter to change which users bypass the restriction (defaults to `manage_options`), and `jpkcom_allow_blocks_extra_block_names` to add block names that are only registered in JavaScript and therefore invisible to the PHP-side registry
* Added: German translations (`de_DE`, `de_DE_formal`)

### 2.0.8
* Fixed: the update manifest no longer reports `network: true` for this plugin. The generator defaulted a missing `Network:` header to true, while WordPress' own default for a missing header is "not network-only". Metadata only — WordPress derives network-only from the plugin header via `is_network_only_plugin()`, not from the update manifest
* CI: the lint and guard workflow now also runs on pushes to `main`. It only covered pull requests, so a direct push with bypass rights skipped every check
* Changed: comments, workflow step names and CI output across the repository are now English throughout, and the developer notes in `CLAUDE.md` were translated and trimmed. No effect on the shipped plugin

### 2.0.7
* Changed: `Tested up to` raised to WordPress 7.1
* Changed: the bundled updater's runtime floor now matches the plugin's own minimum. It bailed out below WordPress 6.8 while the plugin header has required 6.9 for several releases, so the check could never fire on a supported installation
* CI: the release manifest's fallback values for `requires` and `tested` now say 6.9 and 7.1. They only apply when the README metadata cannot be read, but a stale fallback would have published a minimum the plugin no longer supports

### 2.0.6
* Added: plugin banners (`assets/banner-1544x500.avif`, `assets/banner-772x250.avif`) — a plain `#3c4955` surface with no lettering. The update manifest already advertised these two URLs, but nothing was published under them, so the plugin card in wp-admin had a broken banner

### 2.0.5
* CI: the release step no longer copies the staging directory into itself, so the ZIP has no empty `jpkcom-allow-blocks/jpkcom-allow-blocks/` folder
* CI: bumped the pinned GitHub Actions (checkout v7.0.1, setup-python v7.0.0, action-gh-release v3.0.2, fetch-metadata v3.1.0), still pinned to full commit SHAs
* CI: the release ZIP now excludes the development-only `tests/` and `tools/` directories
* CI: security and regression tests now run on every pull request, where a plugin has them

### 2.0.4
* Security: update packages are now verified *before* installation — the verified file is handed to WordPress instead of being downloaded a second time, so the bytes that were checked are the bytes that get installed
* Security: a missing or unfetchable SHA-256 checksum now aborts the update instead of installing unverified code (previously it silently skipped verification)
* Security: pinned every GitHub Action to a full commit SHA and added Dependabot with a 7-day cooldown, so a moved tag can no longer change the release build
* Security: tightened which download the updater claims, so sibling plugins cannot match each other's package
* Fixed: `sprintf()` calls in the updater bound named arguments to a variadic parameter, which raises `ArgumentCountError` on PHP 8.3
* Fixed: the "View Details" modal could fail with a `TypeError` when the manifest omitted `requires_plugins`
* Performance: a failed manifest fetch is now cached for an hour instead of being retried on every admin request
* Added: CI workflow on every pull request (PHP lint, named-argument check, YAML validation, action-pinning guard)

### 2.0.3
* Added secure self-hosted plugin updates via GitHub with SHA256 checksum verification
* Added an automated release workflow (builds the ZIP, generates the manifest and deploys to gh-pages on tag push)
* Raised the minimum WordPress version to 6.9 and "Tested up to" to WordPress 7.0
* Switched license metadata to the SPDX identifier `GPL-2.0-or-later` with the HTTPS license URI
* Added PHPDoc-generated API documentation, built and deployed to gh-pages on release
* Hardening: enabled `declare(strict_types=1)` and documented the block-types callback

### 2.0.2
* Tested up to WP v6.8

### 2.0.1
* Fix Stable tag

### 2.0.0
* Added README.md
* Plugin meta data update

### 1.0.0
* Initial Release
