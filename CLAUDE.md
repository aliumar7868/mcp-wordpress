# MCP WordPress connection

This repo only sets up the connection to a WordPress site's Elementor MCP. Each site is different:
take all instructions for the actual work from the user, not from earlier sites.

## Connecting
- Credentials come ONLY from environment variables: `WP_URL`, `WP_USER`, `WP_APP_PASSWORD`.
  Never ask the user to paste a password into chat, never write credentials into files or commits.
- Endpoint: `<WP_URL>/wp-json/mcp/mcp-adapter-default-server`.
- In cloud sessions the server is usually not loaded as tools. Call it with `tools/wpmcp.py`:
  `init()`, `tool(name, args)`, `ability(name, params)`.
- On first connect: run `tool('mcp-adapter-discover-abilities', {})` and `tools/list` to see what the site offers,
  and report to the user which tools are available before doing any work.

## Optional plugin
`wp-plugins/html-sections-mcp.zip` adds abilities Elementor MCP lacks (raw HTML widgets, per page CSS,
exact text replace in an HTML widget). From v1.4.0 it also adds `native-elementor/*` abilities: read, update,
replace_text, duplicate, move and delete classic V3 or V4 Elementor elements in place, Rank Math SEO fields, image alt
text, per page JSON-LD, and review copies (`native-elementor/review-copy`: edit a draft copy, user reviews,
then publish onto the live page). On published pages, edit the review copy unless the user says to edit live. Only use it if the user installed it; ask before relying on it.
