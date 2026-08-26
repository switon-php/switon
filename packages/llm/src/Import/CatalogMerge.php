<?php

declare(strict_types=1);

namespace Switon\Llm\Import;

use Switon\Llm\Anthropic;
use Switon\Llm\OpenAi;

use function array_key_exists;
use function array_values;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function parse_url;
use function preg_match;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function strlen;
use function strtolower;
use function trim;

/**
 * Folds imported endpoints into a catalog document.
 *
 * An existing provider with the same protocol and base URL keeps its name, key, and models.
 * New model ids are appended. A missing key is filled. The key is never replaced.
 */
class CatalogMerge
{
    /**
     * Same protocol and base URL become one endpoint. The entry that names a model keeps the provider name.
     *
     * @param list<array{name: string, class: string, baseUrl: string, apiKey: string, models: list<string>, description: string}> $endpoints
     *
     * @return list<array{name: string, class: string, baseUrl: string, apiKey: string, models: list<string>, description: string}>
     */
    public static function collapse(array $endpoints): array
    {
        $grouped = [];
        foreach ($endpoints as $endpoint) {
            $id = $endpoint['class'] . "\0" . $endpoint['baseUrl'];
            if (!isset($grouped[$id])) {
                $grouped[$id] = $endpoint;
                continue;
            }
            if ($grouped[$id]['models'] === [] && $endpoint['models'] !== []) {
                $grouped[$id]['name'] = $endpoint['name'];
            }
            foreach ($endpoint['models'] as $model) {
                if (!in_array($model, $grouped[$id]['models'], true)) {
                    $grouped[$id]['models'][] = $model;
                }
            }
            if ($grouped[$id]['apiKey'] === '' && $endpoint['apiKey'] !== '') {
                $grouped[$id]['apiKey'] = $endpoint['apiKey'];
            }
            if ($endpoint['description'] !== '' && !str_contains($grouped[$id]['description'], $endpoint['description'])) {
                $grouped[$id]['description'] = trim($grouped[$id]['description'] . ', ' . $endpoint['description'], ', ');
            }
            $windows = $grouped[$id]['windows'] ?? [];
            foreach ($endpoint['windows'] ?? [] as $model => $window) {
                if (is_string($model) && is_int($window) && $window > 0 && !isset($windows[$model])) {
                    $windows[$model] = $window;
                }
            }
            if ($windows !== []) {
                $grouped[$id]['windows'] = $windows;
            }
        }

        return array_values($grouped);
    }

    /** Comparable base URL. Anthropic hosts pass through {@see Anthropic::normalizeBaseUrl()}. */
    public static function canonical(string $class, string $baseUrl): string
    {
        $baseUrl = $class === Anthropic::class ? Anthropic::normalizeBaseUrl($baseUrl) : rtrim($baseUrl, '/');
        if ($class === Anthropic::class && $baseUrl !== '' && !str_ends_with($baseUrl, '/v1')) {
            $baseUrl .= '/v1';
        }
        $parts = parse_url($baseUrl);
        if (!is_array($parts) || !is_string($parts['host'] ?? null) || $parts['host'] === '') {
            return '';
        }
        $scheme = strtolower(is_string($parts['scheme'] ?? null) ? $parts['scheme'] : 'https');
        $host = strtolower($parts['host']);
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        $path = is_string($parts['path'] ?? null) ? rtrim($parts['path'], '/') : '';

        return $scheme . '://' . $host . $port . $path;
    }

    /**
     * @param array<int|string, mixed> $document
     * @param list<array{name: string, class: string, baseUrl: string, apiKey: string, models: list<string>, description: string}> $endpoints
     *
     * @return array{document: array<int|string, mixed>, rows: list<array{name: string, baseUrl: string, models: string}>}
     */
    public function merge(array $document, array $endpoints): array
    {
        [$wrapped, $providers, $aliases, $rest] = $this->split($document);
        $rows = [];
        foreach ($endpoints as $endpoint) {
            $name = $this->find($providers, $endpoint);
            if ($name === null) {
                if ($endpoint['models'] === []) {
                    continue;
                }
                $name = $this->allocate($providers, $endpoint['name']);
                $providers[$name] = $this->fresh($endpoint);
            } elseif ($this->keyOf($providers[$name]) === '' && $endpoint['apiKey'] !== '') {
                $providers[$name]['apiKey'] = $endpoint['apiKey'];
            }

            $this->addModels($providers[$name], $endpoint['models'], $endpoint['windows'] ?? []);
            $rows[] = [
                'name' => $name,
                'baseUrl' => is_string($providers[$name]['baseUrl'] ?? null) ? $providers[$name]['baseUrl'] : $endpoint['baseUrl'],
                'models' => implode(', ', $this->wires($providers[$name])),
            ];
        }

        if ($document === []) {
            $wrapped = true;
        }
        $out = $wrapped ? $rest : [];
        if ($wrapped) {
            $out['providers'] = $providers;
        } else {
            $out = $providers;
        }
        if ($aliases !== []) {
            $out['aliases'] = $aliases;
        }

        return ['document' => $out, 'rows' => $rows];
    }

