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

use Flarum\User\User;
use Lcoy\BotPlatform\Action\BotAction;
use Lcoy\BotPlatform\Action\BotActionFailed;

/**
 * 单次运行内的标签目录：一次性拉取标签列表并建立索引，
 * 统一负责源标签/附加标签解析与事件受影响标签判断。
 */
final class TagCatalog
{
    /** @var array<string, array<string, mixed>>|null */
    private ?array $index = null;

    public function __construct(
        private readonly BotAction $actions,
    ) {
    }

    /**
     * @param list<string> $references
     * @return array<int, array{id: int, slug: string, name: string}> 按标签 ID 索引、保持配置顺序
     */
    public function resolveSourceTags(User $actor, array $references): array
    {
        return $this->resolveUniqueTags($actor, $references, '目标标签');
    }

    /**
     * @param list<string> $references
     * @return list<int>
     */
    public function resolveExtraTagIds(User $actor, array $references): array
    {
        return array_keys($this->resolveUniqueTags($actor, $references, '附加标签'));
    }

    /**
     * 事件触发时计算受影响的标签 ID；返回 null 表示无法判断，需要全量处理。
     *
     * @return list<int>|null
     */
    public function affectedTagIds(User $actor, array $context): ?array
    {
        if (($context['trigger'] ?? null) !== 'event') {
            return null;
        }

        $oldIds = $this->positiveIds($context['old_tag_ids'] ?? []);
        $discussionId = (int) ($context['discussion_id'] ?? 0);

        if ($discussionId <= 0) {
            return $oldIds !== [] ? $oldIds : null;
        }

        try {
            $tags = $this->actions->discussionTags($actor, $discussionId);
        } catch (BotActionFailed) {
            $tags = null;
        }

        if ($tags === null) {
            return $oldIds !== [] ? $oldIds : null;
        }

        $currentIds = [];

        foreach ($tags as $row) {
            if (is_array($row) && (int) ($row['id'] ?? 0) > 0) {
                $currentIds[] = (int) $row['id'];
            }
        }

        return array_values(array_unique(array_merge($currentIds, $oldIds)));
    }

    /**
     * @param list<string> $references
     * @return array<int, array{id: int, slug: string, name: string}> 按标签 ID 去重并保留首次出现的顺序
     */
    private function resolveUniqueTags(User $actor, array $references, string $label): array
    {
        $resolved = [];

        foreach ($this->resolveReferences($actor, $references, $label) as $tag) {
            $resolved[$tag['id']] ??= $tag;
        }

        return $resolved;
    }

    /**
     * @param list<string> $references
     * @return list<array{id: int, slug: string, name: string}>
     */
    private function resolveReferences(User $actor, array $references, string $label): array
    {
        if ($references === []) {
            return [];
        }

        $resolved = [];
        $index = $this->index($actor);

        foreach ($references as $reference) {
            $tag = $index[$reference] ?? $this->actions->findTag($actor, $reference);

            if ($tag === null) {
                throw new BotActionFailed(sprintf(
                    '找不到%s「%s」：标签不存在或机器人不可见。',
                    $label,
                    $reference,
                ));
            }

            $tagId = (int) ($tag['id'] ?? 0);

            if ($tagId <= 0) {
                throw new BotActionFailed(sprintf('%s「%s」响应缺少有效 ID。', $label, $reference));
            }

            $attributes = is_array($tag['attributes'] ?? null) ? $tag['attributes'] : [];
            $slug = trim((string) ($attributes['slug'] ?? ''));
            $name = trim((string) ($attributes['name'] ?? ''));

            $resolved[] = [
                'id' => $tagId,
                'slug' => $slug !== '' ? $slug : (string) $tagId,
                'name' => $name !== '' ? $name : ($slug !== '' ? $slug : '标签 #'.$tagId),
            ];
        }

        return $resolved;
    }

    /**
     * 一次拉取标签列表并建立索引，避免多标签配置逐个 GET /tags/{id}。
     *
     * @return array<string, array<string, mixed>>
     */
    private function index(User $actor): array
    {
        if ($this->index !== null) {
            return $this->index;
        }

        $payload = $this->actions->listTags($actor, [
            'page' => ['limit' => 50],
            // 只需要名称与 slug 用于解析配置，减少标签列表响应体积。
            'fields' => ['tags' => 'name,slug'],
        ]);
        $rows = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $index = [];

        foreach ($rows as $row) {
            if (! is_array($row) || ($row['type'] ?? '') !== 'tags') {
                continue;
            }

            $id = trim((string) ($row['id'] ?? ''));

            if ($id === '') {
                continue;
            }

            $attributes = is_array($row['attributes'] ?? null) ? $row['attributes'] : [];
            $slug = trim((string) ($attributes['slug'] ?? ''));
            $name = trim((string) ($attributes['name'] ?? ''));

            $references = [$id];

            if ($slug !== '') {
                $references[] = $slug;

                // Flarum 2 的 slug 形如 "3-general"；兼容提交纯 slug 的情况。
                if (str_contains($slug, '-')) {
                    $plain = substr($slug, strpos($slug, '-') + 1);

                    if ($plain !== '') {
                        $references[] = $plain;
                    }
                }
            }

            if ($name !== '') {
                $references[] = $name;
            }

            foreach ($references as $reference) {
                $index[$reference] ??= $row;
            }
        }

        return $this->index = $index;
    }

    /**
     * @return list<int>
     */
    private function positiveIds(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        $ids = [];

        foreach ($values as $value) {
            $id = (int) $value;

            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }
}
