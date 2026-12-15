<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security;

/**
 * Read-only access to a Magento project on disk, including vendor/ and app/code, which the
 * compatibility checks never read. Nothing here executes code from the project.
 */
final class ProjectFiles
{
    private readonly string $root;

    public function __construct(string $root)
    {
        $this->root = rtrim($root, '/');
    }

    public function root(): string
    {
        return $this->root;
    }

    public function read(string $path): ?string
    {
        $file = $this->absolute($path);
        if (!is_file($file) || !is_readable($file)) {
            return null;
        }
        $content = @file_get_contents($file);

        return $content === false ? null : $content;
    }

    public function isFile(string $path): bool
    {
        return is_file($this->absolute($path));
    }

    public function isDir(string $path): bool
    {
        return is_dir($this->absolute($path));
    }

    /**
     * Direct child directory names of a directory, sorted.
     *
     * @return list<string>
     */
    public function childDirs(string $path): array
    {
        $dir = $this->absolute($path);
        $entries = is_dir($dir) ? @scandir($dir) : false;
        if ($entries === false) {
            return [];
        }
        $out = [];
        foreach ($entries as $entry) {
            if ($entry !== '.' && $entry !== '..' && is_dir($dir . '/' . $entry)) {
                $out[] = $entry;
            }
        }

        return $out;
    }

    /**
     * Files under a directory whose name ends with $suffix, as project-relative paths, sorted.
     * Symlinked directories are followed once (path repositories install modules as links).
     *
     * @return list<string>
     */
    public function find(string $path, string $suffix, int $maxDepth = 12): array
    {
        $found = [];
        $seen = [];
        $this->walk(trim($path, '/'), $suffix, $maxDepth, $found, $seen);
        sort($found);

        return $found;
    }

    /**
     * @param list<string> $found
     * @param array<string, true> $seen
     */
    private function walk(string $relative, string $suffix, int $depth, array &$found, array &$seen): void
    {
        $dir = $this->absolute($relative);
        $real = realpath($dir);
        if ($real === false || isset($seen[$real]) || $depth < 0) {
            return;
        }
        $seen[$real] = true;
        $entries = @scandir($dir);
        if ($entries === false) {
            return;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $child = $relative === '' ? $entry : $relative . '/' . $entry;
            $full = $dir . '/' . $entry;
            if (is_dir($full)) {
                $this->walk($child, $suffix, $depth - 1, $found, $seen);
            } elseif (str_ends_with($entry, $suffix)) {
                $found[] = $child;
            }
        }
    }

    private function absolute(string $path): string
    {
        $path = trim($path, '/');

        return $path === '' ? $this->root : $this->root . '/' . $path;
    }
}
