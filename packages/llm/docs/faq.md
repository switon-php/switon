# LLM FAQ {#llm-faq}

Short answers for setup and lookup.

> **Prerequisites:** [LLM Package](README.md)

## Getting Started {#getting-started}

### How do I send one reply? {#ping}

`bash bin/console llm:ping`, with a name or with no name. No name uses the first model. See [Quick Start](README.md#quick-start).

### Where is the catalog? {#catalog-file}

`~/.switon/llm.yml`. A missing file leaves the catalog empty. Set `file: null` on `Switon\Llm\LlmDiscoveryInterface` to ignore that path and use the app config instead.

### How do I import an existing agent config? {#import}

`bash bin/console llm:import` reads Codex, Claude Code, OpenCode, and Pi. Same protocol and base URL become one provider. An existing file needs `--force`. `--dry` does not write. See [Import](README.md#import).

## Lookup {#lookup}

### Which names work? {#names}

The route, such as `openai/default`, an alias such as `fast`, or an empty name for the first model. Anything else is rejected.

### Why did a later alias vanish? {#first-wins}

The first declaration of a name wins. A later model that repeats it is ignored.

### Does list print the API key? {#secrets}

No.
