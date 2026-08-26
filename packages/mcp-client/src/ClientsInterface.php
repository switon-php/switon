<?php

declare(strict_types=1);

namespace Switon\McpClient;

/**
 * Server id → client. Filled by {@see ClientDiscoveryInterface::discover()} via {@see add()}.
 *
 * Guidance: `add()` takes an mcp.yml entry; `has()` reports registration; `get()` / `all()` return wired clients. None of them reads the file or connects.
 */
interface ClientsInterface
{
    /**
     * @param array<string, mixed> $entry mcp.yml-shaped entry (`command` or `url`)
     */
    public function add(string $id, array $entry): void;

    /** True when this id is registered. */
    public function has(string $id): bool;

    /**
     * @throws \Switon\McpClient\Exception when the id is not registered
     */
    public function get(string $id): ClientInterface;

    /** @return array<string, ClientInterface> */
    public function all(): array;

    public function remove(string $id): void;
}
