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

namespace Lcoy\DirectoryBot\Repository;

use Lcoy\DirectoryBot\Model\DirectoryTarget;

/**
 * 目录目标状态的读写入口。独立成类便于测试替身替换，不与具体任务耦合。
 */
class DirectoryTargetRepository
{
    public function find(int $botUserId, string $taskKey, int $tagId): ?DirectoryTarget
    {
        return DirectoryTarget::query()
            ->where('bot_user_id', $botUserId)
            ->where('task_key', $taskKey)
            ->where('tag_id', $tagId)
            ->first();
    }

    /**
     * 某机器人某任务维护的全部目录目标（用于排除所有目录讨论自身）。
     *
     * @return array<int, DirectoryTarget>
     */
    public function allForBotTask(int $botUserId, string $taskKey): array
    {
        return DirectoryTarget::query()
            ->where('bot_user_id', $botUserId)
            ->where('task_key', $taskKey)
            ->get()
            ->all();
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
        // 同步流程已持有目标记录时直接复用，省掉一次按主键条件查询。
        $target ??= $this->find($botUserId, $taskKey, $tagId);

        if ($target === null) {
            $target = new DirectoryTarget();
            $target->bot_user_id = $botUserId;
            $target->task_key = $taskKey;
            $target->tag_id = $tagId;
        }

        $target->tag_slug = $tagSlug;
        $target->discussion_id = $discussionId;
        $target->signature = $signature;
        $target->first_post_id = $firstPostId;
        $target->tag_signature = $tagSignature;

        $target->save();

        return $target;
    }
}
