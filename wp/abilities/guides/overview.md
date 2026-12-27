# Awesome XP — Authoring Overview & Workflow

Awesome XP exposes 32 abilities through the WordPress Abilities API and MCP Adapter to let AI agents develop services, apps, and Gutenberg blocks safely and reliably.

## The Agent Lifecycle
Every agent must follow this exact progression:
**orient → discover → validate → preview → save draft → publish**

Agents never write live artifacts directly. All authoring operations create or update drafts. Promotion to live is handled via the separate `awesome/version-publish` lifecycle ability. After publishing or changing modules, tokens or apps, call `awesome/cache-flush` so the change shows on live pages.

## Core Rule: Reuse Before Creating
When requested to build a UI element or block:
1. **Tokens**: Can existing `awx` design tokens satisfy the styling?
2. **Modifiers**: Can an existing block variation or modifier class handle the design?
3. **Patterns**: Can registered blocks be composed into a block pattern (`awesome/pattern-create`)?
4. **New Block**: Only create a new Gutenberg block (`awesome/block-create`) as a last resort.

## Available Guide Topics
Pass any of the following topic slugs to `awesome/guide-read`:
- `overview`: This overview document and topic index.
- `lifecycle`: Execution lifecycle and 4-stage processor order.
- `syntax`: Shortcode syntax, casting prefixes, and variable syntax.
- `scopes`: Module, template, and block scoping rules.
- `safety`: SQL safety, the `esc` library, and parameterization.
- `css-tokens`: The Awesome CSS Design System two-layer token model.
- `block-css`: Dynamic Gutenberg Blocks (DGB) architecture: Single-File Components (SFC), `@layer blocks` styling, repeaters, InnerBlocks, dynamic sidebar, and cache tooling.
- `wal-engine`: Website Assembly Language (WAL) declarative page composition, AST transpilation, pattern resolution, and reverse decompilation (`awesome/wal-compile`, `awesome/wal-decompile`).
- `patterns`: AWX Pattern Bridge: portable JSON pattern manifests, unsynced sync status, dotted slugs, and MCP tooling (`awesome/pattern-export`, `awesome/pattern-import`).
- `pitfalls`: Common architectural, syntax, and block authoring mistakes.
- `shortcodes`: Complete Awesome Enterprise shortcode services directory, parameters, and execution guardrails.
- `cheatsheet`: Template validator cheatsheet, real-world gotchas, and agent authoring rules.
