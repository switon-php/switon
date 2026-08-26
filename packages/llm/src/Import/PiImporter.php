<?php

declare(strict_types=1);

namespace Switon\Llm\Import;

use Switon\Core\Attribute\Autowired;
use Switon\Core\FilesystemInterface;
use Switon\Core\Json;
use Switon\Llm\Anthropic;
use Switon\Llm\OpenAi;
use Throwable;

use function getenv;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function preg_match;
use function str_starts_with;

/**
 * Pi `~/.pi/agent/models.json`.
 *
 * `api` selects the client: `anthropic-messages` is Anthropic, `openai-completions` and
 * `openai-responses` are OpenAI chat. A key in `models.json` wins; otherwise `auth.json`
 * supplies it. `contextWindow` is stored as `window`. A `$ENV` key is read from the environment.
 * A `!command` key is not run; `auth.json` fills it when present.
 */
class PiImporter implements ImporterInterface
{
    #[Autowired] protected FilesystemInterface $filesystem;

    #[Autowired] protected string $file = '~/.pi/agent/models.json';
    #[Autowired] protected string $authFile = '~/.pi/agent/auth.json';

    public function collect(): array
    {
        if (!$this->filesystem->exists($this->file)) {
            return ['sources' => [], 'skipped' => 0, 'endpoints' => []];
        }

        try {
            $data = Json::parse($this->filesystem->read($this->file));
        } catch (Throwable) {
            return ['sources' => [$this->file], 'skipped' => 0, 'endpoints' => []];
        }
        $providers = is_array($data) && is_array($data['providers'] ?? null) ? $data['providers'] : [];
        $auth = $this->authKeys();

        $endpoints = [];
        foreach ($providers as $name => $provider) {
            if (!is_string($name) || $name === '' || !is_array($provider)) {
                continue;
            }
            $class = $this->clientClass(is_string($provider['api'] ?? null) ? $provider['api'] : '');
            if ($class === null) {
                continue;
            }
            $baseRaw = is_string($provider['baseUrl'] ?? null) ? $provider['baseUrl'] : '';
            if ($baseRaw === '' && $class === Anthropic::class) {
                $baseRaw = 'https://api.anthropic.com/v1';
            }
            $base = CatalogMerge::canonical($class, $baseRaw);
            if ($base === '') {
                continue;
            }
            $models = [];
            $windows = [];
            $rawModels = $provider['models'] ?? [];
            if (is_array($rawModels)) {
                foreach ($rawModels as $entry) {
                    $model = is_string($entry) ? $entry : (is_array($entry) && is_string($entry['id'] ?? null) ? $entry['id'] : '');
                    if ($model === '' || in_array($model, $models, true)) {
                        continue;
                    }
                    if (is_array($entry)) {
                        $modelClass = $this->clientClass(is_string($entry['api'] ?? null) ? $entry['api'] : '');
                        if ($modelClass !== null && $modelClass !== $class) {
                            continue;
                        }
                    }
                    $models[] = $model;
                    $window = is_array($entry) ? ($entry['contextWindow'] ?? null) : null;
                    if (is_int($window) && $window > 0) {
                        $windows[$model] = $window;
                    }
                }
            }
            if ($models === []) {
                continue;
            }
            $key = is_string($provider['apiKey'] ?? null) ? $this->literalKey($provider['apiKey']) : '';
            if ($key === '' && isset($auth[$name])) {
                $key = $auth[$name];
            }
            $endpoint = [
                'name' => $name,
                'class' => $class,
                'baseUrl' => $base,
                'apiKey' => $key,
                'models' => $models,
                'description' => 'Pi',
            ];
            if ($windows !== []) {
                $endpoint['windows'] = $windows;
            }
            $endpoints[] = $endpoint;
        }

        return [
            'sources' => [$this->file],
            'skipped' => 0,
            'endpoints' => CatalogMerge::collapse($endpoints),
        ];
    }

    /** @return array<string, string> */
    protected function authKeys(): array
    {
        if (!$this->filesystem->exists($this->authFile)) {
            return [];
        }
        try {
            $data = Json::parse($this->filesystem->read($this->authFile));
        } catch (Throwable) {
            return [];
        }
        if (!is_array($data)) {
            return [];
        }
        $keys = [];
        foreach ($data as $name => $entry) {
            if (!is_string($name) || $name === '' || !is_array($entry)) {
                continue;
            }
            $key = $entry['key'] ?? '';
            if (!is_string($key)) {
                continue;
            }
            $literal = $this->literalKey($key);
            if ($literal !== '') {
                $keys[$name] = $literal;
            }
        }

        return $keys;
    }

    protected function clientClass(string $api): ?string
    {
        return match ($api) {
            'anthropic-messages' => Anthropic::class,
            'openai-completions', 'openai-responses' => OpenAi::class,
            default => null,
        };
    }

    protected function literalKey(string $key): string
    {
        if ($key === '' || str_starts_with($key, '!')) {
            return '';
        }
        if (preg_match('/^\$\{?([A-Za-z_][A-Za-z0-9_]*)\}?$/', $key, $match) === 1) {
            $env = getenv($match[1]);

            return is_string($env) ? $env : '';
        }

        return $key;
    }
}
