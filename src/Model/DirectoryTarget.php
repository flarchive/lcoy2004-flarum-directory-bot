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

namespace Lcoy\DirectoryBot\Model;

use Flarum\Database\AbstractModel;

/**
 * 目录目标状态：某机器人为某个标签维护的目录讨论。
 *
 * @property int $id
 * @property int $bot_user_id
 * @property string $task_key
 * @property int $tag_id
 * @property string $tag_slug
 * @property int|null $discussion_id
 * @property int|null $first_post_id
 * @property string|null $signature
 * @property string|null $tag_signature
 */
class DirectoryTarget extends AbstractModel
{
    protected $table = 'lcoy_directory_bot_targets';

    public $timestamps = true;

    protected $casts = [
        'bot_user_id' => 'integer',
        'tag_id' => 'integer',
        'discussion_id' => 'integer',
        'first_post_id' => 'integer',
    ];
}
