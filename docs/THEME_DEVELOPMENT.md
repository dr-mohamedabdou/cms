# Theme Development

Status: **Implemented in Phase 8** (approved by the owner on 2026-12-12; not yet released), except where §0 says otherwise. This defines the Release 1 theme contract; the decisions are in ADR-027.

## 0. What is implemented

- **Implemented:** the manifest and its validation (§3), the template hierarchy and selectable templates (§4), child themes (one level), asset publishing, theme settings with a generated admin form (types `color`, `boolean`, `text`, `select`, `media`), menu locations and regions, and the bundled `default` theme.
- **Functions available today:** `t`, `url`, `url_path`, `home_url`, `search_url`, `asset`, `core_asset`, `render_blocks`, `field`, `query`, `media`, `media_list`, `menu`, `region`, `region_has_blocks`, `language_switcher`, `seo_head`, `format_date`, `format_datetime`, `iso_date`, `format_number`, `csp_nonce` and `hook` (`hook('head')` and `hook('body_end')` print what active plugins add; PLUGIN_DEVELOPMENT.md §5; keep `hook('head')` in the layout's `<head>`, where the directory module links the stylesheet of its chart and lists, ADR-039). Active plugins with the `twig.extensions` capability add functions named `{slug_with_underscores}_{name}`. `theme.settings` holds the theme's settings.
- **Accepted by the validator but not applied yet:** `image_sizes`, `supports.block_styles` and `supports.dark_mode`.
- **Added in Phase 10:** every theme renders in the Twig sandbox (§9), and themes can be uploaded as zip files, optionally signed, under the install policy (§10). Themes carry no `checksums.json`: the CMS records a checksum of the theme folder when it is installed, and `bin/cms integrity:check` and the weekly integrity task (shown under System → Health) report a theme that has changed since.
- **`seo_head()`** prints the title, the description, a `robots` meta (`noindex` and/or `nofollow` from the item's SEO panel, or both while "Discourage search engines" is on), the canonical URL, `hreflang` alternates (left out on `noindex` pages), Open Graph (`og:type`, `og:site_name`, `og:title`, `og:description`, `og:url`, `og:locale` with alternates, `og:image` with its size and alt text), a Twitter card, and the page's JSON-LD (Organization, WebSite, BreadcrumbList, Article) in one `<script type="application/ld+json">` carrying the CSP nonce. Themes must not print these tags themselves (Phase 9, ADR-028). A plugin may move an item page's canonical address to another site or page and add `noindex` or `nofollow` through the `seo.head` filter (ADR-041): `og:url` then follows the canonical address and the page lists no `hreflang` alternates. Search engines' verification codes from the advanced SEO module arrive through `hook('head')`, and its FAQ block renders as a heading of the editor's chosen level (2 to 4, styled `h5`) and a paragraph inside `<section class="advanced-seo-faq">`, so it needs no theme styles.
- **Developing a theme:** assets are published once per version. After changing a file under `assets/`, raise the theme's `version` (or delete `public/assets/ext/theme-{slug}/`) to publish it again.

## 1. Principles

- A theme is **presentation only**: Twig templates, a JSON manifest, translations and static assets. **Themes contain no PHP** (ADR-010). Logic belongs in plugins, which can add Twig functions and filters for themes to use.
- Themes must support **both RTL and LTR**, meet **WCAG 2.2 AA** and be responsive.
- Themes render **structured content**: fields and blocks. They never parse HTML blobs.
- Content-specific URLs, IDs and absolute paths are never hardcoded. Use the provided functions.

## 2. Directory layout

```text
extensions/themes/acme-corporate/
├── theme.json                ← manifest (required)
├── screenshot.webp
├── templates/
│   ├── layouts/base.html.twig
│   ├── index.html.twig       ← final fallback (required)
│   ├── home.html.twig
│   ├── content.html.twig
│   ├── content-page.html.twig
│   ├── content-news.html.twig
│   ├── archive-news.html.twig
│   ├── taxonomy.html.twig
│   ├── search.html.twig
│   ├── 404.html.twig
│   ├── partials/
│   ├── blocks/               ← per-block overrides: blocks/core/image.html.twig
│   └── templates/            ← selectable templates: full-width.html.twig, landing.html.twig
├── patterns/                 ← block patterns: hero.json, or hero.en.json and hero.ar.json (ADR-032)
├── assets/                   ← css/, js/, fonts/, img/  (published to public/assets/ext/theme-acme-corporate/)
└── lang/{ar,en}.json         ← theme UI strings (ICU MessageFormat)
```

## 3. Manifest: `theme.json`

```json
{
  "$schema": "https://cms.example/schemas/theme-1.json",
  "slug": "acme-corporate",
  "name": { "en": "Acme Corporate", "ar": "أكمي للشركات" },
  "version": "1.2.0",
  "requires": { "cms": "^1.0" },
  "parent": null,
  "license": "proprietary",
  "author": { "name": "Acme", "url": "https://acme.example" },
  "supports": { "rtl": true, "ltr": true, "dark_mode": false, "block_styles": ["core/button", "core/quote"] },
  "menu_locations": {
    "primary": { "en": "Primary navigation", "ar": "القائمة الرئيسية" },
    "footer":  { "en": "Footer", "ar": "التذييل" }
  },
  "regions": {
    "sidebar": { "en": "Sidebar", "ar": "الشريط الجانبي" },
    "footer_columns": { "en": "Footer columns", "ar": "أعمدة التذييل" }
  },
  "templates": {
    "page": { "full-width": { "en": "Full width", "ar": "عرض كامل" } },
    "*": { "landing": { "en": "Landing", "ar": "صفحة هبوط" } }
  },
  "image_sizes": { "card": [600, 400, "crop"], "hero": [1920, 800, "crop"] },
  "settings": {
    "primary_color": { "type": "color", "default": "#0b5cab", "label": { "en": "Primary colour", "ar": "اللون الأساسي" } },
    "logo": { "type": "media", "accept": ["image/*"] },
    "show_breadcrumbs": { "type": "boolean", "default": true }
  },
  "assets": {
    "css": ["assets/css/theme.css"],
    "css_rtl": ["assets/css/theme.rtl.css"],
    "js": [{ "src": "assets/js/theme.js", "type": "module", "defer": true }]
  },
  "recommended_plugins": []
}
```

The manifest is validated against a JSON Schema on install and activation. The `settings` schema automatically produces the *Appearance → Theme settings* admin form, with values stored under `theme.{slug}.*`.

## 4. Template hierarchy

For a content item of type `news`, slug `launch`, with chosen template `landing`:

1. `templates/landing.html.twig` (selected template)
2. `content-news-launch.html.twig`
3. `content-news.html.twig`
4. `content.html.twig`
5. `index.html.twig`

Others:

| Context | Resolution order |
|---|---|
| Front page | `home` → `content-page` → `content` → `index` |
| Type archive | `archive-{type}` → `archive` → `index` |
| Taxonomy term | `taxonomy-{tax}-{term}` → `taxonomy-{tax}` → `taxonomy` → `archive` → `index` |
| Search | `search` → `index` |
| Errors | `{code}` (404, 403, 500, 503) → `error` → `index` |

**Child themes:** with `"parent": "cms-default"`, lookup checks the child first, then the parent, for templates, assets and translations.

## 5. Template context and functions

Available in every template:

| Variable / function | Description |
|---|---|
| `site` | `name`, `tagline`, `base_url`, `logo`, `language` (`code`, `locale`, `dir`), `languages` |
| `theme` | `settings`, `slug`, `asset(path)` |
| `item` | Current content item (`title`, `fields`, `blocks`, `excerpt`, `author`, `published_at`, `terms`, `translations`, `url`) |
| `items`, `pagination` | On archives and search |
| `archive` | On a type archive: `title`, `type`, `view` (the chosen view's key, or `null`) and `views`, one `{key, label, url, current}` per view the type declares (ADR-038). Show them as a navigation list with `aria-current="page"` on the current one, as the default theme's `archive.html.twig` does. A type declares up to four `archive_views` (`key`, `label` per language, `where` and `sort` as for `query()`); the first is the archive's default, the others are `?view={key}`. |
| `search` | On the search template *(Phase 15, ADR-034)*: `query`, `total`, `action` (the form's URL), `type` (the chosen type key or `''`), `types` (`key`, `label` of each type with pages), `indexed` (false while the index is first being built) and `results`: one entry per item in `items`, with `entry` (the item, as in `items`), `title` and `snippet`. `title` and `snippet` are lists of segments `{text, mark}`: print `text` escaped and wrap marked segments in `<mark>`, as the default theme's `search.html.twig` does; both are empty when the index did not answer, so fall back to `entry.title`. Include `@core/search-form.html.twig` with `with_types: true` for the type filter. |
| `t('key', {params})` | Theme or core string translation (ICU) |
| `url(item_or_uuid)`, `url_path('/contact')` | Language-aware URLs |
| `asset('css/theme.css')` | Versioned asset URL |
| `render_blocks(item.blocks)` | Renders the block tree (escaped and sanitized) |
| `field(item, 'event_date')` | Typed field value |
| `menu('primary')` | Menu tree for the current language (accessible markup via `{% include '@core/menu.html.twig' %}` or custom) |
| `region('sidebar')` | Renders the blocks placed in a region |
| `media(uuid, 'card')` | Image object (`url`, `width`, `height`, `alt` in the current language, `srcset`) |
| `query({type:'post', limit:3, offset:0, where:{...}, sort:'-published'})` | Live, public items. `where` compares indexed fields (a value, `null` for none, a list, or `{gte:'now', lt:'2027-01-01'}`), and `sort` is `published`, `title` or an indexed field key, `-` for descending; both need `type` (ADR-038, PLUGIN_DEVELOPMENT.md §11). A query the fields cannot answer is logged and returns an empty list. |
| `language_switcher()` | Links to translations of the current item (falls back to the language home) |
| `seo_head()` | Title, meta, canonical, hreflang, Open Graph, JSON-LD |
| `format_date(dt, 'medium')`, `format_number(n)` | Locale-aware (digits and calendar per language) |
| `csp_nonce()` | Nonce for inline scripts |
| `hook('theme.footer')` | Output slot where plugins can inject escaped markup |
| `hook('card_meta', {item: entry})` | In a card of an archive or list: what plugins show for the item, such as an event's date and venue (ADR-038) a person's position (ADR-039) or a document's reference, issue date and status (ADR-040). Show it in place of the publish date when `meta|trim` is not empty, as the default theme's `cards.html.twig` does. |

`base.html.twig` **must** output `<html lang="{{ site.language.code }}" dir="{{ site.language.dir }}">`, `{{ seo_head() }}` in `<head>`, a skip link, `<main id="main">` and `{{ hook('theme.body_end') }}`.

## 6. Blocks in themes

- The core renders each block with `@core/blocks/{type}.html.twig`. A theme overrides a block by providing `templates/blocks/{namespace}/{name}.html.twig`.
- Block style variations (`supports.block_styles`) add a class such as `is-style-outline`. Their CSS is the theme's responsibility.

### 6.1 Block patterns (Phase 13, ADR-032)

A pattern is a set of blocks that editors insert into a page as a copy and then change. Declare each one in `theme.json` with its title in each language, and give its blocks in `patterns/`:

```json
"patterns": {
  "call_to_action": {"en": "Call to action", "ar": "دعوة إلى إجراء"}
}
```

- The key follows the manifest key rule (`a-z`, digits and `_`). The blocks are in `patterns/{key}.{language}.json` (preferred, for example `call_to_action.ar.json`) or `patterns/{key}.json` for every language, as `{"blocks": [...]}`; each block is `{"type", "attrs", "children"}`, as the content API returns it. A declared pattern with no file makes the manifest invalid.
- The blocks are checked as a save would check them, in the content's language. A pattern that fails (an unknown block type, a missing required attribute, a link target that is not allowed) is not offered. A file larger than 256 KiB is ignored. HTML in an `html` block is sanitized, and a pattern with an `html` block is only offered to users with `content.html_raw`.
- A pattern is offered where all its top-level blocks may go: at the top level, or inside a block that takes children (a column, for example).
- A child theme's pattern replaces its parent's pattern of the same key; the others are inherited.
- Inserting copies the blocks. Later changes to the pattern file do not reach pages that used it.
- The default theme ships `call_to_action` and `two_columns` in Arabic and English (`extensions/themes/default/patterns/`).

## 7. RTL / LTR guidelines

- Use CSS logical properties (`margin-inline-start`, `padding-inline-end`, `inset-inline-start`, `text-align: start`).
- If physical properties are unavoidable, ship `css_rtl` (loaded only when `dir="rtl"`).
- Do not mirror icons that carry no directional meaning. Do mirror directional arrows (`[dir=rtl] .icon-arrow { transform: scaleX(-1) }`).
- Choose fonts with good Arabic coverage, and self-host them. External font CDNs are not loaded by default (privacy and offline intranets).
- Test with long Arabic and English strings and with mixed bidirectional text, for example English product names inside Arabic sentences.

## 8. Accessibility checklist (required for themes we ship)

Semantic landmarks, a skip link, a visible focus style (≥ 3:1), keyboard-operable menus (disclosure pattern, `aria-expanded`), contrast ≥ 4.5:1 for text, no information conveyed by colour alone, `prefers-reduced-motion` respected, target size ≥ 24×24 CSS px (WCAG 2.2), form labels and errors announced, an accessible language switcher (`lang`/`hreflang` on each link) and alt text from media translations.

## 9. Security rules

- Auto-escaping is always on. `|raw` is allowed only on values the core marks safe (`render_blocks`, `seo_head`).
- Every theme renders in the **Twig sandbox** (Phase 10, ADR-029 implementation notes). There is no setting to turn it off.
  - Allowed tags: `apply`, `block`, `embed`, `extends`, `for`, `from`, `if`, `import`, `include`, `macro`, `set`, `use`, `verbatim` and `with`.
  - Allowed filters, functions and tests: all the ones the core and active plugins register, except `raw`, `constant`, `source`, `template_from_string` and `dump`.
  - No object methods or properties: templates receive arrays and scalars.
  - A template that breaks these rules is not shown: the page falls back to the core templates and the error is written to the log. Check `storage/logs/` while developing a theme.
- No inline event handlers. Inline `<script>` needs `nonce="{{ csp_nonce() }}"`.

## 10. Packaging

A theme is distributed as a zip with one top-level folder named after its slug, and an optional `signature.json`; the format, limits, signatures and install policy are in PLUGIN_DEVELOPMENT.md §10. Under the `signed_only` policy a Super Administrator can upload a signed theme in *System → Extensions → Upload a package*; it then appears under *Appearance → Themes*. An upload never replaces an existing theme. On activation, the theme's `assets/` are copied to `public/assets/ext/theme-{slug}/{version}/`.

## 11. Starting a theme: `make:theme` (Phase 18, ADR-037)

In a development checkout (`app.env` `development` or `testing`; the command refuses on a production or staging site):

```bash
php bin/cms make:theme acme-corporate --name="Acme corporate" --name-ar="أكمي المؤسسية"
php bin/cms make:theme acme-solo --name="Acme solo" --standalone
```

- **A child theme** (the default; `--parent=SLUG` picks another parent than `default`) has `theme.json` naming its parent, a copy of the parent's front-page template in `templates/` to change, empty `lang/en.json` and `lang/ar.json`, and a README. Every template, asset, setting, menu location and region it does not have comes from the parent (§3). It has no stylesheet of its own: to change the styles, copy `layout.html.twig` from the parent and link the theme's own CSS with `asset()`, or make a standalone theme.
- **A standalone theme** (`--standalone`) is a copy of the parent's templates, assets, patterns and translations, with the parent's manifest settings, under the new slug and name. A child theme cannot be copied this way; copy its parent.
- Either is derived from its source, so it keeps the source's licence (the default theme's is `GPL-2.0-or-later`); the command prints it, and the README records it.
- The command never overwrites anything and writes nothing when it refuses (an invalid slug, an existing theme or a missing source). Activate the new theme under *Appearance → Themes*.
