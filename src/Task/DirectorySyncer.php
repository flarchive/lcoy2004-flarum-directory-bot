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

use Flarum\Discussion\Event\Hidden;
use Flarum\User\User;
use Lcoy\BotPlatform\Action\BotAction;
use Lcoy\BotPlatform\Action\BotActionFailed;
use Lcoy\DirectoryBot\Model\DirectoryTarget;
use Lcoy\DirectoryBot\Repository\DirectoryTargetRepository;
use Lcoy\DirectoryBot\Toc\TocBuilder;
use Psr\Log\LoggerInterface;

/**
 * 目录同步执行器：按标签读取讨论、比较签名、原地编辑或首次创建目录讨论。
 */
final class DirectorySyncer
{
    private const PAGE_LIMIT = 50;
    private const MAX_PAGES = 200;

    public function __construct(
        private readonly BotAction $actions,
        private readonly DirectoryTargetRepository $targets,
        private readonly TocBuilder $builder,
        private readonly LoggerInterface $log,
    ) {
    }

    /**
     * @param array<int, array{id: int, slug: string, name: string}> $sourceTags
     * @param list<int> $extraTagIds
     */
    public function sync(
        User $actor,
        int $botUserId,
        DirectoryConfig $config,
        array $sourceTags,
        array $extraTagIds,
        string $baseUrl,
        string $updatedAt,
        int $eventDiscussionId = 0,
        ?string $eventClass = null,
    ): void {
        // 同一机器人任务的所有目录讨论都从条目里排除，避免多标签目录互相收录。
        $targetsByTag = [];
        $excludedDiscussionIds = [];

        foreach ($this->targets->allForBotTask($botUserId, DirectoryConfig::TASK_KEY) as $target) {
            $targetsByTag[(int) $target->tag_id] = $target;

            if ($target->discussion_id !== null && (int) $target->discussion_id > 0) {
                $excludedDiscussionIds[(int) $target->discussion_id] = true;
            }
        }

        foreach ($sourceTags as $tagId => $tag) {
            $tagIds = array_values(array_unique(array_merge([$tagId], $extraTagIds)));
            $tagSignature = $this->tagSignature($tagIds);
            $target = $targetsByTag[$tagId] ?? null;
            $existingId = $target?->discussion_id !== null ? (int) $target->discussion_id : 0;

            // 目录讨论被版主隐藏时尊重隐藏状态，不重建重复目录。
            if ($existingId > 0 && $eventDiscussionId === $existingId && $eventClass === Hidden::class) {
                continue;
            }

            // 目录讨论自身被删除时，事件里拿到的是该讨论 ID；先确认是否仍存在。
            if ($existingId > 0 && $eventDiscussionId === $existingId) {
                if ($this->actions->findDiscussion($actor, $existingId) === null) {
                    // 保留旧目标行用于原地覆盖，避免重建时多一次按标签查询。
                    $existingId = 0;
                }
            }

            $entries = $this->fetchDiscussions($actor, $tag['slug'], $excludedDiscussionIds);
            $toc = $this->builder->buildToc(
                $entries,
                $baseUrl,
                $tag['name'],
                $config->groupByInitial,
                $updatedAt,
            );

            // 附加标签配置或目录讨论标签被改动时，按配置的标签集合纠正一次；
            // 未变化时不发额外请求。
            if ($existingId > 0 && $target !== null && $target->tag_signature !== $tagSignature) {
                if (! $this->syncTags($actor, $existingId, $tagIds)) {
                    $existingId = 0;
                }
            }

            // 内容未变化：不 GET、不编辑、不新开帖；仅有标签变更时只记录新指纹。
            if ($existingId > 0 && $target !== null && $target->signature === $toc['signature']) {
                if ($target->tag_signature !== $tagSignature) {
                    $this->targets->save(
                        $botUserId,
                        DirectoryConfig::TASK_KEY,
                        $tagId,
                        $tag['slug'],
                        $existingId,
                        $toc['signature'],
                        $target->first_post_id !== null ? (int) $target->first_post_id : null,
                        $target,
                        $tagSignature,
                    );
                }

                continue;
            }

            if ($existingId > 0 && $target !== null) {
                $edit = $this->editExisting($actor, $existingId, $target, $toc['content']);

                if ($edit['exists']) {
                    $this->targets->save(
                        $botUserId,
                        DirectoryConfig::TASK_KEY,
                        $tagId,
                        $tag['slug'],
                        $existingId,
                        $toc['signature'],
                        $edit['firstPostId'],
                        $target,
                        $tagSignature,
                    );

                    $this->log->info(sprintf(
                        '[directory-bot] 已编辑标签「%s」目录讨论 #%d（%d 条）。',
                        $tag['name'],
                        $existingId,
                        count($entries),
                    ));

                    continue;
                }
            }

            $title = $this->title($config->title, $tag['name']);

            try {
                $created = $this->actions->startDiscussion($actor, $title, $toc['content'], [], $tagIds);
            } catch (BotActionFailed $e) {
                $message = $e->getMessage();

                if (stripos($message, 'tag') !== false || str_contains($message, '标签')) {
                    $message .= '（提示：若站点要求主/次标签数量，请在「附加标签」中补选标签，或为机器人授予 bypassTagCounts 权限。）';
                }

                throw new BotActionFailed($message, 0, $e);
            }

            $discussionId = (int) ($created['data']['id'] ?? 0);

            if ($discussionId <= 0) {
                throw new BotActionFailed('创建目录讨论后未返回讨论 ID。');
            }

            $firstPostId = (int) ($created['data']['relationships']['firstPost']['data']['id'] ?? 0);

            $this->targets->save(
                $botUserId,
                DirectoryConfig::TASK_KEY,
                $tagId,
                $tag['slug'],
                $discussionId,
                $toc['signature'],
                $firstPostId > 0 ? $firstPostId : null,
                $target,
                $tagSignature,
            );

            $excludedDiscussionIds[$discussionId] = true;

            $this->log->info(sprintf(
                '[directory-bot] 已为标签「%s」创建目录讨论 #%d（%d 条）。',
                $tag['name'],
                $discussionId,
                count($entries),
            ));
        }
    }

