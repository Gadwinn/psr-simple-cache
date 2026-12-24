<?php

declare(strict_types=1);

namespace G\SimpleCache\Storage;

use Throwable;

/**
 * Keeps the entries in memory. Objects are serialized, so that changing one afterwards does not
 * change the cache (PSR-16: the value is returned exactly as it was passed).
 */
class ArrayStorage implements StorageInterface
{
    private const FIRST_SWEEP = 1000;
    private const SWEEP_GROWTH = 2;

    /** @var array<string, array{value: mixed, serialized: bool, expiresAt: int|null}> */
    private array $data = [];
    private int $nextSweep = self::FIRST_SWEEP;

    public function read(string $key): ?array
    {
        $entry = $this->data[$key] ?? null;

        if ($entry === null) {
            return null;
        }

        $value = $entry['value'];

        if ($entry['serialized'] && is_string($value)) {
            try {
                $value = unserialize($value, ['allowed_classes' => true]);
            } catch (Throwable) {
                // An object that refuses to be restored is a cache miss, as with FileStorage
                return null;
            }
        }

        return [
            'value' => $value,
            'expiresAt' => $entry['expiresAt']
        ];
    }

    public function write(string $key, mixed $value, ?int $expiresAt): void
    {
        $serialized = $value !== null && !is_scalar($value);

        $this->data[$key] = [
            'value' => $serialized ? serialize($value) : $value,
            'serialized' => $serialized,
            'expiresAt' => $expiresAt
        ];

        if (count($this->data) >= $this->nextSweep) {
            $this->prune();
            $this->nextSweep = max(self::FIRST_SWEEP, count($this->data) * self::SWEEP_GROWTH);
        }
    }

    public function remove(string $key): void
    {
        unset($this->data[$key]);
    }

    public function flush(): void
    {
        $this->data = [];
        $this->nextSweep = self::FIRST_SWEEP;
    }

    /**
     * Removes the expired entries. Called by write() each time the number of entries doubles.
     */
    public function prune(): void
    {
        $now = time();

        $this->data = array_filter(
            $this->data,
            static fn (array $entry): bool => $entry['expiresAt'] === null || $entry['expiresAt'] > $now
        );
    }
}
