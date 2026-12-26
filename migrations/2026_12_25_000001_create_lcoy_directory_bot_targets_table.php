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
use Illuminate\Database\Schema\Blueprint;

// 目录目标状态：一行 = 某机器人为某标签维护的目录讨论。
// 只存业务键（bot_user_id / tag_id / discussion_id），不外键平台表。
return Migration::createTable(
    'lcoy_directory_bot_targets',
    function (Blueprint $table): void {
        $table->increments('id');
        $table->unsignedInteger('bot_user_id');
        $table->string('task_key', 100);
        $table->unsignedInteger('tag_id');
        $table->string('tag_slug', 191)->default('');
        $table->unsignedInteger('discussion_id')->nullable();
        // 上次发布内容（Markdown）的 sha256：内容不变时跳过编辑，避免无意义修订。
        $table->string('signature', 64)->nullable();
        $table->timestamps();

        $table->unique(['bot_user_id', 'task_key', 'tag_id'], 'lcoy_directory_bot_targets_unique');
        $table->index(['bot_user_id', 'updated_at'], 'lcoy_directory_bot_targets_bot_time');
    }
);
