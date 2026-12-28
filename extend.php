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

namespace Lcoy\DirectoryBot;

use Flarum\Discussion\Event\Deleted;
use Flarum\Discussion\Event\Hidden;
use Flarum\Discussion\Event\Renamed;
use Flarum\Discussion\Event\Restored;
use Flarum\Extend;
use Flarum\Tags\Event\DiscussionWasTagged;
use Lcoy\BotPlatform\Event\EventPlanner;
use Lcoy\BotPlatform\Extend\BotTaskTypes;
use Lcoy\DirectoryBot\Task\DirectoryTask;

/**
 * 事件桥：运行在用户 HTTP 请求进程里，必须绝对安全——bot-platform
 * 未启用、容器不可用或任何异常都静默跳过，绝不影响正常发帖/改标签。
 */
$forward = static function (object $event): void {
    if (! class_exists(EventPlanner::class)) {
        return;
    }

    try {
        resolve(EventPlanner::class)->dispatch($event);
    } catch (\Throwable) {
        // 平台未启用或容器缺少绑定时不产生副作用。
    }
};

return [
    // 注册目录任务类型：平台加载后可在机器人配置里启用 "directory-bot"。
    (new BotTaskTypes())
        ->add(DirectoryTask::class),

    // 平台内置只监听 Posted / Started；目录关心的其他事件由本扩展监听并
    // 交给 EventPlanner 统一匹配、去重、入队。
    (new Extend\Event())
        ->listen(Renamed::class, $forward)
        ->listen(Hidden::class, $forward)
        ->listen(Restored::class, $forward)
        ->listen(Deleted::class, $forward)
        ->listen(DiscussionWasTagged::class, $forward),
];
