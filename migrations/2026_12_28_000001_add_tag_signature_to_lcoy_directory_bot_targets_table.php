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

// 记录上次同步的目录讨论标签集合指纹：配置的附加标签变化时同步讨论标签，
// 未变化时无需额外 GET 讨论标签。
return Migration::addColumns(
    'lcoy_directory_bot_targets',
    [
        'tag_signature' => [
            'type' => 'string',
            'length' => 64,
            'nullable' => true,
        ],
    ]
);
