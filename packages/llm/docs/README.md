# LLM Package {#llm-package}

`switon/llm` is a named catalog of chat models. Pick one by name, alias, or by leaving the name empty for the first model. The agent loop and thread storage stay outside this package.

**Key features:**

- **Named models:** each entry in `~/.switon/llm.yml` is one model you can call.
- **Aliases:** a short name points at one model. The first declaration wins.
- **Default model:** an empty name uses the first model in the catalog.
- **Two protocols:** OpenAI-compatible chat by default. A connection can ask for Anthropic Messages instead.
- **Commands:** list the catalog, show one model, or send a one-shot reply.

## Installation {#installation}

**Requirements:** PHP 8.3+

```bash
composer require switon/llm
```

On boot the catalog loads from `~/.switon/llm.yml` when that file exists. A missing file leaves the catalog empty. The network call waits until a completion or a stream.

## Quick Start {#quick-start}

Put one model in the catalog:

```yaml
openai:
  apiKey:
  baseUrl: 'https://api.openai.com/v1'
  models:
    default:
      model: 'gpt-4o-mini'
      alias: [main, fast]
```

Then ask for a reply:

```bash
bash bin/console llm:ping main
```

An empty name pings the first model. `llm:list` prints the catalog. `llm:show` prints one model. The API key is not printed.

## Configuration {#configuration}

One connection, one model, is enough. Add another connection when a second host should answer under its own name.

A model key becomes the route `{connection}/{modelKey}`. In the example that is `openai/default`. `alias` adds shorter names for the same model.

Omitted `window` is `128k`. Omitted `image` is on. Omitted `video` is off. The `k` suffix is lowercase.

An `apiKey` line is stored, even when the value is empty. Leave the line out to keep the client default.

To skip the file and declare the catalog in the app instead, set `file` to null on `Switon\Llm\LlmDiscoveryInterface`.

### Import {#import}

`llm:import` reads Codex, Claude Code, OpenCode, and Pi, then writes `~/.switon/llm.yml`.

Codex contributes the active `model` on `model_provider` (`~/.codex/config.toml`). Claude Code contributes `ANTHROPIC_BASE_URL` (`/v1` is added when absent), `ANTHROPIC_MODEL` / the default model variables, and the settings `model` field (`~/.claude/settings.json`, then `settings.local.json`). OpenCode contributes each provider from `providers` or `provider` (`~/.config/opencode/opencode.json`, JSONC allowed); a package containing `anthropic` uses the Anthropic client, `modelID` is the wire id, and `limit.context` is stored as `window`. Pi contributes `~/.pi/agent/models.json` (`openai-completions` and `openai-responses` use the OpenAI client, `anthropic-messages` uses Anthropic) and takes a missing key from `auth.json`. Pi `contextWindow` is stored as `window`.

The same protocol and base URL become one provider, so two agents on one host do not create two entries. A Codex provider that names no model is skipped. MiniMax Claude URLs are rewritten to the Anthropic path this client calls.

An existing catalog is refused unless `--force` is passed. `--force` keeps an existing provider's name and key, and appends model ids that are not already there. `--dry` prints the table and does not write. The key is not printed.

### Option Discovery {#option-discovery}

```bash
bash bin/console config:options 'Switon\Llm\LlmDiscoveryInterface'
```

## Keep in Mind {#keep-in-mind}

- No models means the catalog file is missing, or `file` is null and no providers are bound.
- Name lookup and the TCP/TLS handshake fail after 1.5 seconds. After the first byte, a stream still waits out the idle timeout (default 60 seconds) with no further bytes.
- An unknown name is rejected. It does not fall back to the first model.
- `main` works only when the catalog declares that alias.

## Next {#next}

- **To debug lookup and setup:** [FAQ](faq.md#llm-faq)
- **To understand the trade-offs:** [Design Rationale](design.md#design-rationale)
