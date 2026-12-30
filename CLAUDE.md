# JPKCom Allow Block Types – Developer Reference

## Plugin Overview

Lets an administrator restrict, per WordPress role, which block types the block
editor offers. A settings screen under Appearance renders every known block as
a row and every non-administrator role as a column; unticking a box blocks
that block for that role. Administrators are always exempt and are never
shown as a column.

- **Text Domain:** `jpkcom-allow-blocks` (declared in the plugin header,
  `Domain Path: /languages`; loaded via `load_plugin_textdomain()` on
  `plugins_loaded`)
- **Min PHP:** 8.3 | **Min WP:** 7.0
- **Network:** not network-only (no `Network:` header) — settings are per
  site

---

## Architecture

```
Main file (jpkcom-allow-blocks.php)
├── declare(strict_types=1)
├── Plugin header (incl. Text Domain / Domain Path)
├── JPKCOM_ALLOW_BLOCKS_VERSION, JPKCOM_ALLOW_BLOCKS_PATH constants
├── init @ priority 5: boot JPKComGitPluginUpdater
├── plugins_loaded: load_plugin_textdomain()
└── plugins_loaded @ priority 5: require the plugin modules
    ├── includes/settings-store.php    (always)
    ├── includes/block-filter.php      (always)
    ├── includes/admin-page.php        (is_admin() only)
    └── includes/import-export.php     (is_admin() only)
```

Modules load on `plugins_loaded` rather than at file scope so the settings
store exists before anything reads it, and well before
`allowed_block_types_all` is applied when the editor assembles its settings
in `wp-admin`. `settings-store.php` and `block-filter.php` load on every
request, including the front end, because `allowed_block_types_all` also
fires for REST requests made from the editor; `admin-page.php` and
`import-export.php` only register `admin_post_*` handlers and a submenu, so
they are gated on `is_admin()`.

---

## Why the 2.x filter never did anything

The plugin used to carry a hard-coded list of 17 block types and register the
filter inside `if ( ! is_admin() )`. That check means "this request is *for*
the admin area", not "the current user is an administrator" — and the block
editor **is** the admin area. Every core call site of
`get_block_editor_settings()` (`edit-form-blocks.php`, `site-editor.php`,
`widgets-form-blocks.php`) lives under `wp-admin/`, so the filter callback
was simply never invoked where it mattered. Measured on WordPress 7.0 with
the 2.x plugin active, the editor received `"allowedBlockTypes": true` for
every user. 3.0.0 replaces the whole mechanism; `jpkcom_allowed_block_types()`
is **removed with no deprecated shim** — it took two arguments and always
returned the same fixed array regardless of them, so a shim could only ever
return that stale list, which is worse than a clear fatal for the unlikely
caller that used it. This is a breaking change, called out in the
changelog.

---

## Data model: a deny list, not an allow list

