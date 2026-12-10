<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Core;

final class ContentRepository
{
    public function __construct(private string $contentRoot) {}

    public function find(string $slug): ?array
    {
        $slug = trim($slug, '/');
        if ($slug === '') {
            $candidates = [$this->contentRoot . '/pages/home.md'];
        } elseif (str_starts_with($slug, 'resources/')) {
            // Resource articles live below their collection prefix in the URL.
            $resourceSlug = substr($slug, strlen('resources/'));
            $candidates = [$this->contentRoot . '/resources/' . $resourceSlug . '.md'];
        } else {
            $candidates = [$this->contentRoot . '/pages/' . $slug . '.md'];
        }
        foreach ($candidates as $file) {
            if (is_file($file) && str_starts_with(realpath($file), realpath($this->contentRoot))) {
                return $this->parse($file, $slug === '' ? 'home' : $slug);
            }
        }
        return null;
    }

    public function all(): array
    {
        $items = [];
        foreach (['pages', 'resources'] as $section) {
            $dir = $this->contentRoot . '/' . $section;
            if (!is_dir($dir)) {
                continue;
            }
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() !== 'md') {
                    continue;
                }
                $slug = substr($file->getPathname(), strlen($dir) + 1, -3);
                $item = $this->parse($file->getPathname(), $slug);
                $item['section'] = $section;
                $items[] = $item;
            }
        }
        return $items;
    }

    private function parse(string $file, string $slug): array
    {
        $raw = (string)file_get_contents($file);
        $meta = [];
        $body = $raw;
        if (preg_match('/^---\s*\R(.*?)\R---\s*\R(.*)/s', $raw, $m)) {
            foreach (preg_split('/\R/', $m[1]) as $line) {
                if (preg_match('/^([A-Za-z0-9_]+)\s*:\s*(.*)$/', trim($line), $kv)) {
                    $meta[$kv[1]] = trim($kv[2], " \t\n\r\0\x0B\"'");
                }
            }
            $body = $m[2];
        }
        $meta += [
            'title' => ucfirst(str_replace('-', ' ', basename($slug))),
            'description' => '',
            'slug' => $slug,
            'template' => 'page',
            'status' => 'published',
            'robots' => 'index,follow',
        ];
        // The file path is the routing source of truth. A frontmatter slug is
        // treated as a convenience default only and cannot contradict the path.
        $meta['slug'] = $slug;
        return ['meta' => $meta, 'markdown' => $body, 'html' => Markdown::toHtml($body), 'file' => $file];
    }
}
