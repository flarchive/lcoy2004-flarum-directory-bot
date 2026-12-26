<?php

declare(strict_types=1);

/*
 * This file is part of lcoy/directory-bot.
 *
 * Copyright (c) 2026 Lcoy.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Lcoy\DirectoryBot\Toc;

use Transliterator;

/**
 * 目录 Markdown 构建器（纯函数、无框架依赖）。
 *
 * - 按标题首字母排序：汉字经 ICU 转写为拼音首字母，拉丁字母取首字母，
 *   数字与其他符号归入 "#" 组并排在最后；
 * - 正文（不含更新时间的部分）是确定性的：内容不变时哈希不变，任务据此
 *   跳过编辑；更新时间只在真正创建/更新时追加到末尾；
 * - 标题做 Markdown 转义，链接使用论坛讨论地址 /d/{id}。
 */
class TocBuilder
{
    private ?Transliterator $transliterator = null;

    private bool $transliteratorReady = false;

    /**
     * @param array<int, array{id: int|string, title: string}> $entries
     * @param string|null $updatedAt 传入 Y-m-d H:i 格式时间时在末尾追加「最后更新」
     */
    public function build(
        array $entries,
        string $baseUrl,
        string $tagName = '',
        bool $groupByInitial = true,
        ?string $updatedAt = null,
    ): string {
        return $this->buildToc($entries, $baseUrl, $tagName, $groupByInitial, $updatedAt)['content'];
    }

    /**
     * 一次准备/排序同时产出正文签名与最终 Markdown，避免调用方为了比较
     * 签名再完整渲染一遍（大目录时省去一次拼音转写与排序）。
     *
     * @param array<int, array{id: int|string, title: string}> $entries
     * @return array{signature: string, content: string}
     */
    public function buildToc(
        array $entries,
        string $baseUrl,
        string $tagName = '',
        bool $groupByInitial = true,
        ?string $updatedAt = null,
    ): array {
        $lines = $this->composeLines($entries, $baseUrl, $tagName, $groupByInitial);
        $body = rtrim(implode("\n", $lines))."\n";
        $signature = hash('sha256', $body);

        $updatedAt = $updatedAt !== null ? trim($updatedAt) : '';
        $content = $updatedAt !== ''
            ? $body."\n---\n\n*最后更新：".$updatedAt."*\n"
            : $body;

        return [
            'signature' => $signature,
            'content' => $content,
        ];
    }

    /**
     * @param array<int, array{id: int|string, title: string}> $entries
     * @return list<string>
     */
    private function composeLines(
        array $entries,
        string $baseUrl,
        string $tagName,
        bool $groupByInitial,
    ): array {
        $items = $this->prepare($entries);
        $count = count($items);

        $tagLabel = trim($tagName);
        $tagLabel = $tagLabel !== '' ? $this->escapeTitle($tagLabel) : '';
        $sortLabel = $groupByInitial ? '按标题首字母分组' : '按标题排序';

        $intro = $tagLabel !== ''
            ? sprintf(
                '本目录由机器人自动维护，收录标签「**%s**」下共 **%d** 篇讨论，%s。',
                $tagLabel,
                $count,
                $sortLabel,
            )
            : sprintf('本目录由机器人自动维护，共 **%d** 篇讨论，%s。', $count, $sortLabel);

        $lines = ['> '.$intro, '', '---', ''];

        if ($count === 0) {
            $lines[] = '当前标签下暂无讨论。';

            return $lines;
        }

        $base = rtrim($baseUrl, '/');

        if (! $groupByInitial) {
            foreach ($items as $item) {
                $lines[] = '- '.$this->linkLine($item, $base);
            }

            return $lines;
        }

        $groups = [];

        foreach ($items as $item) {
            $groups[$item['initial']][] = $item;
        }

        $first = true;

        foreach ($groups as $initial => $groupItems) {
            if (! $first) {
                $lines[] = '';
            }

            $first = false;
            $lines[] = sprintf('## %s · %d 篇', $initial, count($groupItems));
            $lines[] = '';

            foreach ($groupItems as $item) {
                $lines[] = '- '.$this->linkLine($item, $base);
            }
        }

        return $lines;
    }

