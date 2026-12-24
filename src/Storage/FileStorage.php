<?php

declare(strict_types=1);

namespace G\SimpleCache\Storage;

use G\SimpleCache\CacheException;
use DirectoryIterator;
use RuntimeException;
use Throwable;

/**
 * Stores every entry in its own file inside a directory, readable by the current user only.
 */
class FileStorage implements StorageInterface
{
    private const EXPECTED_DATA_COUNT = 2;
    private const DIRECTORY_MODE = 0o700;
    private const FILE_MODE = 0o600;
    private const EXTENSION = 'cache';
    private const TEMPORARY_EXTENSION = 'tmp';
    /** Age in seconds after which a temporary file was left by a process that died. */
    private const TEMPORARY_MAX_AGE = 3600;
    /** One write out of this number also removes the expired entries. */
    private const PRUNE_FREQUENCY = 1000;
    /** The end of a file, long enough to hold the expiration time. */
    private const TAIL_LENGTH = 64;
    private const REGEX_EXPIRATION = '/s:9:"expiresAt";i:(-?\d+);\}$/D';
    /** Names given by write() to its temporary files */
    private const REGEX_TEMPORARY = '/^[0-9a-f]{40}\.cache\..+\.tmp$/D';

    /**
     * @throws RuntimeException If the directory does not exist and cannot be created.
     */
    public function __construct(private readonly string $directory)
    {
        // Only the last level is private: the others may belong to the whole application
        $parent = dirname($this->directory);

        if (!is_dir($parent)) {
            @mkdir($parent, recursive: true);
        }

        if (
            !is_dir($this->directory) &&
            !@mkdir($this->directory, self::DIRECTORY_MODE) &&
            !is_dir($this->directory)
        ) {
            throw new RuntimeException(sprintf('Cache directory "%s" could not be created.', $this->directory));
        }
    }

    public function read(string $key): ?array
    {
        $path = $this->filePath($key);

        if (!is_file($path)) {
            return null;
        }

        // The file may vanish between the check and the read: stay silent.
        $content = @file_get_contents($path);

        if ($content === false) {
            return null;
        }

        $data = $this->unserialize($content);
        if (
            !is_array($data) ||
            count($data) !== self::EXPECTED_DATA_COUNT ||
            !array_key_exists('value', $data) ||
            !array_key_exists('expiresAt', $data)
        ) {
            return null;
        }

        return [
            'value' => $data['value'],
            'expiresAt' => is_int($data['expiresAt']) ? $data['expiresAt'] : null
        ];
    }

    /**
     * The entry is written to a temporary file then renamed, so that a
     * concurrent reader never sees a partial file.
     *
     * @throws CacheException If the entry cannot be written.
     */
    public function write(string $key, mixed $value, ?int $expiresAt): void
    {
        $path = $this->filePath($key);
        $temporaryPath = $path . uniqid('.', true) . '.' . self::TEMPORARY_EXTENSION;

        $content = serialize(compact('value', 'expiresAt'));

        // The mode is set while the file is still empty: nobody can read the content meanwhile. Some
        // file systems have no modes: the mode of the directory then has to do.
        $created = @touch($temporaryPath);
        @chmod($temporaryPath, self::FILE_MODE);
        $written = $created
            && @file_put_contents($temporaryPath, $content) === strlen($content)
            && @rename($temporaryPath, $path);

        if (!$written) {
            @unlink($temporaryPath);

            throw new CacheException(sprintf('Cache file "%s" could not be written.', $path));
        }

        if (mt_rand(1, self::PRUNE_FREQUENCY) === 1) {
            try {
                $this->prune();
            } catch (CacheException) {
                // The entry itself is written
            }
        }
    }

    /**
     * @throws CacheException If the entry exists and cannot be removed.
     */
    public function remove(string $key): void
    {
        $path = $this->filePath($key);

        if (!$this->removeFile($path)) {
            throw new CacheException(sprintf('Cache file "%s" could not be removed.', $path));
        }
    }

    /**
     * @throws CacheException If at least one entry cannot be removed.
     */
    public function flush(): void
    {
        $this->removeFiles(static fn (string $path): bool => true);
    }

    /**
     * Removes the expired entries, even those nobody asks for any more. Called by write() from
     * time to time.
     *
     * @throws CacheException If at least one entry cannot be removed.
     */
    public function prune(): void
    {
        $now = time();

        $this->removeFiles(function (string $path) use ($now): bool {
            $expiresAt = $this->readExpiration($path);

            return $expiresAt !== null && $expiresAt <= $now;
        });
    }

    /**
     * @param callable(string): bool $isObsolete Tells whether the entry of this file must be removed.
     *
     * @throws CacheException If the directory cannot be read or an entry cannot be removed.
     */
    private function removeFiles(callable $isObsolete): void
    {
        clearstatcache(true, $this->directory);
        if (!is_dir($this->directory)) {
            return;
        }

        $files = [];
        $oldest = time() - self::TEMPORARY_MAX_AGE;

        try {
            foreach (new DirectoryIterator($this->directory) as $file) {
                $path = $file->getPathname();

                if (
                    $file->getExtension() === self::EXTENSION
                        ? $isObsolete($path)
                        : preg_match(self::REGEX_TEMPORARY, $file->getFilename()) === 1 && @filemtime($path) < $oldest
                ) {
                    $files[] = $path;
                }
            }
        } catch (RuntimeException $exception) {
            throw new CacheException(
                sprintf('Cache directory "%s" could not be read.', $this->directory),
                0,
                $exception
            );
        }

        $failed = false;

        foreach ($files as $path) {
            $failed = !$this->removeFile($path) || $failed;
        }

        if ($failed) {
            throw new CacheException(sprintf('Cache directory "%s" could not be emptied.', $this->directory));
        }
    }

    /**
     * Reads the end of a file, where the expiration time is, rather than the whole entry.
     */
    private function readExpiration(string $path): ?int
    {
        $size = @filesize($path);

        if ($size === false) {
            return null;
        }

        $tail = @file_get_contents($path, false, null, max(0, $size - self::TAIL_LENGTH));

        return $tail !== false && preg_match(self::REGEX_EXPIRATION, $tail, $matches) === 1
            ? (int) $matches[1]
            : null;
    }

    /**
     * A corrupted file is a cache miss, not an error, and so is an object whose class was removed
     * or changed since.
     */
    private function unserialize(string $content): mixed
    {
        // ini_set() is disabled on some servers
        $canConfigure = function_exists('ini_set');
        $callback = $canConfigure
            ? ini_set('unserialize_callback_func', self::class . '::refuseUnknownClass')
            : '';
        try {
            return @unserialize($content, ['allowed_classes' => true]);
        } catch (Throwable) {
            return null;
        } finally {
            if ($canConfigure) {
                ini_set('unserialize_callback_func', (string) $callback);
            }
        }
    }

    /**
     * @internal Called by unserialize() instead of returning a __PHP_Incomplete_Class.
     *
     * @throws CacheException Always.
     */
    public static function refuseUnknownClass(string $class): never
    {
        throw new CacheException(sprintf('Class "%s" does not exist.', $class));
    }

    /**
     * Deletes a file; a file that is already gone counts as a success.
     */
    private function removeFile(string $path): bool
    {
        if (@unlink($path)) {
            return true;
        }

        clearstatcache(true, $path);

        return !is_file($path);
    }

    private function filePath(string $key): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . sha1($key) . '.' . self::EXTENSION;
    }
}