    /**
     * 原地编辑已有目录讨论。
     *
     * @return array{exists: bool, firstPostId: int|null} exists=false 表示原讨论已消失需重建
     */
    private function editExisting(
        User $actor,
        int $discussionId,
        DirectoryTarget $target,
        string $content,
    ): array {
        $knownFirstPostId = $target->first_post_id !== null ? (int) $target->first_post_id : 0;

        if ($knownFirstPostId > 0) {
            try {
                // 已知首帖 ID：直接 PATCH /posts/{id}，省去 GET 讨论定位首帖。
                return $this->editedResult(
                    $this->actions->editPost($actor, $knownFirstPostId, $content),
                    $knownFirstPostId,
                );
            } catch (BotActionFailed $e) {
                if (! $this->isMissingError($e)) {
                    throw $e;
                }

                if ($this->actions->findDiscussion($actor, $discussionId) === null) {
                    return ['exists' => false, 'firstPostId' => null];
                }

                // 记录的首帖 ID 可能已失效（如首帖被替换），回退为按讨论定位首帖。
                try {
                    return $this->editedResult(
                        $this->actions->editDiscussionContent($actor, $discussionId, $content),
                        0,
                    );
                } catch (BotActionFailed $fallback) {
                    if ($this->isMissingError($fallback)
                        && $this->actions->findDiscussion($actor, $discussionId) === null) {
                        return ['exists' => false, 'firstPostId' => null];
                    }

                    throw $e;
                }
            }
        }

        try {
            return $this->editedResult(
                $this->actions->editDiscussionContent($actor, $discussionId, $content),
                0,
            );
        } catch (BotActionFailed $e) {
            if (! $this->isMissingError($e) || $this->actions->findDiscussion($actor, $discussionId) !== null) {
                throw $e;
            }

            return ['exists' => false, 'firstPostId' => null];
        }
    }

