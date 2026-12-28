<?php

declare(strict_types=1);

namespace Lcoy\DirectoryBot\Tests\Support;

use Flarum\User\User;
use Lcoy\BotPlatform\Action\BotAction;
use Lcoy\BotPlatform\Action\BotActionFailed;

/**
 * BotAction 测试替身：只实现目录任务用到的方法，不发起任何 HTTP 请求。
 */
final class FakeBotAction extends BotAction
{
    /** @var array<string, array<string, mixed>> 按 ID / slug / 完整 slug / 名称索引 */
    public array $tags = [];

    /** @var array<string, array<int, array{id: int, title: string}>> slug => 讨论列表 */
    public array $discussionsBySlug = [];

    /** @var array<int, array<string, mixed>> 已发出的标签列表查询参数 */
    public array $listTagQueries = [];

    /** @var array<int, array<string, mixed>> 已发出的按标签讨论查询参数 */
    public array $discussionListQueries = [];

    /** @var array<int, bool> 仍然存在的讨论 ID */
    public array $existingDiscussionIds = [];

    /** @var array<int, array<int, array<string, mixed>>> 讨论 ID => 标签资源 */
    public array $discussionTagsById = [];

    /** @var array<int, int> 讨论 ID => 首帖 ID */
    public array $postIdsByDiscussion = [];

    /** @var array<int, array<string, mixed>> */
    public array $started = [];

    /** @var array<int, array{discussion_id: int, post_id: int, content: string}> */
    public array $edited = [];

    /** @var array<int, array{discussion_id: int, tag_ids: array<int, int>}> */
    public array $tagUpdates = [];

    public int $discussionTagCalls = 0;

    public int $discussionLookups = 0;

    public int $discussionListCalls = 0;

    public int $listTagsCalls = 0;

    public int $nextDiscussionId = 1000;

    public int $nextPostId = 5000;

    public ?\Throwable $startFailure = null;

    public function __construct()
    {
    }

    public function findTag(User $actor, int|string $tag): ?array
    {
        return $this->tags[(string) $tag] ?? null;
    }

    public function listTags(User $actor, array $queryParams = []): array
    {
        $this->listTagsCalls++;
        $this->listTagQueries[] = $queryParams;

        $unique = [];

        foreach ($this->tags as $tag) {
            $unique[(string) ($tag['id'] ?? '')] = $tag;
        }

        return ['data' => array_values($unique)];
    }

    public function discussionsByTag(User $actor, string $tagSlug, array $queryParams = []): array
    {
        $this->discussionListCalls++;
        $this->discussionListQueries[] = $queryParams;

        $all = $this->discussionsBySlug[$tagSlug] ?? [];
        $offset = (int) ($queryParams['page']['offset'] ?? 0);
        $limit = (int) ($queryParams['page']['limit'] ?? 20);
        $slice = array_slice($all, $offset, $limit);

        $data = array_map(static fn (array $entry): array => [
            'type' => 'discussions',
            'id' => (string) $entry['id'],
            'attributes' => ['title' => $entry['title']],
        ], $slice);

        $nextOffset = $offset + count($slice);
        $hasMore = $nextOffset < count($all);

        return [
            'data' => $data,
            'links' => [
                'next' => $hasMore
                    ? sprintf('https://forum.test/api/discussions?page[offset]=%d&page[limit]=%d', $nextOffset, $limit)
                    : null,
            ],
        ];
    }

    public function findDiscussion(User $actor, int $discussionId, array $include = []): ?array
    {
        $this->discussionLookups++;

        if (! isset($this->existingDiscussionIds[$discussionId])) {
            return null;
        }

        $payload = [
            'type' => 'discussions',
            'id' => (string) $discussionId,
            'attributes' => ['title' => 'TOC'],
        ];

        if (in_array('firstPost', $include, true) && isset($this->postIdsByDiscussion[$discussionId])) {
            $payload['relationships'] = [
                'firstPost' => [
                    'data' => [
                        'type' => 'posts',
                        'id' => (string) $this->postIdsByDiscussion[$discussionId],
                    ],
                ],
            ];
        }

        return $payload;
    }

    public function discussionTags(User $actor, int $discussionId): ?array
    {
        $this->discussionTagCalls++;

        if (! isset($this->existingDiscussionIds[$discussionId])) {
            return null;
        }

        return $this->discussionTagsById[$discussionId] ?? [];
    }

    public function tagDiscussion(User $actor, int $discussionId, array $tagIds): array
    {
        if (! isset($this->existingDiscussionIds[$discussionId])) {
            throw new BotActionFailed(sprintf('无法修改讨论 #%d 的标签：讨论不存在或不可见。', $discussionId));
        }

        $normalized = array_map('intval', $tagIds);

        $this->tagUpdates[] = [
            'discussion_id' => $discussionId,
            'tag_ids' => $normalized,
        ];
        $this->discussionTagsById[$discussionId] = array_map(
            static fn (int $tagId): array => ['type' => 'tags', 'id' => (string) $tagId],
            $normalized,
        );

        return [
            'data' => [
                'type' => 'discussions',
                'id' => (string) $discussionId,
            ],
        ];
    }

    public function startDiscussion(
        User $actor,
        string $title,
        string $content,
        array $attributes = [],
        array $tagIds = [],
    ): array {
        if ($this->startFailure !== null) {
            throw $this->startFailure;
        }

        $id = $this->nextDiscussionId++;
        $postId = $this->nextPostId++;

        $this->started[] = [
            'title' => $title,
            'content' => $content,
            'attributes' => $attributes,
            'tag_ids' => $tagIds,
        ];
        $this->existingDiscussionIds[$id] = true;
        $this->postIdsByDiscussion[$id] = $postId;
        $this->discussionTagsById[$id] = array_map(
            static fn (int $tagId): array => ['type' => 'tags', 'id' => (string) $tagId],
            array_map('intval', $tagIds),
        );

        return [
            'data' => [
                'type' => 'discussions',
                'id' => (string) $id,
                'relationships' => [
                    'firstPost' => [
                        'data' => [
                            'type' => 'posts',
                            'id' => (string) $postId,
                        ],
                    ],
                ],
            ],
        ];
    }

    public function editPost(User $actor, int $postId, string $content): array
    {
        $discussionId = array_search($postId, $this->postIdsByDiscussion, true);

        if ($discussionId === false || ! isset($this->existingDiscussionIds[(int) $discussionId])) {
            throw new BotActionFailed(sprintf('无法编辑帖子 #%d：帖子不存在或讨论已被删除。', $postId));
        }

        $this->edited[] = [
            'discussion_id' => (int) $discussionId,
            'post_id' => $postId,
            'content' => $content,
        ];

        return [
            'data' => [
                'type' => 'posts',
                'id' => (string) $postId,
            ],
        ];
    }

    public function editDiscussionContent(User $actor, int $discussionId, string $content): array
    {
        $postId = $this->postIdsByDiscussion[$discussionId] ?? 0;

        if ($postId <= 0) {
            throw new BotActionFailed(sprintf('无法编辑讨论 #%d：讨论不存在或没有首帖。', $discussionId));
        }

        return $this->editPost($actor, $postId, $content);
    }
}
