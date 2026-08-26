<?php

declare(strict_types=1);

namespace Switon\Llm\Import;

use Switon\Core\Attribute\Autowired;
use Switon\Core\FilesystemInterface;
use Switon\Core\Json;
use Switon\Llm\Anthropic;
use Throwable;

use function explode;
use function in_array;
use function is_array;
use function is_string;
use function parse_url;
use function preg_match;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;
use function trim;

/**
 * Claude Code `~/.claude/settings.json`, with `settings.local.json` overlaid when it exists.
 *
 * `ANTHROPIC_BASE_URL` is stored the way {@see Anthropic} calls it (`/v1` is added when absent).
 * Model names come from `ANTHROPIC_MODEL`, the default model variables, and the settings `model` field.
 */
class ClaudeImporter implements ImporterInterface
{
    #[Autowired] protected FilesystemInterface $filesystem;

    #[Autowired] protected string $file = '~/.claude/settings.json';
    #[Autowired] protected string $localFile = '~/.claude/settings.local.json';

    public function collect(): array
    {
        $env = [];
        $sources = [];
        $modelField = '';
        foreach ([$this->file, $this->localFile] as $path) {
            if (!$this->filesystem->exists($path)) {
                continue;
            }
            $sources[] = $path;
            $parsed = $this->read($path);
            if ($parsed === '') {
                continue;
            }
            try {
                $data = Json::parse($parsed);
            } catch (Throwable) {
                continue;
            }
            if (!is_array($data)) {
                continue;
            }
            if (is_string($data['model'] ?? null) && $data['model'] !== '') {
                $modelField = $data['model'];
            }
            if (!is_array($data['env'] ?? null)) {
                continue;
            }
            foreach ($data['env'] as $key => $value) {
                if (is_string($key) && is_string($value) && $value !== '') {
                    $env[$key] = $value;
                }
            }
        }
        if ($sources === []) {
            return ['sources' => [], 'skipped' => 0, 'endpoints' => []];
        }

        $baseRaw = $env['ANTHROPIC_BASE_URL'] ?? '';
        if ($baseRaw === '' && $modelField !== '') {
            $baseRaw = 'https://api.anthropic.com';
        }
        $base = CatalogMerge::canonical(Anthropic::class, $baseRaw);
        $models = [];
        foreach ([
            'ANTHROPIC_MODEL',
            'ANTHROPIC_DEFAULT_MODEL',
            'ANTHROPIC_DEFAULT_OPUS_MODEL',
            'ANTHROPIC_DEFAULT_SONNET_MODEL',
            'ANTHROPIC_DEFAULT_HAIKU_MODEL',
            'ANTHROPIC_REASONING_MODEL',
        ] as $key) {
            $model = $env[$key] ?? '';
            if ($model !== '' && !in_array($model, $models, true)) {
                $models[] = $model;
            }
        }
        if ($modelField !== '' && !in_array($modelField, $models, true)) {
            $models[] = $modelField;
        }
        if ($base === '' || $models === []) {
            return ['sources' => $sources, 'skipped' => 0, 'endpoints' => []];
        }

        $token = $env['ANTHROPIC_AUTH_TOKEN'] ?? '';
        if ($token === '') {
            $token = $env['ANTHROPIC_API_KEY'] ?? '';
        }

        return [
            'sources' => $sources,
            'skipped' => 0,
            'endpoints' => [[
                'name' => $this->hostLabel($base),
                'class' => Anthropic::class,
                'baseUrl' => $base,
                'apiKey' => $token,
                'models' => $models,
                'description' => 'Claude Code',
            ]],
        ];
    }

    protected function hostLabel(string $baseUrl): string
    {
        $host = parse_url($baseUrl, PHP_URL_HOST);
        $host = is_string($host) ? strtolower($host) : '';
        if (str_starts_with($host, 'api.')) {
            $host = substr($host, strlen('api.'));
        }
        $label = explode('.', $host)[0] ?? '';
        $out = '';
        $length = strlen($label);
        for ($i = 0; $i < $length; $i++) {
            $char = $label[$i];
            if (preg_match('/^[A-Za-z0-9._-]$/', $char) === 1) {
                $out .= $char;
            }
        }

        return trim($out, '.-');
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
