---
name: online-resources-curation
description: Guidance for browsing, auditing, and managing school and class OnlineResources hubs, links, and QR codes via MCP.
---

# OnlineResources MCP Workflow

1. **Students & general lookup:** Call `online-resources-browse-tool` or read `module://online-resources/hub-directory` for published links visible to the caller's school and classes.
2. **Administrators:** Use `online-resources-list-hubs-tool` to inspect active and inactive categories/links, `online-resources-export-qr-tool` for QR payloads, and `online-resources-manage-category-tool` / `online-resources-manage-link-tool` for changes (always confirm mutations first).
3. **Faculty:** Use `online-resources-manage-class-links-tool` with `action: "list"` first to inspect assigned classes before creating, updating, or deleting links.
4. **URL safety:** Only valid `http://` and `https://` URLs are permitted.
