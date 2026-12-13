<?php

namespace PackageManager\service;

use installer\framework\FrameworkReleaseSource;
use installer\framework\FrameworkVersion;
use RuntimeException;

final class FrameworkRelease extends FrameworkReleaseSource
{
    private array $trees = [];
    private array $backups = [];

    public function __construct(
        private readonly FrameworkReleaseSource $source,
        private readonly string $tag,
        private readonly string $root,
        private readonly string $backupDirectory,
    ) {}

    public function latestTag(): string { return $this->tag; }
    public function tree(string $tag): array { return $this->trees[$tag] ??= $this->source->tree($tag); }
    public function file(string $tag, string $path): string { return $this->source->file($tag, $path); }

    public function backup(string $current, ?string $services): void
    {
        $this->copyOriginal($this->root . '/' . FrameworkVersion::FILE);
        if ($services !== null) $this->copyOriginal($services);

        $old = array_column($this->tree($current), null, 'path');
        $new = array_column($this->tree($this->tag), null, 'path');
        foreach (array_keys($old + $new) as $path) {
            $path = (string) $path;
            $before = $old[$path] ?? [];
            $after = $new[$path] ?? [];
            if (($before['type'] ?? '') !== 'blob' && ($after['type'] ?? '') !== 'blob') continue;
            if (($before['sha'] ?? null) === ($after['sha'] ?? null) && ($before['mode'] ?? null) === ($after['mode'] ?? null)) continue;
            $parts = explode('/', $path);
            $top = strtolower($parts[0]);
            if (preg_match('~[\\\\\x00-\x1f:]|^/|//|/$|(?:^|/)\.{1,2}(?:/|$)~', $path)
                || in_array('.git', array_map('strtolower', $parts), true) || $top === FrameworkVersion::FILE) continue;
            if (count($parts) > 1 && !in_array($top, ['awt_src', 'bootstrap', 'public', 'awt_data', 'awt_packages'], true)) continue;

            $file = $this->root . '/' . $path;
            if (in_array($top, ['awt_data', 'awt_packages'], true) && ($before || file_exists($file))) continue;
            $parent = $this->root;
            array_pop($parts);
            foreach ($parts as $part) {
                $parent .= '/' . $part;
                if (is_link($parent) || (file_exists($parent) && !is_dir($parent))) continue 2;
            }
            if (is_link($file) || is_dir($file)) continue;
            $this->copyOriginal($file);
        }
        if (file_put_contents($this->backupDirectory . '/files.json', json_encode($this->backups, JSON_THROW_ON_ERROR)) === false) {
            throw new RuntimeException('Could not save the framework backup file list.');
        }
    }

    private function copyOriginal(string $file): void
    {
        if (is_link($file) || (file_exists($file) && !is_file($file))) {
            throw new RuntimeException('Cannot back up ' . $file . '.');
        }
        if (!is_file($file)) {
            $this->backups[$file] = null;
            return;
        }
        $copy = $this->backupDirectory . '/file-' . count($this->backups);
        $mode = fileperms($file);
        if ($mode === false || !copy($file, $copy)) throw new RuntimeException('Cannot back up ' . $file . '.');
        $this->backups[$file] = [$copy, $mode & 0777];
    }

    public function restore(): array
    {
        $failed = [];
        foreach (array_reverse($this->backups, true) as $file => $backup) {
            clearstatcache(true, $file);
            if ($backup === null) {
                if (file_exists($file) && !@unlink($file)) $failed[] = $file;
                continue;
            }
            [$copy, $mode] = $backup;
            $temporary = $file . '.pm-restore-' . bin2hex(random_bytes(8));
            if (!@copy($copy, $temporary) || !@chmod($temporary, $mode) || !@rename($temporary, $file)) {
                $failed[] = $file;
                if (is_file($temporary)) @unlink($temporary);
            }
        }
        return $failed;
    }
}
