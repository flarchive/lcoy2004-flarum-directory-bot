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

namespace Lcoy\DirectoryBot\Task;

/**
 * 目录任务配置：校验与归一化收敛在一处，避免校验和运行时解析各写一遍。
 */
final class DirectoryConfig
{
    public const TASK_KEY = 'directory-bot';
    public const DEFAULT_TITLE = '{tag} · 目录';

    /**
     * @param list<string> $tags 目标标签引用（ID / slug / 名称）
     * @param list<string> $extraTags 附加标签引用
     */
    public function __construct(
        public readonly array $tags,
        public readonly string $title,
        public readonly array $extraTags,
        public readonly bool $groupByInitial,
        public readonly string $baseUrl,
        public readonly string $timezone,
    ) {
    }

    /**
     * @param array<string, mixed> $context
     */
    public static function fromContext(array $context): self
    {
        $raw = is_array($context['config'] ?? null) ? $context['config'] : [];

        $title = $raw['title'] ?? self::DEFAULT_TITLE;
        $title = is_string($title) && trim($title) !== '' ? trim($title) : self::DEFAULT_TITLE;

        return new self(
            tags: self::parseList($raw['tag'] ?? ''),
            title: $title,
            extraTags: self::parseList($raw['directory_tag'] ?? ''),
            groupByInitial: self::parseBool($raw['group_by_initial'] ?? true),
            baseUrl: self::parseString($raw['base_url'] ?? ''),
            timezone: self::parseString($raw['timezone'] ?? ''),
        );
    }

    public static function validate(mixed $config): ?string
    {
        if (! is_array($config)) {
            return '配置必须是对象。';
        }

        $tag = $config['tag'] ?? null;

        if (! is_string($tag) && ! is_int($tag)) {
            return '缺少配置项 tag：请在后台选择目标标签。';
        }

        if (trim((string) $tag) === '') {
            return '配置项 tag 不能为空：请在后台选择目标标签。';
        }

        foreach (['title', 'directory_tag', 'base_url', 'timezone'] as $field) {
            if (array_key_exists($field, $config) && $config[$field] !== null && ! is_string($config[$field])) {
                return sprintf('配置项 %s 必须是字符串。', $field);
            }
        }

        if (array_key_exists('group_by_initial', $config)
            && $config['group_by_initial'] !== null
            && ! is_bool($config['group_by_initial'])
            && ! in_array($config['group_by_initial'], [0, 1, '0', '1', 'true', 'false'], true)) {
            return '配置项 group_by_initial 必须是布尔值。';
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function parseList(mixed $value): array
    {
        $raw = is_int($value) ? (string) $value : (is_string($value) ? trim($value) : '');

        if ($raw === '') {
            return [];
        }

        $items = [];
        $seen = [];

        foreach (explode(',', $raw) as $part) {
            $part = trim($part);

            if ($part !== '' && ! isset($seen[$part])) {
                $seen[$part] = true;
                $items[] = $part;
            }
        }

        return $items;
    }

    private static function parseString(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    private static function parseBool(mixed $value): bool
    {
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
        }

        return (bool) $value;
    }
}
