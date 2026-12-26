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

use Flarum\Database\Migration;

// 记录目录讨论首帖 ID：更新目录时直接编辑帖子，省去每次先 GET 讨论定位首帖。
return Migration::addColumns(
    'lcoy_directory_bot_targets',
    [
        'first_post_id' => [
            'type' => 'integer',
            'unsigned' => true,
            'nullable' => true,
        ],
    ]
);