    /**
     * 把标题归一化为排序键：汉字转拼音、转小写、压缩空白。
     */
    public function normalize(string $title): string
    {
        $value = trim($title);

        if ($value === '') {
            return '';
        }

        // 纯 ASCII 标题无需走 ICU 转写（Latin-ASCII + Lower 对纯 ASCII 只是转小写）。
        if (preg_match('/^[\x20-\x7E]+$/', $value) === 1) {
            $value = strtolower($value);
        } else {
            $transliterator = $this->transliterator();

            if ($transliterator !== null) {
                // 规则末尾已包含 Lower()，无需再调用 mb_strtolower。
                $value = $transliterator->transliterate($value);
            } else {
                $value = mb_strtolower($value, 'UTF-8');
            }
        }

        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return trim($value);
    }

    /**
     * 取首字母分组键：A-Z 或 #。
     */
    public function initialOf(string $title): string
    {
        return $this->initialOfNormalized($this->normalize($title));
    }

    private function initialOfNormalized(string $normalized): string
    {
        if ($normalized === '') {
            return '#';
        }

        // 绝大多数标题以拉丁字母（含转写后的拼音）或数字开头，先走快速路径。
        if (preg_match('/^[a-z]/i', $normalized, $match) === 1) {
            return strtoupper($match[0]);
        }

        if (preg_match('/^[\p{L}\p{N}]/u', $normalized) === 1) {
            // 无法转写为拉丁字母的字母（如未覆盖的假名/西里尔）与数字归入 #。
            return '#';
        }

        foreach (preg_split('//u', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
            if (preg_match('/^[a-z]$/i', $char) === 1) {
                return strtoupper($char);
            }

            if (preg_match('/^[\p{L}\p{N}]$/u', $char) === 1) {
                return '#';
            }

            // 跳过前导空白与标点，继续找第一个有效字符。
        }

        return '#';
    }

    /**
     * @param array<int, array{id: int|string, title: string}> $entries
     * @return array<int, array{id: int, title: string, normalized: string, initial: string, lower: string}>
     */
    private function prepare(array $entries): array
    {
        $items = [];
        $seen = [];

        foreach ($entries as $entry) {
            $id = (int) ($entry['id'] ?? 0);
            $title = trim((string) ($entry['title'] ?? ''));

            if ($id <= 0 || $title === '' || isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;
            $normalized = $this->normalize($title);

            $items[] = [
                'id' => $id,
                'title' => $title,
                'normalized' => $normalized,
                'initial' => $this->initialOfNormalized($normalized),
                'lower' => mb_strtolower($title, 'UTF-8'),
            ];
        }

        usort($items, static function (array $a, array $b): int {
            $rank = ($a['initial'] === '#' ? 1 : 0) <=> ($b['initial'] === '#' ? 1 : 0);

            if ($rank !== 0) {
                return $rank;
            }

            $cmp = strcmp($a['initial'], $b['initial']);

            if ($cmp !== 0) {
                return $cmp;
            }

            $cmp = strcmp($a['normalized'], $b['normalized']);

            if ($cmp !== 0) {
                return $cmp;
            }

            $cmp = strcmp($a['lower'], $b['lower']);

            if ($cmp !== 0) {
                return $cmp;
            }

            return $a['id'] <=> $b['id'];
        });

        return $items;
    }

    /**
     * @param array{id: int, title: string} $item
     */
    private function linkLine(array $item, string $base): string
    {
        return sprintf('[%s](%s/d/%d)', $this->escapeTitle($item['title']), $base, $item['id']);
    }

    private function escapeTitle(string $title): string
    {
        $title = preg_replace('/\s+/u', ' ', trim($title)) ?? trim($title);

        return str_replace(
            ['\\', '[', ']', '*', '_', '`', '<', '>'],
            ['\\\\', '\\[', '\\]', '\\*', '\\_', '\\`', '\\<', '\\>'],
            $title,
        );
    }

    private function transliterator(): ?Transliterator
    {
        if ($this->transliteratorReady) {
            return $this->transliterator;
        }

        $this->transliteratorReady = true;

        if (! class_exists(Transliterator::class)) {
            return null;
        }

        try {
            $this->transliterator = Transliterator::create('Han-Latin; Latin-ASCII; Lower()') ?: null;
        } catch (\Throwable) {
            $this->transliterator = null;
        }

        return $this->transliterator;
    }
}
