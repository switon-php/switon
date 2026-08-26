<?php

declare(strict_types=1);

namespace Switon\Llm\Import;

/**
 * One agent config → catalog endpoints. The importer chooses its own files.
 *
 * {@see collect()} is the shared result. A missing file yields empty `sources`.
 * `llm:import` concatenates every importer, then {@see CatalogMerge::collapse()} folds
 * entries that share a protocol and base URL.
 *
 * `sources` — paths that existed.
 * `skipped` — providers that had a base URL and no model name. They are not in `endpoints`.
 * `endpoints` — one connection each:
 * - `name` — provider id, used when the catalog has no provider on that URL yet
 * - `class` — `{@see \Switon\Llm\OpenAi}` or `{@see \Switon\Llm\Anthropic}`
 * - `baseUrl` — canonical URL from {@see CatalogMerge::canonical()}
 * - `apiKey` — literal key, or `''` when absent. Not a shell command
 * - `models` — wire model ids
 * - `description` — which agent contributed the entry
 * - `windows` — optional model id => context tokens. Written as `window` when that catalog model has none
 */
interface ImporterInterface
{
    /**
     * @return array{sources: list<string>, skipped: int, endpoints: list<array{name: string, class: string, baseUrl: string, apiKey: string, models: list<string>, description: string, windows?: array<string, int>}>}
     */
    public function collect(): array;
}