    /**
     * @param array<string, mixed> $response
     * @return array{exists: bool, firstPostId: int|null}
     */
    private function editedResult(array $response, int $fallbackPostId): array
    {
        $postId = (int) ($response['data']['id'] ?? 0);

        if ($postId <= 0) {
            $postId = $fallbackPostId;
        }

        return [
            'exists' => true,
            'firstPostId' => $postId > 0 ? $postId : null,
        ];
    }

    private function isMissingError(BotActionFailed $e): bool
    {
        $message = $e->getMessage();

        // 兼容 JSON:API errors（[404]）与非 JSON:API 的 HTTP 404 响应。
        return preg_match('/\b404\b/', $message) === 1
            || str_contains($message, '不存在')
            || str_contains($message, '已被删除');
    }

    /**
     * 把目录讨论的标签集合对齐为配置要求。
     *
     * @param list<int> $desiredTagIds
     * @return bool false 表示目录讨论已不可见/不存在，需要重建
     */
    private function syncTags(User $actor, int $discussionId, array $desiredTagIds): bool
    {
        $rows = $this->actions->discussionTags($actor, $discussionId);

        if ($rows === null) {
            return false;
        }

        $current = [];

        foreach ($rows as $row) {
            $id = is_array($row) ? (int) ($row['id'] ?? 0) : 0;

            if ($id > 0) {
                $current[] = $id;
            }
        }

        $current = array_values(array_unique($current));
        $desired = array_values(array_unique(array_map('intval', $desiredTagIds)));
        $currentSorted = $current;
        $desiredSorted = $desired;
        sort($currentSorted, SORT_NUMERIC);
        sort($desiredSorted, SORT_NUMERIC);

        if ($currentSorted !== $desiredSorted) {
            $this->actions->tagDiscussion($actor, $discussionId, $desired);

            $this->log->info(sprintf(
                '[directory-bot] 已同步目录讨论 #%d 的标签（%s）。',
                $discussionId,
                implode(', ', $desired),
            ));
        }

        return true;
    }

    /**
     * @param list<int> $tagIds
     */
    private function tagSignature(array $tagIds): string
    {
        $ids = array_values(array_unique(array_map('intval', $tagIds)));
        sort($ids, SORT_NUMERIC);

        return hash('sha256', implode(',', $ids));
    }

    private function title(string $template, string $tagName): string
    {
        $title = trim(str_replace('{tag}', $tagName, $template));

        return $title !== '' ? $title : $tagName.' · 目录';
    }

    /**
     * 分页读取标签下全部讨论（排除本任务所有目录讨论自身）。
     *
     * @param array<int, bool> $excludeIds 讨论 ID => true
     * @return array<int, array{id: int, title: string}>
     */
    private function fetchDiscussions(User $actor, string $tagSlug, array $excludeIds): array
    {
        $entries = [];
        $seen = [];
        $offset = 0;

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $payload = $this->actions->discussionsByTag($actor, $tagSlug, [
                'page' => ['offset' => $offset, 'limit' => self::PAGE_LIMIT],
                // 目录只需要标题，避免序列化并传输整份讨论资源。
                'fields' => ['discussions' => 'title'],
            ]);

            $data = $payload['data'] ?? null;

            if (! is_array($data) || $data === []) {
                break;
            }

            foreach ($data as $row) {
                if (! is_array($row) || ($row['type'] ?? '') !== 'discussions') {
                    continue;
                }

                $id = (int) ($row['id'] ?? 0);

                if ($id <= 0 || isset($excludeIds[$id]) || isset($seen[$id])) {
                    continue;
                }

                $attributes = is_array($row['attributes'] ?? null) ? $row['attributes'] : [];
                $title = trim((string) ($attributes['title'] ?? ''));

                if ($title === '') {
                    continue;
                }

                $seen[$id] = true;

                $entries[] = [
                    'id' => $id,
                    'title' => $title,
                ];
            }

            $offset += count($data);

            $links = $payload['links'] ?? null;

            if (is_array($links)) {
                $next = $links['next'] ?? null;

                if (! is_string($next) || $next === '') {
                    break;
                }

                continue;
            }

            if (count($data) < self::PAGE_LIMIT) {
                break;
            }
        }

        return $entries;
    }
}