One option, `jpkcom_allow_blocks_settings`, autoload **off** — it is only
read in the admin area (and by the editor's REST calls), so the front end
should not carry it on every request.

```php
[
  'schema'  => 1,
  'updated' => '2026-07-30T15:04:11+00:00',
  'roles'   => [
      'editor'      => [ 'core/code', 'core/html' ],
      'contributor' => [ 'core/code', 'core/html', 'core/table' ],
  ],
  'labels'  => [
      'core/code' => 'Code',
  ],
]
```

- `roles` maps a role slug to the block names **blocked** for it. A role with
  no entry blocks nothing.
- `labels` remembers the last known human-readable title per block, so the
  matrix can show something meaningful for a block whose plugin is currently
  inactive.
- `schema` exists for future migrations.

`allowed_block_types_all` is an *allow* filter, but WordPress' own default —
"everything" — already matches this plugin's own default of "nothing
blocked". Storing what is blocked, and deriving the allow list at runtime,
makes three things fall out without a single special case:

- A block nobody has touched appears in no role's deny list, so it is
  allowed. New blocks are available to everyone the moment they are
  registered.
- A block whose plugin is temporarily deactivated **keeps its entry** —
  nothing in this plugin ever prunes a stored block name. Reactivating the
  other plugin silently restores the previous restriction.
- A block that is gone for good stays visible in the settings matrix under
  an "unregistered" pseudo-category with a warning marker, so it can be
  dropped deliberately instead of by accident.

There is deliberately **no `uninstall.php`**. Deactivating the plugin leaves
the option untouched — that is the whole point of a deny list that is never
pruned — and uninstalling leaves it as well. Losing a carefully built
permission matrix because someone removed and reinstalled the plugin would
be worse than one orphaned option row, and that row can be deleted by hand
if it ever needs to be.

`includes/settings-store.php` is the **only** module that touches the
option (`jpkcom_allow_blocks_get_settings()`,
`jpkcom_allow_blocks_save_settings()`), so validation
(`jpkcom_allow_blocks_sanitize_settings()`) cannot be bypassed by adding a
new caller later. Every read and every write — the runtime filter, the
settings screen, import — goes through it. Anything that fails validation
(a non-`sanitize_key()` role slug, a block name that does not match the
WordPress block-name grammar `^[a-z0-9][a-z0-9-]*/[a-z0-9][a-z0-9-]*$`) is
dropped rather than stored; the sanitiser never throws, so a corrupt option
can only ever mean "nothing is blocked", never a fatal error.

---

## Runtime filter (`includes/block-filter.php`)

`allowed_block_types_all`, priority 10, two arguments.
`jpkcom_allow_blocks_filter_allowed( mixed $allowed, mixed $context )`:

1. Incoming value is `false` → return `false` unchanged. Somebody disabled
   the editor entirely; this plugin does not re-enable it.
2. `jpkcom_allow_blocks_is_exempt()` → return the incoming value unchanged.
   Exemption is expressed as `current_user_can( 'manage_options' )` rather
   than a role slug so multisite super admins are covered too, and it is
   overridable through the `jpkcom_allow_blocks_is_exempt` filter for sites
   that want a different boundary.
3. Compute the blocked set via `jpkcom_allow_blocks_blocked_for_roles()` —
   see the intersection rule below. If it is empty, return the incoming
   value unchanged: **an active but unconfigured plugin has zero effect**.
4. Incoming value is an array → `array_diff()` the blocked names out of it.
   The incoming array is only ever **reduced, never replaced or extended**,
   so a restriction another plugin already applied through the same filter
   is respected rather than overwritten — the bug the 2.x hard-coded list
   had, since it returned its own fixed array regardless of what it was
   given.
5. Incoming value is `true` → build the full list from the registry (plus
   `jpkcom_allow_blocks_extra_block_names`, see below), minus the blocked
   names.

### The intersection rule

A block counts as blocked for a user only when **every one of their roles**
blocks it (`jpkcom_allow_blocks_blocked_for_roles()`). This mirrors
WordPress capability semantics, where holding an additional role never
takes rights away — a user who is both `editor` and `contributor` can do
anything either role alone permits. A role that has no entry in `roles`
blocks nothing, which empties the intersection outright regardless of what
the user's other roles block.

### Blocks that are invisible to PHP

The allow list has to be enumerated, and PHP only knows about blocks
registered through `register_block_type()`/`block.json`. A block registered
purely in JavaScript (`registerBlockType()` with no server-side
counterpart) is invisible to `WP_Block_Type_Registry` and would silently
drop out of the derived allow list. This is rare — `block.json` registration
is the norm — but sites that hit it can add the missing names through the
`jpkcom_allow_blocks_extra_block_names` filter, which receives the array of
names the allow list is built from (registry + every name already mentioned
in settings) before it is deduplicated and validated.

The restriction governs the block **inserter**; it is not a security
boundary. It controls what a role can add through the editor UI, not what
content can be saved or posted through other means.

---

## Settings screen (`includes/admin-page.php`)

`Appearance → Block permissions` (`themes.php` submenu), capability
`manage_options`. Not a Settings API page — it renders and validates a
custom form by hand, submitted to `admin-post.php`.

- **Rows** are the union of the registered blocks and every block name
  mentioned anywhere in the stored settings (`roles` values and `labels`
  keys), so a block belonging to a currently-deactivated plugin still shows
  up — grouped under category `jpkcom-unregistered` with a warning badge —
  instead of silently vanishing from the one screen that could otherwise
  unblock it. Rows are sorted by category, then title. An unregistered row
  carries its own "Forget this block" checkbox (`forget[<block name>]`);
  ticking it and saving purges that name from every role's deny list and
  from `labels` unconditionally — the deliberate way to remove such a row
  for good, since the row's block name is unioned back onto the table on
  every render otherwise. Even without ticking it, a row that a save leaves
  blocked by no role at
  all has its label dropped automatically once the block is not registered:
  a name nobody blocks and nothing registers has no reason to persist. A
  registered block's label is only ever taken from the block's own title —
  never the block name itself — so an unregistered row can never be
  re-seeded with a label that is just its own name.
- **Columns** are every role except `administrator`, further filtered to
  slugs that survive `sanitize_key()` unchanged
  (`jpkcom_allow_blocks_editable_roles()`) — a custom role slug the store
  would refuse is never offered as a column the UI could lie about. Roles
  without the `edit_posts` capability (`subscriber` on a default install)
  are hidden by default; a checkbox in the controls row ("Show roles that
  cannot edit posts"), its own small `method="get"` form, toggles
  `?jpkcom-ab-show-all-roles=1` in the query string. The save form carries
  the same boolean back in a hidden `include_non_editing` field, so the
  role set the save handler processes is always identical to the one that
  was rendered — if the two ever diverged, saving would drop settings for
  roles the form never showed.
- **Search, category filter and per-role column toggles** run client-side
  in `assets/admin.js` — plain browser JS, no build step, no dependency.
  The search listens to `input`, not `keyup`: the clear button of a search
  field and pasting with the mouse fire no key event.
  Every listener is guarded on the presence of `.jpkcom-ab-table`, so the
  script is inert if it is ever enqueued somewhere else. This is why the
  save logic below cannot simply diff "every rendered row": rows can be
  hidden by the filters without being removed from the DOM.

### Save computes the difference over rendered rows only

The form submits one hidden `rendered[]` input per row it drew, plus an
`allowed[role][block-name]` checkbox for every ticked box, plus any ticked
`forget[block-name]` boxes. The handler (`jpkcom_allow_blocks_apply_form()`)
computes, per role:

```
new deny list = (old deny list − rendered block names) ∪ (rendered block names whose box is unticked, minus any forgotten this save)
```

Block names the form did not render **keep whatever they already had**.
Since the search box and category filter only hide table rows in the
browser — they never remove the corresponding `rendered[]` input — a
filtered view still submits every row, so this rule is really about API
callers, not the shipped UI (a truncated form is refused, see below). Any
future rendering that legitimately omits rows (pagination, a role-scoped
view) must not wipe the settings for the rows it did not draw, and this is
the mechanism that guarantees that.

### `max_input_vars`: the matrix travels as one field

One field per checkbox plus `rendered[]` is `blocks x (roles + 1)` fields.
WordPress 7.2 with WooCommerce has 292 blocks and 4 roles, about 1,470
fields; PHP's default `max_input_vars` is 1000, and PHP drops the rest without
an error. Up to 3.1.5 the unchanged form then stored the block at the cut as
blocked for three roles and lost every change below it, while the page
reported success.

- **`matrix`** (since 3.2.0): `assets/admin.js` listens to the form's
  `formdata` event, removes `rendered[]`, `allowed[...]` and `forget[...]` and
  adds one JSON field: `{ rendered: [], roles: [], allowed: { role: [] },
  forget: [] }`. The DOM is not touched, so the page still works after the back
  button. Eight fields are sent, whatever the size.
- **Fallback without the script:** the fields as before, accepted only with
  `form_complete`, which **must stay the last field of the form** (after the
  second submit button). PHP cuts at the end, so its absence means rows are
  missing. A `<noscript>` notice announces the limit in advance.
- `jpkcom_allow_blocks_read_submission()` turns both into the same structure or
  returns an error code (`incomplete`, `invalid`); then nothing is written and
  the redirect carries `jpkcom-ab-save-error=<code>`. A JSON field in which a
  listed role has no list is invalid, not "everything blocked".
- A form without `rendered_roles` is `invalid` ("reload the page"), not
  `incomplete`: the field stands at the start, so no limit cuts it off. It is
  missing when the page was opened before the update to 3.2.0.
- Both name the **roles that were rendered** (`rendered_roles` / `roles`), and
  only those are processed. A role that appeared while the form was open has no
  checkboxes in it and used to be read as "every block denied".

---

## Export and import (`includes/import-export.php`)

**Export** (`admin_post_jpkcom_allow_blocks_export`) streams a JSON download
of `jpkcom_allow_blocks_export_payload()` — the full validated settings plus
`plugin_version`, `site_url` and `exported` for provenance — as
`jpkcom-allow-blocks-<site-host>-<date>.json`, the host coming from
`home_url()` through `wp_parse_url()` and `sanitize_file_name()`, so two
exports taken the same day from different sites cannot collide once both
files land in the same downloads folder.

**Import** is upload → preview → confirm; nothing is written until the
preview is confirmed. The whole flow renders inside the plugin's own
`.wrap` — never a standalone page — so it never leaves the admin chrome.

1. `admin_post_jpkcom_allow_blocks_import_preview` checks
   `manage_options` and its own nonce, verifies the upload with
   `is_uploaded_file()`, caps it at `JPKCOM_ALLOW_BLOCKS_IMPORT_MAX_BYTES`
   (1 MB), then hands the raw JSON to `jpkcom_allow_blocks_parse_import()`.
   That function rejects, in order, non-array JSON, a missing/wrong
   `schema`, and a missing/non-array `roles` — every rejection path leaves
   `settings` empty and returns a short **error code**
   (`invalid-json`, `bad-schema`, `no-roles`, ...) rather than translated
   text, so nothing is read from or written to the option on any of these
   paths. On success, the sanitised settings and the count of entries
   `jpkcom_allow_blocks_count_rejected()` found invalid are stashed together
   in a transient keyed by a random token; the redirect carries only that
   token.
2. `jpkcom_allow_blocks_render_import_preview()` reads the token back,
   shows `jpkcom_allow_blocks_import_preview()`'s counts plus a warning
   naming how many entries were rejected (if any), and a confirm form that
   carries only the token — never the payload — back to the browser.
3. `admin_post_jpkcom_allow_blocks_import_apply` re-reads the same
   transient by token, merges the stashed settings over the current ones
   and saves; if the stashed rejection count was greater than zero, the
   post-save redirect carries it too, so the settings screen can still show
   "N entries in the file were invalid and were ignored" after the import
   is applied, not only during the preview.

### Import errors and other notices travel as codes, not free text

`jpkcom_allow_blocks_import_error_redirect()` puts a short code (not a
message) in the `jpkcom-ab-import-error` query argument.
`jpkcom_allow_blocks_import_error_message()` in `admin-page.php` is the only
place that maps a code to translated text; a code it does not recognise is
ignored — no notice is shown — rather than falling back to something
generic. This is deliberate: an earlier version put the translated message
itself in the query string, which a crafted link could use to put arbitrary
words in front of an administrator (not XSS, since it was escaped on
output, but still content the plugin did not choose).

### The merge unit is the role, not the block

`jpkcom_allow_blocks_merge_import()`: for every role slug present in the
incoming file, that role's **entire** deny list replaces what is currently
stored; a role absent from the file is left completely untouched. There is
no per-block union or diff across files. A role in the file that does not
exist on this site (`wp_roles()` has no such slug) is **stored anyway**,
for the identical reason a block from a deactivated plugin is kept — the
role may be created later, or belong to a plugin that is currently off.
`labels` are merged with the incoming file winning on keys it contains.

`jpkcom_allow_blocks_import_preview()` takes the live block registry as an
explicit `$known_blocks` parameter rather than reading
`WP_Block_Type_Registry` itself, so it stays a pure, easily-tested function;
the caller (the preview handler) always passes
`array_keys( WP_Block_Type_Registry::get_instance()->get_all_registered() )`.
`unknown_blocks` names any block mentioned in the incoming file's `roles`
that is not in that registry snapshot — including a block already present
in the *current* settings, since a plugin that is currently switched off
still leaves its name in storage, and this is precisely the case the
warning exists to surface.

---

## Abilities API (since 3.1.0)

`includes/abilities.php` registers one read-only ability,
`jpkcom-allow-blocks/list-allowed-blocks`, in the `jpkcom-content` category the sibling JPKCom
plugins share. Loaded in the **always** list, not the `is_admin()` one: abilities answer over REST
and MCP, where `is_admin()` is false.

### The effective answer comes from the filter, never from the option

```php
$effective = jpkcom_allow_blocks_filter_allowed( true, null );
```

That is the function registered on `allowed_block_types_all`, invoked with the value core passes
when nothing has restricted the editor yet. Its result is literally what the editor would be handed.
Re-deriving it from the stored settings would create a second rule, and two rules here disagree in
ways that matter:

- **The blocked set is the INTERSECTION across a user's roles**, not the union. Measured: with
  `editor` blocking `core/html, core/shortcode, core/file` and `author` blocking
  `core/html, core/shortcode, core/video`, a user holding both is blocked from **two** blocks, not
  four. A union would have told a caller that `core/file` is forbidden when it may insert it.
- **A single role with an empty deny list lifts the restriction entirely.** Measured:
  `editor + contributor` is blocked from nothing at all.
- **The exemption is `manage_options` and is itself filterable**, so a site can move it. Checking
  the capability directly here would report the wrong answer on such a site;
  `jpkcom_allow_blocks_is_exempt()` is called instead.

`tests/test-abilities.php` asserts each of these structurally, and mutating the code to derive the
list from the option or to check `manage_options` directly reddens exactly the corresponding
assertion.

### Verified against the filter, not against intent

On a WPML-free 7.0.3 instance, four user constellations — one role, two roles with overlapping deny
lists, two roles where one lists nothing, and an administrator — each had the real
`allowed_block_types_all` filter applied and the result compared with the ability's answer for that
same user. Zero disagreements, and both non-obvious rules confirmed on the numbers.

> `jpkcom_allow_blocks_all_block_names()` takes `array $settings` but requires the **sanitised**
> shape: it reads `$settings['roles']` and `$settings['labels']` unguarded, so a raw `[]` is a
> TypeError. Always pass `jpkcom_allow_blocks_get_settings()`.

### Exposure

Default capability **`edit_posts`**: the answer is only meaningful to someone who edits content, and
it reports how every role is restricted. `JPKCOM_ALLOW_BLOCKS_ABILITIES = false` in `wp-config.php`
suppresses registration; `jpkcom_allow_blocks_ability_capability` and
`jpkcom_allow_blocks_ability_meta` narrow it further.

**`required_capabilities` (WordPress 7.2, since 3.1.5).** The registration loop also declares the capability as `required_capabilities`: `jpkcom_allow_blocks_ability_required_capabilities()` returns `[ jpkcom_allow_blocks_ability_capability_name() ]`, the same filtered value the permission callback checks. Core checks each declared capability with `current_user_can()` before the permission callback, which stays; on a missing one `wp_ability_permission_result` receives `false`. The REST list and `wp_get_abilities()` accept `has_required_capabilities=true` and then return only what the current user may run, and every REST item carries a `required_capabilities` field.

- **Read once, at registration.** The registry initialises at the earliest during `init`, so a filter callback added in a plugin file or a theme's `functions.php` counts. One added later still reaches the permission callback and can narrow the capability there, but it cannot loosen it below the declared one, because core checks both.
- **Only on 7.2.** Gated on `method_exists( 'WP_Ability', 'get_required_capabilities' )`. On 7.0 and 7.1 `WP_Ability` reports the unknown property through `_doing_it_wrong()` (measured on 7.0.3 and 7.1.5: the notice comes, the ability still registers), so nothing is declared there.
- **A blank capability declares nothing.** Core throws on a list that holds an empty or whitespace-only string, and the whole registration would fail; the permission callback still refuses everyone in that case.
- Tests: `tests/test-required-capabilities.php` runs in three processes (no `WP_Ability`, the 7.1 shape, the 7.2 shape) and asserts, for every filter value, that the declared list is exactly the capability the permission check asks `current_user_can()` for. Red against 3.1.4. Measured on 7.2-RC6 with a subscriber, contributor, author and administrator: the `has_required_capabilities` list, the REST list and the set the plugin's own permission callback allows were identical for every role; on 7.0.3 the plugin registers without `_doing_it_wrong()`.

> **3.1.0 shipped this kill switch broken.** This file and `README.md` both documented
> `JPKCOM_ALLOW_BLOCKS_ABILITIES`, while `jpkcom_allow_blocks_abilities_enabled()` checked the
> run-together `JPKCOM_ALLOWBLOCKS_ABILITIES`. Following the documentation therefore did nothing,
> silently: measured against the 3.1.0 file, defining the documented constant as `false` still left
> the gate returning `true`. Since 3.1.1 both spellings are honoured, the documented one being
> authoritative and the 3.1.0 one kept so a site that diagnosed the discrepancy itself does not break
> on update.
>
> **The naming here is genuinely split** — that is how the slip survived review, and it is worth
> knowing before adding the next constant. The main file uses `JPKCOM_ALLOW_BLOCKS_*` (`VERSION`,
> `PATH`, `IMPORT_MAX_BYTES`); the two other constants in `abilities.php` run the words together
> (`JPKCOM_ALLOWBLOCKS_ABILITY_CATEGORY`, `_ABILITY_INPUT_KEYS`). Writing the local spelling for a
> constant documented in the other one was the natural mistake to make. Neither family is being
> renamed: both are public API by now.
>
> `tests/test-abilities.php` guards this by **calling the gate**, once per spelling in its own
> process via `tests/fixture-kill-switch.php`, since a constant cannot be undefined once set. A
> substring check over the source would not do — it cannot tell a live `defined()` call from one
> inside a comment, and the bug was precisely a constant that appeared in the file while being read
> by nothing. The baseline case (no constant defined, gate open) is asserted too, because without it
> all three checks would pass on a gate that was simply always closed.

> **The Abilities API messages stay English, in every language** — they are read by MCP clients and
> agents, and their wording is the feature. Do not read an empty `msgstr` on an `abilities.php`
> string as a backlog.

## Constants

| Constant | Value | Purpose |
|----------|-------|---------|
| `JPKCOM_ALLOW_BLOCKS_VERSION` | matches the header `Version:` | Plugin version (sync with header/README/phpdoc.xml) |
| `JPKCOM_ALLOW_BLOCKS_PATH` | `plugin_dir_path( __FILE__ )` | Base path used to require the modules and enqueue assets |
| `JPKCOM_ALLOW_BLOCKS_IMPORT_MAX_BYTES` | `1048576` (1 MB) | Upper bound checked before an import file is read |
| `JPKCOM_ALLOW_BLOCKS_ABILITIES` | undefined | Site-defined kill switch: `false` suppresses the ability registration. The documented, authoritative spelling |
| `JPKCOM_ALLOWBLOCKS_ABILITIES` | undefined | The spelling 3.1.0 actually read. Still honoured for compatibility; do not document it as the one to use |
| `JPKCOM_ALLOWBLOCKS_ABILITY_CATEGORY` | `jpkcom-content` | Ability category, registered first-wins across the sibling JPKCom plugins |
| `JPKCOM_ALLOWBLOCKS_ABILITY_INPUT_KEYS` | map | Top-level input keys per ability, cross-checked against the registered schema by the tests |

---

## File Structure

```
jpkcom-allow-blocks/
├── jpkcom-allow-blocks.php          ← Main: header, constants, textdomain, updater bootstrap, module loading
├── includes/
│   ├── settings-store.php           ← Read/write/validate the option (single source of truth)
│   ├── block-filter.php             ← allowed_block_types_all, exemption, intersection
│   ├── admin-page.php                ← Menu, matrix rendering, save handler
│   ├── import-export.php             ← Export download, import parse/preview/apply
│   └── class-plugin-updater.php     ← GitHub auto-updater (namespace: JPKComAllowBlocksGitUpdate)
├── assets/
│   ├── admin.css, admin.js          ← Settings screen styling and client-side filters
│   └── banner-*.avif                ← wp-admin plugin card banners
├── languages/                        ← .pot, .po/.mo/.l10n.php for de_DE and de_DE_formal
├── tests/                            ← Standalone test-*.php, no WordPress required
├── .github/workflows/release.yml    ← Build ZIP, manifest, PHPDoc, deploy to gh-pages (on tag push)
├── phpdoc.xml                        ← phpDocumentor config
├── README.md                         ← Public readme (source for the WP plugin modal)
├── CLAUDE.md                         ← This file
├── LICENSE                           ← GPL-2.0-or-later
└── .gitignore
```

---

## Localisation

Every user-facing string in `includes/*.php` (and the pre-existing strings
in `class-plugin-updater.php`) goes through `__()`/`esc_html__()`/
`esc_attr__()` under the `jpkcom-allow-blocks` text domain. `assets/admin.js`
has no user-facing text of its own (it only toggles CSS classes), so there
is nothing to translate on the JS side and no `wp_set_script_translations()`
call.

`de_DE` (informal) and `de_DE_formal` (`Sie` forms) catalogues ship in
`languages/`. To regenerate after adding or changing a string:

```bash
# Sync the plugin into a DDEV instance that has WP-CLI (excludes .git, .github, CLAUDE.md, docs):
rsync -a --exclude='.git' --exclude='.github' --exclude='CLAUDE.md' --exclude='docs' \
  jpkcom-allow-blocks/ <ddev-docroot>/wp-content/plugins/jpkcom-allow-blocks/

# From inside the DDEV project:
ddev wp i18n make-pot wp-content/plugins/jpkcom-allow-blocks \
  wp-content/plugins/jpkcom-allow-blocks/languages/jpkcom-allow-blocks.pot \
  --slug=jpkcom-allow-blocks --exclude=tests,docs --allow-root

# Update the two .po files by hand (new/changed msgids only), then:
ddev wp i18n make-mo wp-content/plugins/jpkcom-allow-blocks/languages --allow-root
ddev wp i18n make-php wp-content/plugins/jpkcom-allow-blocks/languages --allow-root
```

**Never merge `.po` files with `msgcat --use-first`** — it takes the first
file's header wholesale and silently drops `Plural-Forms`, which breaks
plural handling for every string in the merged file even though nothing
about the merge looked wrong. To carry existing translations forward into a
freshly generated `.pot`, use `msgmerge --compendium` instead, and always
verify afterwards that `Plural-Forms` and `Language` are still present:

```bash
grep -E '^"(Plural-Forms|Language):' languages/jpkcom-allow-blocks-de_DE.po
```

---

## Plugin Updater

**Family updates (updater 1.5.0).** WordPress only runs the code of active plugins, so the updater copy inside an inactive JPKCom plugin never runs and that plugin was never offered an update. Since 1.5.0 every copy registers in a shared registry (`$GLOBALS['jpkcom_git_updater_registry']`); the copy with the highest `UPDATER_VERSION` is elected leader (ties: the first registered) and serves every installed JPKCom plugin, active or inactive. A plugin counts as JPKCom when its Plugin URI is `https://github.com/JPKCom/<slug>` and it sits in the canonical `<slug>/<slug>.php` layout. The leader provides the update rows with icons, "View details" and the SHA-256 gate (`upgrader_pre_download` at priority `PHP_INT_MAX - 100`, which also hashes a package an earlier filter supplied instead of trusting it). All other 1.5+ copies stay passive; a plugin whose pre-1.5 copy is loaded keeps serving itself and the leader leaves it alone.
- Package URLs are removed before the update transient is stored (`pre_set_site_transient_update_plugins`) and re-injected on read. A request in which no 1.5+ copy is loaded therefore finds an empty package and core refuses the update ("Update package not available") instead of installing an unverified ZIP.
- Version-control checkouts (`.git`, `.svn`, `.hg`, `.bzr` as a directory **or a file** - in a Git worktree or submodule `.git` is a file; since updater 1.5.1, like WordPress 7.2's automatic updater; only the plugin's own directory, not its parents; core's `automatic_updates_is_vcs_checkout` filter applies) and renamed folders (e.g. `<slug>-main`) are told about a new release but never get a package (core shows "Automatic update is unavailable for this plugin", and the gate refuses an update through a stale row with core's `no_package` error): an update would wipe the working tree, or unpack into `<slug>/` and orphan the active plugin.
- Installs without a plugin name (`wp plugin install <url>`, the details modal) are claimed by the asset's file name `<slug>.zip`, as in 1.4, so every URL GitHub serves for a release asset (`releases/latest/download/`, any case, `www.`, `http`, a query string) must match the manifest checksum.
- Manifests are fetched while rendering update data only for users with `update_plugins`, in cron and in WP-CLI; an interactive request fetches at most 5 uncached manifests, and a host breaker (`jpk_git_update_host_fail`, 15 min) stops further reads after a transport error, a 429/5xx or a fetch slower than 3 s. Installs, updates and the details modal always may fetch: since 1.5.2 also within the hour after a failed fetch (`…_fail` holds back reads only), and an unreachable manifest is reported neutrally, not as a security problem. Core deletes the stored update data after a failed update, too, so a second click would find no row and answer "The plugin is at the latest version", and `wp plugin update <plugin>` "already updated"; for the plugin an update request or that command names (`is_update_requested()`; not `--all`, `--dry-run`, `--version`) the read may therefore ask like an action, and without an answer it adds a row without package for this request only. After an action got no answer from the host, the rest of that request does not ask again. The manifest cache (`jpk_git_update_<md5(slug)>`, shared with older copies) lives 24–30 h, spread per plugin.
- Multisite: at least one JPKCom plugin with updater 1.5+ must be network-active or active on the main site. A plugin that is active only on a subsite cannot serve updates (nothing is offered; nothing unverified is installed).
- **No DNS lookup outside a real request (1.5.2).** `wp_http_validate_url()` calls `gethostbyname()`, which PHP does not cache; the constructor used it in every request, so ten plugins cost ten lookups per page view and about 10 s each with a dead resolver, and then no copy registered - no checksum gate either. The constructor compares the manifest URL with `https://jpkcom.github.io/<slug>/plugin_<slug>.json` as text; package, banner and icon URLs are checked by pattern. The resolved address is still checked by `wp_safe_remote_get()` and `download_url()` at the moment of the request. Do not bring `wp_http_validate_url()` back into the class.
- **"Check again" (1.5.2)** (`load-update-core.php` with `force-check=1`, `update_plugins`, at most once a minute because the link has no nonce) lifts the failure markers and replaces every member's cached manifest in that request, starts no fetch after 12 s and stops at the host breaker. Slugs not reached stay in the site transient `jpk_git_update_recheck` (`at`, `due`); normal reads and cron fetch them under their usual limits, and the next click starts with them. A cached manifest is replaced, never deleted: a known update stays on offer when the host is down. A plugin whose loaded copy is older than 1.5 is not covered.
- Covered by `tests/test-updater-family.php`, identical in every JPKCom plugin (272 checks, red against 1.4.0; the three Git-worktree checks are red against 1.5.0, the sections marked 1.5.2 against 1.5.1; `UPDATER_OLD_FILE=<older updater>` also runs a real older copy beside it, in both load orders). Measured live on WordPress 7.1.3, single site and multisite.

- **Namespace:** `JPKComAllowBlocksGitUpdate\JPKComGitPluginUpdater`
- **Manifest URL:** `https://jpkcom.github.io/jpkcom-allow-blocks/plugin_jpkcom-allow-blocks.json`
- Shared JPKCom updater (downstream copy of upstream `jpkcom-post-filter`; do not edit per-plugin). SHA256 verification, `wp_safe_remote_get()`, URL validation, race-condition lock, 24 h cache, timing-safe `hash_equals()`. Checksum verification is **mandatory**: a missing or unfetchable `checksum_sha256` aborts the update instead of installing unverified code. The verified temp file is returned from `upgrader_pre_download`, so WordPress installs exactly the bytes that were hashed (no second download). Failed manifest fetches are negatively cached for 1 h.
- Hooks: `plugins_api`, `site_transient_update_plugins`, `pre_set_site_transient_update_plugins` (priority `PHP_INT_MAX`), `upgrader_process_complete`, `deleted_plugin`, `upgrader_pre_download` (priority `PHP_INT_MAX - 100`).

---

## Release Workflow

**Actions are pinned to commit SHAs.** Every `uses:` line in `.github/workflows/` references a 40-character commit SHA instead of a tag (`@v4`), with the version as a trailing comment. A tag is a movable pointer and can be repointed; a SHA cannot. Since the release workflow builds the plugin ZIP **and** the SHA256 checksum the auto-updater trusts, a compromised action would ship a tampered ZIP together with a matching checksum — the checksum secures the transport, the pinning secures the build. `.github/dependabot.yml` keeps the pins current weekly in one combined PR; when updating, always change the SHA *and* the version comment together.

**CI** (`.github/workflows/ci.yml`) runs on every pull request *and* on every push to `main` — a required status check only covers pull requests, so a direct push with bypass rights would otherwise skip the checks entirely. It runs `php -l` over all PHP files; flags invalid named arguments to internal PHP functions (catches `sprintf(format:, values:)` → `ArgumentCountError`, which `php -l` does not see); validates the YAML of every `.github` file; asserts every action is pinned to a 40-character commit SHA; and executes `tests/test-*.php` where present. It also checks that the version is the same everywhere (`.github/check-versions.sh`, identical in every JPKCom plugin). **A tag is built only after these checks:** `release.yml` calls this workflow first (`workflow_call`), and its build stops before anything is published unless the tag equals all version places and the changelog has no "unreleased" heading left. **Everything is built and checked before anything is published:** `.github/release-manifest.py` reads the metadata only above the first `## ` heading of `README.md`, writes all JSON with `json.dumps()` and compares the finished manifest with the tag and the ZIP; only the upload and the deployment follow. Until December 2026 the manifest was put together as text after the release was public, and one double quote in a `**Word:** text` line anywhere in the README would have left a public version that no site is ever offered. If the upload or the deployment fails, "Re-run failed jobs" on that run completes the release, no new version needed: the same commit gives the same ZIP and checksum. Do that only for the newest tag; the run of an older one would deploy the older manifest. Covered by `tests/test-release-checks.php`, identical in every JPKCom plugin.

**Dependabot auto-merge** (`.github/workflows/dependabot-auto-merge.yml`) merges only `semver-patch` and `semver-minor`, and only PRs from `dependabot[bot]` in this repo — never from forks. Major updates get a comment and stay manual. Two repo settings are prerequisites, otherwise this is useless or outright dangerous: "Allow auto-merge" must be enabled, and branch protection must list `CI / Lint & Guards` as a **required status check** — without it `gh pr merge --auto` merges *immediately*, since there is nothing left to wait for. Together with `cooldown: default-days: 7` no action release is adopted during its first week.

Triggered by **pushing a `v*` tag**; the workflow creates the GitHub release automatically. Pipeline: setup PHP/Python/Pandoc/GraphViz → README metadata → slug-named ZIP (excludes `tests`, `docs`, `CLAUDE.md`, `phpdoc.xml`, among others — `languages/` and `includes/` ship) → SHA256 → `plugin_<slug>.json` manifest → PHPDoc → check of the finished manifest against the tag and the ZIP → upload ZIP + `.sha256` → deploy to `gh-pages`. The documentation page (`index.html` there) is README.md through `.github/docs-page.html` and `.github/docs-page.lua`, styled by [JPKCSS](https://jpkcom.github.io/jpkcss/); both files are identical in every JPKCom plugin.

---

## Tests

`tests/test-*.php`, one file per module, each standalone — no WordPress
bootstrap. Every file stubs the WordPress functions its module calls
(`sanitize_key()`, `current_user_can()`, `wp_roles()`, etc.), requires the
module directly, and asserts against its functions:

- `tests/test-settings-store.php` — sanitiser edge cases (invalid role
  slugs, invalid block names, type coercion), the read/write round trip,
  `jpkcom_allow_blocks_blocked_for_roles()`'s intersection rule across
  multiple roles (including a user whose second role blocks nothing), and
  `jpkcom_allow_blocks_count_rejected()` against a mix of valid and invalid
  role and label entries.
- `tests/test-block-filter.php` — all four incoming `allowed_block_types_all`
  values (`true`, an array, `false`, an empty array), the administrator
  exemption and the `jpkcom_allow_blocks_is_exempt` override, and that an
  unconfigured plugin returns its input completely unchanged.
- `tests/test-admin-page.php` — `jpkcom_allow_blocks_block_rows()`'s
  registry/settings union and sort order, `jpkcom_allow_blocks_editable_roles()`
  (including that a role slug `sanitize_key()` would change is never
  offered), and `jpkcom_allow_blocks_apply_form()`'s save-difference rule:
  saving a form that only rendered a subset of rows must not touch the rows
  it did not render. Also covers the two ways an unregistered row can be
  removed for good — an explicit `forget[...]` tick, and the automatic
  label drop once a row is blocked by no role and not registered — and that
  a registered block's label always comes from its own title.
- `tests/test-import-export.php` — the export/import round trip, the
  export filename carrying the site host, the per-role merge unit (role in
  file replaces, role absent stays untouched, unknown role slugs are kept),
  `jpkcom_allow_blocks_import_preview()`'s counts against the live block
  registry, the stable error codes `jpkcom_allow_blocks_parse_import()`
  returns for each rejection path, and that its `rejected` count matches
  the number of invalid entries in the file.

- `tests/test-save-form.php` — the save handler itself: renders the page,
  submits what a browser would submit, optionally cut at `max_input_vars` (at
  every position within a row and at the end), and compares the stored
  permissions. Also the JSON field, broken JSON and roles added while the form
  was open, and a form opened before the update. 34 cases, 15 of them red
  against 3.1.5.

`tests/fixture-kill-switch.php` is **not** a suite and is deliberately not named
`test-*.php`, so neither CI nor the loop below picks it up. It exists to be run
as a subprocess by `test-abilities.php`'s kill-switch checks: it stubs the gate's
dependencies, defines at most one kill-switch constant, and prints the resulting
boolean. Anything added to `tests/` that is not itself a suite must follow the
same naming rule.

Run them all locally:

```bash
for t in tests/test-*.php; do php "$t" || echo "FAILED: $t"; done
```

Not covered by this harness: the import and export `admin_post_*` handlers (they
need `$_FILES`, `wp_die()`, real nonces) and the settings screen's client-side
JS. Both need a real WordPress instance to exercise end to end. For 3.2.0 the
JS was run in Chromium on WordPress 7.2 with WooCommerce and
`max_input_vars` 1000: saving with and without JavaScript, after the back
button, with an active filter, and the search field's clear button.

---

## Security Checklist

- `declare(strict_types=1)` in every PHP file, direct-access guard
  (`defined( 'ABSPATH' )` / `defined( 'WPINC' )`) at the top of every file
- Every write path (`admin_post_jpkcom_allow_blocks_save`,
  `_export`, `_import_preview`, `_import_apply`) checks `manage_options`
  and its own nonce before touching anything
- `jpkcom_allow_blocks_sanitize_settings()` is the only path into the
  option: role slugs through `sanitize_key()`, block names against the
  WordPress block-name grammar, labels through `sanitize_text_field()` and
  length-capped
- Import uploads are checked with `is_uploaded_file()` and capped at
  `JPKCOM_ALLOW_BLOCKS_IMPORT_MAX_BYTES` (1 MB) before being read
- The restriction is an editor-UI convenience, not a security boundary —
  see "Blocks that are invisible to PHP" above
- Updater: SHA256 verification + URL validation (audited separately)

---

## Release Checklist

1. Bump version in: header `Version:` + `Stable tag:`, `JPKCOM_ALLOW_BLOCKS_VERSION`, `README.md`, `phpdoc.xml`
2. Add a `### x.y.z` block to `## Changelog` in `README.md`
3. If any user-facing string changed, regenerate the `.pot` and update both
   `.po` files (see Localisation above) before tagging
4. Commit, tag `vx.y.z`, push the tag → the workflow builds and publishes everything