    /**
     * @param array<int|string, mixed> $document
     *
     * @return array{0: bool, 1: array<string, array<string, mixed>>, 2: array<string, mixed>, 3: array<string, mixed>}
     */
    protected function split(array $document): array
    {
        if (is_array($document['providers'] ?? null)) {
            $providers = [];
            foreach ($document['providers'] as $name => $entry) {
                if (is_string($name) && $name !== '' && is_array($entry)) {
                    $providers[$name] = $entry;
                }
            }
            $aliases = is_array($document['aliases'] ?? null) ? $document['aliases'] : [];
            $rest = [];
            foreach ($document as $key => $value) {
                if ($key === 'providers' || $key === 'aliases') {
                    continue;
                }
                $rest[$key] = $value;
            }

            return [true, $providers, $aliases, $rest];
        }

        $providers = [];
        $aliases = [];
        foreach ($document as $name => $entry) {
            if (!is_string($name) || $name === '') {
                continue;
            }
            if ($name === 'aliases' && is_array($entry)) {
                $aliases = $entry;
                continue;
            }
            if (is_array($entry)) {
                $providers[$name] = $entry;
            }
        }

        return [false, $providers, $aliases, []];
    }

    /**
     * @param array<string, array<string, mixed>> $providers
     * @param array{name: string, class: string, baseUrl: string, apiKey: string, models: list<string>, description: string} $endpoint
     */
    protected function find(array $providers, array $endpoint): ?string
    {
        foreach ($providers as $name => $provider) {
            $class = is_string($provider['class'] ?? null) && $provider['class'] !== '' ? $provider['class'] : OpenAi::class;
            $base = is_string($provider['baseUrl'] ?? null) ? self::canonical($class, $provider['baseUrl']) : '';
            if ($class === $endpoint['class'] && $base === $endpoint['baseUrl']) {
                return $name;
            }
        }

        return null;
    }

    /**
     * @param array<string, array<string, mixed>> $providers
     */
    protected function allocate(array $providers, string $name): string
    {
        $name = self::slug($name);
        if ($name === '') {
            $name = 'provider';
        }
        if (!array_key_exists($name, $providers)) {
            return $name;
        }
        $n = 2;
        while (array_key_exists($name . '-' . $n, $providers)) {
            $n++;
        }

        return $name . '-' . $n;
    }

    /**
     * @param array{name: string, class: string, baseUrl: string, apiKey: string, models: list<string>, description: string} $endpoint
     *
     * @return array<string, mixed>
     */
    protected function fresh(array $endpoint): array
    {
        $entry = [];
        if ($endpoint['description'] !== '') {
            $entry['description'] = $endpoint['description'];
        }
        $entry['class'] = $endpoint['class'];
        if ($endpoint['apiKey'] !== '') {
            $entry['apiKey'] = $endpoint['apiKey'];
        }
        $entry['baseUrl'] = $endpoint['baseUrl'];
        $entry['models'] = [];
        $this->addModels($entry, $endpoint['models'], $endpoint['windows'] ?? []);

        return $entry;
    }

    /**
     * @param array<string, mixed> $entry
     * @param list<string> $models
     * @param array<string, int> $windows
     */
    protected function addModels(array &$entry, array $models, array $windows = []): void
    {
        $existing = is_array($entry['models'] ?? null) ? $entry['models'] : [];
        $known = [];
        foreach ($existing as $modelKey => $modelEntry) {
            if (is_array($modelEntry) && is_string($modelEntry['model'] ?? null) && $modelEntry['model'] !== '') {
                $known[$modelEntry['model']] = $modelKey;
            }
        }
        foreach ($models as $model) {
            if ($model === '') {
                continue;
            }
            $window = $windows[$model] ?? null;
            if (isset($known[$model])) {
                $modelKey = $known[$model];
                if (is_int($window) && $window > 0 && is_array($existing[$modelKey]) && !array_key_exists('window', $existing[$modelKey])) {
                    $existing[$modelKey]['window'] = $window;
                }
                continue;
            }
            $key = self::slug($model);
            if ($key === '') {
                $key = 'model';
            }
            $suffix = $key;
            $n = 2;
            while (array_key_exists($suffix, $existing)) {
                $suffix = $key . '-' . $n;
                $n++;
            }
            $row = ['model' => $model];
            if (is_int($window) && $window > 0) {
                $row['window'] = $window;
            }
            $existing[$suffix] = $row;
            $known[$model] = $suffix;
        }
        $entry['models'] = $existing;
    }

    /**
     * @param array<string, mixed> $entry
     *
     * @return list<string>
     */
    protected function wires(array $entry): array
    {
        $wires = [];
        $models = $entry['models'] ?? [];
        if (!is_array($models)) {
            return [];
        }
        foreach ($models as $modelEntry) {
            if (is_array($modelEntry) && is_string($modelEntry['model'] ?? null) && $modelEntry['model'] !== '') {
                $wires[] = $modelEntry['model'];
            }
        }

        return $wires;
    }

    protected static function slug(string $value): string
    {
        $out = '';
        $length = strlen($value);
        for ($i = 0; $i < $length; $i++) {
            $char = $value[$i];
            if (preg_match('/^[A-Za-z0-9._-]$/', $char) === 1) {
                $out .= $char;
            }
        }

        return trim($out, '.-');
    }

    /** @param array<string, mixed> $entry */
    protected function keyOf(array $entry): string
    {
        $key = $entry['apiKey'] ?? null;

        return is_string($key) ? $key : '';
    }
}
