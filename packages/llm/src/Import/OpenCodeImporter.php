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
use function preg_replace;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strtolower;

/**
 * OpenCode `~/.config/opencode/opencode.json` (JSONC is accepted).
 *
 * Current docs use `providers`, `package`, and `settings`. Older files use `provider`, `npm`, and `options`.
 * A package name containing `anthropic` uses the Anthropic client. `modelID` is the wire id when set.
 * `{env:NAME}` and `$NAME` keys are read from the environment.
 */
class OpenCodeImporter implements ImporterInterface
{
    #[Autowired] protected FilesystemInterface $filesystem;

    #[Autowired] protected string $file = '~/.config/opencode/opencode.json';

    public function collect(): array
    {
        if (!$this->filesystem->exists($this->file)) {
            return ['sources' => [], 'skipped' => 0, 'endpoints' => []];
        }

        try {
            $data = $this->parseConfig($this->filesystem->read($this->file));
        } catch (Throwable) {
            return ['sources' => [$this->file], 'skipped' => 0, 'endpoints' => []];
        }
        $providers = is_array($data) ? ($data['providers'] ?? $data['provider'] ?? null) : null;
        if (!is_array($providers)) {
            return ['sources' => [$this->file], 'skipped' => 0, 'endpoints' => []];
        }

        $endpoints = [];
        foreach ($providers as $name => $provider) {
            if (!is_string($name) || $name === '' || !is_array($provider)) {
                continue;
            }
            $settings = is_array($provider['settings'] ?? null) ? $provider['settings'] : [];
            $options = is_array($provider['options'] ?? null) ? $provider['options'] : [];
            $baseRaw = $settings['baseURL'] ?? $settings['baseUrl'] ?? $options['baseURL'] ?? $options['baseUrl'] ?? '';
            if ((!is_string($baseRaw) || $baseRaw === '') && is_string($provider['api'] ?? null) && str_starts_with($provider['api'], 'http')) {
                $baseRaw = $provider['api'];
            }
            if (!is_string($baseRaw) || $baseRaw === '') {
                continue;
            }
            $package = $provider['package'] ?? $provider['npm'] ?? '';
            $package = is_string($package) ? strtolower($package) : '';
            $class = str_contains($package, 'anthropic') ? Anthropic::class : OpenAi::class;
            $base = CatalogMerge::canonical($class, $baseRaw);
            if ($base === '') {
                continue;
            }
            $models = [];
            $windows = [];
            $rawModels = $provider['models'] ?? [];
            if (is_array($rawModels)) {
                foreach ($rawModels as $id => $entry) {
                    $model = '';
                    if (is_array($entry) && is_string($entry['modelID'] ?? null) && $entry['modelID'] !== '') {
                        $model = $entry['modelID'];
                    } elseif (is_string($id)) {
                        $model = $id;
                    } elseif (is_string($entry)) {
                        $model = $entry;
                    }
                    if ($model === '' || in_array($model, $models, true)) {
                        continue;
                    }
                    $models[] = $model;
                    $context = is_array($entry) && is_array($entry['limit'] ?? null) ? ($entry['limit']['context'] ?? null) : null;
                    if (is_int($context) && $context > 0) {
                        $windows[$model] = $context;
                    }
                }
            }
            if ($models === []) {
                continue;
            }
            $key = $settings['apiKey'] ?? $options['apiKey'] ?? '';
            $endpoint = [
                'name' => $name,
                'class' => $class,
                'baseUrl' => $base,
                'apiKey' => $this->literalKey(is_string($key) ? $key : ''),
                'models' => $models,
                'description' => 'OpenCode',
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

    protected function parseConfig(string $raw): mixed
    {
        try {
            return Json::parse($raw);
        } catch (Throwable) {
            return Json::parse($this->stripJsonc($raw));
        }
    }

    protected function stripJsonc(string $raw): string
    {
        $out = '';
        $length = strlen($raw);
        $string = false;
        $escape = false;
        for ($i = 0; $i < $length; $i++) {
            $char = $raw[$i];
            if ($string) {
                $out .= $char;
                if ($escape) {
                    $escape = false;
                    continue;
                }
                if ($char === '\\') {
                    $escape = true;
                    continue;
                }
                if ($char === '"') {
                    $string = false;
                }
                continue;
            }
            if ($char === '"') {
                $string = true;
                $out .= $char;
                continue;
            }
            $next = $raw[$i + 1] ?? '';
            if ($char === '/' && $next === '/') {
                while ($i < $length && $raw[$i] !== "\n") {
                    $i++;
                }
                $out .= "\n";
                continue;
            }
            if ($char === '/' && $next === '*') {
                $i += 2;
                while ($i < $length && !($raw[$i] === '*' && ($raw[$i + 1] ?? '') === '/')) {
                    $i++;
                }
                $i++;
                continue;
            }
            $out .= $char;
        }

        return preg_replace('/,\s*([}\]])/', '$1', $out) ?? $out;
    }

    protected function literalKey(string $key): string
    {
        if ($key === '') {
            return '';
        }
        if (preg_match('/^\{env:([A-Za-z_][A-Za-z0-9_]*)\}$/', $key, $match) === 1
            || preg_match('/^\$\{?([A-Za-z_][A-Za-z0-9_]*)\}?$/', $key, $match) === 1) {
            $env = getenv($match[1]);

            return is_string($env) ? $env : '';
        }

        return $key;
    }
}
