# MCP WordPress

Plugin and scripts for building Elementor sites through Elementor MCP with Claude.

## Set up a new site
1. Elementor 4+ installed, MCP access turned on (Elementor > MCP).
2. Upload and activate `wp-plugins/html-sections-mcp.zip`.
3. Create an application password (Users > Profile > Application Passwords, or Elementor's Generate Prompt).
4. In the Claude cloud environment settings add `WP_URL`, `WP_USER`, `WP_APP_PASSWORD`.
5. Start a session on this repo and say what to build. See `CLAUDE.md` for details.
