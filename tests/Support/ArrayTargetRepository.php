<?php

declare(strict_types=1);

namespace Lcoy\DirectoryBot\Tests\Support;

use Lcoy\DirectoryBot\Model\DirectoryTarget;
use Lcoy\DirectoryBot\Repository\DirectoryTargetRepository;

/**
 * 内存中的目录目标状态仓库，避免单元测试依赖数据库。
 */
final class ArrayTargetRepository extends DirectoryTargetRepository
{
    /** @var array<string, DirectoryTarget> */
    public array $targets = [];

    public function find(int $botUserId, string $taskKey, int $tagId): ?DirectoryTarget
    {
        return $this->targets[$this->key($botUserId, $taskKey, $tagId)] ?? null;
    }

    public function allForBotTask(int $botUserId, string $taskKey): array
    {
        $result = [];

        foreach ($this->targets as $target) {
            if ((int) $target->bot_user_id === $botUserId && $target->task_key === $taskKey) {
                $result[] = $target;
            }
        }

        return $result;
    }

    public function save(
        int $botUserId,
        string $taskKey,
        int $tagId,
        string $tagSlug,
        int $discussionId,
        string $signature,
        ?int $firstPostId = null,
        ?DirectoryTarget $target = null,
        ?string $tagSignature = null,
    ): DirectoryTarget {
        $target ??= $this->find($botUserId, $taskKey, $tagId) ?? new DirectoryTarget();

        $target->bot_user_id = $botUserId;
        $target->task_key = $taskKey;
        $target->tag_id = $tagId;
        $target->tag_slug = $tagSlug;
        $target->discussion_id = $discussionId;
        $target->signature = $signature;
        $target->first_post_id = $firstPostId;
        $target->tag_signature = $tagSignature;

        $this->targets[$this->key($botUserId, $taskKey, $tagId)] = $target;

        return $target;
    }

    private function key(int $botUserId, string $taskKey, int $tagId): string
    {
        return $botUserId.'|'.$taskKey.'|'.$tagId;
    }
}
