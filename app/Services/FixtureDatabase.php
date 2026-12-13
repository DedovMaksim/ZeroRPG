<?php

namespace App\Services;

use InvalidArgumentException;
use RuntimeException;

final class FixtureDatabase
{
    public function path(string $input): string
    {
        if (! app()->environment('testing') || app()->configurationIsCached()
            || config('database.default') !== 'sqlite' || config('database.connections.sqlite.url')) {
            throw new InvalidArgumentException('Use testing, uncached SQLite configuration, and an empty DB_URL.');
        }

        $name = basename($input);
        $parent = realpath(dirname($input));
        $temp = realpath(sys_get_temp_dir());
        if ($parent === false || $parent !== $temp || dirname($input) === '.'
            || ! preg_match('/^zero-rpg-fixture-[a-f0-9]{32}\.sqlite$/D', $name)) {
            throw new InvalidArgumentException('Supply a zero-rpg-fixture-<32 hex digits>.sqlite path directly inside the system temp directory.');
        }

        $path = $parent.DIRECTORY_SEPARATOR.$name;
        if (is_link($path)) {
            throw new InvalidArgumentException('The fixture path must not be a symbolic link.');
        }

        $configured = config('database.connections.sqlite.database');
        if (! is_string($configured) || $configured !== ':memory:') {
            throw new InvalidArgumentException('Set the ambient DB_DATABASE to :memory: before using fixture tools.');
        }

        return $path;
    }

    public function create(string $path): void
    {
        $file = @fopen($path, 'x+b');
        if ($file === false) {
            throw new RuntimeException('Cannot exclusively create the fixture database. Choose a new path.');
        }
        fclose($file);
        if (DIRECTORY_SEPARATOR === '/' && ! chmod($path, 0600)) {
            throw new RuntimeException('Cannot restrict the fixture database permissions.');
        }
    }
}
