<?php

declare(strict_types=1);

namespace Tomvondracek\Altcha\Tests\Fixtures;

/**
 * Files in memory, as `altcha-count://<path>`, that remember how often each was opened.
 */
final class CountingStream
{
    public const SCHEME = 'altcha-count';

    /** @var array<string, string> path => contents */
    public static array $files = [];

    /** @var array<string, int> path => how often it was opened */
    public static array $opened = [];

    /** @var resource|null set by PHP */
    public $context;

    private string $contents = '';
    private int $position = 0;

    /**
     * @param array<string, string> $files
     */
    public static function register(array $files): void
    {
        self::$files = $files;
        self::$opened = [];
        stream_wrapper_register(self::SCHEME, self::class);
    }

    public static function unregister(): void
    {
        stream_wrapper_unregister(self::SCHEME);
        self::$files = [];
    }

    public function stream_open(string $path): bool
    {
        if (! isset(self::$files[$path])) {
            return false;
        }

        self::$opened[$path] = (self::$opened[$path] ?? 0) + 1;
        $this->contents = self::$files[$path];

        return true;
    }

    public function stream_read(int $count): string
    {
        $chunk = mb_substr($this->contents, $this->position, $count, '8bit');
        $this->position += mb_strlen($chunk, '8bit');

        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->position >= mb_strlen($this->contents, '8bit');
    }

    /**
     * @return array{mode: int, size: int}
     */
    public function stream_stat(): array
    {
        return self::stat($this->contents);
    }

    /**
     * @return array{mode: int, size: int}|false
     */
    public function url_stat(string $path): array|false
    {
        return isset(self::$files[$path]) ? self::stat(self::$files[$path]) : false;
    }

    /**
     * @return array{mode: int, size: int} a regular file that everybody may read
     */
    private static function stat(string $contents): array
    {
        return [
            'mode' => 0o100444,
            'size' => mb_strlen($contents, '8bit'),
        ];
    }
}
