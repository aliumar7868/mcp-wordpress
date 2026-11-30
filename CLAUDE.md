# MCP WordPress toolkit

Tools for building and editing Elementor sites through the site's Elementor MCP endpoint
(`<site>/wp-json/mcp/mcp-adapter-default-server`).

## Connecting to a site
- Credentials come ONLY from environment variables: `WP_URL`, `WP_USER`, `WP_APP_PASSWORD`.
  Never ask the user to paste a password into chat, never write credentials into files or commits.
- In cloud sessions the MCP server is usually not loaded as tools. Call it directly with `tools/wpmcp.py`
  (`init()`, `tool(name, args)`, `ability(name, params)`).
- First call: check the plugin is active, e.g. `tool('mcp-adapter-get-ability-info', {'ability_name': 'html-sections/list'})`.
  If it is missing, ask the user to install `wp-plugins/html-sections-mcp.zip`.

## Site requirements
- Elementor 4+ with MCP turned on (Elementor > MCP page).
- Plugin `wp-plugins/html-sections-mcp.zip` active. It adds:
  - `html-sections/add-to-draft`: append full width, zero padding containers each holding one HTML widget
    to a DRAFT page (refuses published pages and the homepage). Verifies stored HTML by sha256.
  - `html-sections/list`: read a page's containers, HTML widgets and checksums, slug, status, template.
  - `html-sections/page-css`: per page CSS printed in that page's head (use for layout fixes; Elementor page
    custom_css is NOT rendered on these sites).
  - `html-sections/replace-in-widget`: replace text that occurs exactly once inside one HTML widget, on any page.
- Elementor's own V4 tools cannot create a plain HTML widget; do not substitute other widgets.

## Building pages from an export zip
Export layout: one folder per page (folder path = URL), `NN-name.html` widgets, `schema.html` last,
`PAGES-AND-SLUGS.csv` listing pages, parents and slugs. Skip `00-preview.html` and `seo-and-notes.txt`.
- Run `python3 tools/build_pages.py <export folder>` from a scratch folder. Creates drafts with the right title,
  parent, slug and homepage template (`default` unless the homepage says otherwise), fills widgets, verifies
  every widget. Resumable via `state.json`. Edit `SKIP` for pages that already exist.
- Check first for slug clashes (e.g. WordPress sample "privacy-policy") and parents that do not exist
  (e.g. `/locations/...` with no `/locations/` page); ask the user how to handle them.
- Do not publish, and do not set Rank Math or SEO fields, unless asked.

## Known fixes
- "Plain" heroes (`.P-hero--plain`, no background photo) inherit a tall min-height and look empty on top. Fix with
  `html-sections/page-css`:
  `.P-hero.P-hero--plain{min-height:0 !important;justify-content:flex-start !important;}`
  `.P-hero.P-hero--plain .P-hero__inner{padding-top:clamp(32px,4vw,56px) !important;}`
  where `P` is the page's class prefix (e.g. `hlg-rv`).
- Hero photos: upload with `elementor-request-media-upload` (local file) rather than `elementor-upload-media`
  (sideloads get shrunk). Pexels direct URLs work:
  `https://images.pexels.com/photos/<id>/pexels-photo-<id>.jpeg?auto=compress&cs=tinysrgb&fit=crop&w=<W>&h=<H>`.
  Then swap the `src`/`alt`/`width`/`height` with `html-sections/replace-in-widget`.

## Keep token use low
- Batch work in one script; print one line per page; no screenshots or image previews unless asked.
- Find stock photos with a few targeted web searches, not by browsing large pages.
- Verify with text checks (curl the live page and grep), not images.
