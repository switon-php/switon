<?php

declare(strict_types=1);

namespace Switon\Llm\Import;

use Switon\Core\Attribute\Autowired;
use Switon\Core\FilesystemInterface;
use Switon\Llm\OpenAi;
use Throwable;

use function explode;
use function getenv;
use function is_string;
use function preg_match;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function stripcslashes;
use function substr;
use function trim;

/**
 * Codex `~/.codex/config.toml`.
 *
 * The active `model` is attached to `model_provider`. Another provider on that same base URL
 * is returned with it. A provider that names no model, on any other URL, is counted and omitted.
 */
class CodexImporter implements ImporterInterface
{
    #[Autowired] protected FilesystemInterface $filesystem;

    #[Autowired] protected string $file = '~/.codex/config.toml';

    public function collect(): array
    {
        if (!$this->filesystem->exists($this->file)) {
            return ['sources' => [], 'skipped' => 0, 'endpoints' => []];
        }

        $parsed = $this->parse($this->read($this->file));

        return [
            'sources' => [$this->file],
            'skipped' => $parsed['skipped'],
            'endpoints' => CatalogMerge::collapse($parsed['endpoints']),
        ];
    }

    /**
     * @return array{skipped: int, endpoints: list<array{name: string, class: string, baseUrl: string, apiKey: string, models: list<string>, description: string}>}
     */
    protected function parse(string $toml): array
    {
        $model = '';
        $active = '';
        /** @var array<string, array{baseUrl: string, apiKey: string}> $providers */
        $providers = [];
        $current = null;
        $inRoot = true;

        foreach (explode("\n", $toml) as $line) {
            $trim = trim($line);
            if ($trim === '' || str_starts_with($trim, '#')) {
                continue;
            }
            if (str_starts_with($trim, '[')) {
                $inRoot = false;
                $current = null;
                if (preg_match('/^\[model_providers\.([^\]\.\s]+)\]$/', $trim, $match) === 1) {
                    $current = $match[1];
                    $providers[$current] ??= ['baseUrl' => '', 'apiKey' => ''];
                }
                continue;
            }
            if (!str_contains($trim, '=')) {
                continue;
            }
            [$key, $raw] = explode('=', $trim, 2);
            $key = trim($key);
            $value = $this->tomlScalar($raw);
            if (!is_string($value)) {
                continue;
            }
            if ($inRoot) {
                if ($key === 'model') {
                    $model = $value;
                } elseif ($key === 'model_provider') {
                    $active = $value;
                }
                continue;
            }
            if ($current === null || !isset($providers[$current])) {
                continue;
            }
            if ($key === 'base_url') {
                $providers[$current]['baseUrl'] = CatalogMerge::canonical(OpenAi::class, $value);
            } elseif ($key === 'experimental_bearer_token' && $value !== '') {
                $providers[$current]['apiKey'] = $value;
            } elseif ($key === 'env_key' && $providers[$current]['apiKey'] === '') {
                $env = getenv($value);
                if (is_string($env) && $env !== '') {
                    $providers[$current]['apiKey'] = $env;
                }
            }
        }

        $modeled = [];
        foreach ($providers as $name => $provider) {
            if ($provider['baseUrl'] === '' || $name !== $active || $model === '') {
                continue;
            }
            $modeled[$provider['baseUrl']] = true;
        }

        $endpoints = [];
        $skipped = 0;
        foreach ($providers as $name => $provider) {
            if ($provider['baseUrl'] === '') {
                continue;
            }
            $wires = $name === $active && $model !== '' ? [$model] : [];
            if ($wires === [] && !isset($modeled[$provider['baseUrl']])) {
                $skipped++;
                continue;
            }
            $endpoints[] = [
                'name' => $name,
                'class' => OpenAi::class,
                'baseUrl' => $provider['baseUrl'],
                'apiKey' => $provider['apiKey'],
                'models' => $wires,
                'description' => 'Codex',
            ];
        }

        return ['skipped' => $skipped, 'endpoints' => $endpoints];
    }

    protected function tomlScalar(string $raw): mixed
    {
        $value = trim($raw);
        if (str_starts_with($value, '"') && str_ends_with($value, '"')) {
            return stripcslashes(substr($value, 1, -1));
        }
        if (str_starts_with($value, "'") && str_ends_with($value, "'")) {
            return substr($value, 1, -1);
        }
        if ($value === 'true' || $value === 'false' || preg_match('/^-?\d+$/', $value) === 1) {
            return null;
        }

        return $value;
    }

    protected function read(string $path): string
    {
        try {
            return $this->filesystem->read($path);
        } catch (Throwable) {
            return '';
        }
    }
}
