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

use Flarum\Discussion\Event\Deleted;
use Flarum\Discussion\Event\Hidden;
use Flarum\Discussion\Event\Renamed;
use Flarum\Discussion\Event\Restored;
use Flarum\Discussion\Event\Started;
use Flarum\Http\UrlGenerator;
use Flarum\Post\Event\Posted;
use Flarum\Tags\Event\DiscussionWasTagged;
use Flarum\User\User;
use Lcoy\BotPlatform\Action\BotAction;
use Lcoy\BotPlatform\Action\BotActionFailed;
use Lcoy\BotPlatform\Task\AbstractBotTaskType;

/**
 * 目录机器人任务入口：负责任务元数据、事件上下文收集和参数校验，
 * 具体标签解析与目录同步分别由 TagCatalog / DirectorySyncer 完成。
 *
 * 触发来源：
 *  - 定时（getSchedule）：定期全量重建，兜底事件遗漏；
 *  - 事件（getEvents）：新讨论、标题变更、隐藏/恢复/删除、标签变更。
 *
 * 每次执行读取标签下讨论并重建目录，因此「讨论改标签后不再属于该标签」
 * 会自动从目录移除；内容哈希一致时跳过编辑，避免无意义修订。
 */
final class DirectoryTask extends AbstractBotTaskType
{
    public const KEY = DirectoryConfig::TASK_KEY;

    public function __construct(
        private readonly BotAction $actions,
        private readonly UrlGenerator $url,
        private readonly DirectorySyncer $syncer,
    ) {
    }

    public function getKey(): string
    {
        return self::KEY;
    }

    public function getLabel(): string
    {
        return '标签目录自动维护';
    }

    /**
     * startDiscussion 用于首次创建目录讨论；discussion.reply 用于编辑
     * 自己目录帖的首帖（Flarum 编辑自有帖需具备回复权限）。
     *
     * @return array<int, string>
     */
    public function getRequiredCapabilities(): array
    {
        return ['startDiscussion', 'discussion.reply'];
    }

    /**
     * 定期全量刷新，兜底事件遗漏；实际执行频率还受平台 tick 频率约束。
     */
    public function getSchedule(): ?string
    {
        return '*/30 * * * *';
    }

    /**
     * Posted 由平台内置监听器触发；其余事件由本扩展监听后交给
     * EventPlanner。新讨论首帖会同时触发 Posted 与 Started，这里只订阅
     * Posted，避免同一新讨论重复入队。
     *
     * @return array<int, class-string>
     */
    public function getEvents(): array
    {
        return [
            Posted::class,
            Renamed::class,
            Hidden::class,
            Restored::class,
            Deleted::class,
            DiscussionWasTagged::class,
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getConfigSchema(): array
    {
        return [
            'tag' => [
                'type' => 'tags',
                'required' => true,
                'default' => '',
                'label' => '目标标签',
                'description' => '可多选：为每个选中的标签分别维护一份目录讨论，目录发布在各自对应的标签下，互不干扰。',
            ],
            'title' => [
                'type' => 'string',
                'required' => false,
                'default' => DirectoryConfig::DEFAULT_TITLE,
                'label' => '目录标题模板',
                'description' => '每个标签的目录标题模板，{tag} 会替换为该标签名；仅首次创建目录时生效。',
            ],
            'directory_tag' => [
                'type' => 'tags',
                'required' => false,
                'default' => '',
                'label' => '附加标签（可选）',
                'description' => '可选：每个目录讨论额外携带的标签（可多选）；目录始终发布在各自的目标标签下，留空即可。若站点要求主/次标签数量，请在这里补选。',
            ],
            'group_by_initial' => [
                'type' => 'boolean',
                'required' => false,
                'default' => true,
                'label' => '按首字母分组',
                'description' => '按标题首字母分组（A-Z，数字与符号归入 #）；关闭后仅按首字母排序的平铺列表。',
            ],
            'base_url' => [
                'type' => 'string',
                'required' => false,
                'default' => '',
                'label' => '站点公开地址',
                'description' => '目录链接使用的公开地址，例如 https://forum.example.com；留空则使用 Flarum 站点配置（若站点配置为 127.0.0.1，请在此填写公网地址）。',
            ],
            'timezone' => [
                'type' => 'string',
                'required' => false,
                'default' => '',
                'label' => '更新时间时区',
                'description' => '目录末尾「最后更新」使用的时区，例如 Asia/Shanghai；留空则使用服务器时区。',
            ],
        ];
    }

    public function validateContext(array $context): ?string
    {
        return DirectoryConfig::validate($context['config'] ?? []);
    }

    /**
     * 只读取事件上的标量属性，禁止关系查询（运行在用户请求进程里）。
     *
     * @return array<string, mixed>
     */
    public function buildContext(object $event): array
    {
        if ($event instanceof Posted) {
            return [
                'target_id' => (int) $event->post->id,
                'discussion_id' => (int) $event->post->discussion_id,
                'post_id' => (int) $event->post->id,
                'post_number' => (int) ($event->post->number ?? 0),
            ];
        }

        if ($event instanceof Started) {
            return [
                'target_id' => (int) $event->discussion->id,
                'discussion_id' => (int) $event->discussion->id,
            ];
        }

        if ($event instanceof Renamed) {
            return [
                'target_id' => (int) $event->discussion->id,
                'discussion_id' => (int) $event->discussion->id,
                'old_title' => (string) $event->oldTitle,
            ];
        }

        if ($event instanceof Hidden || $event instanceof Restored || $event instanceof Deleted) {
            return [
                'target_id' => (int) $event->discussion->id,
                'discussion_id' => (int) $event->discussion->id,
            ];
        }

        if (class_exists(DiscussionWasTagged::class) && $event instanceof DiscussionWasTagged) {
            return [
                'target_id' => (int) $event->discussion->id,
                'discussion_id' => (int) $event->discussion->id,
                'old_tag_ids' => array_values(array_map(
                    static fn ($tag): int => (int) $tag->id,
                    $event->oldTags,
                )),
            ];
        }

        return [];
    }

    /**
     * 默认事件去重键是永久的（key|bot|event|target），同一讨论后续再
     * 改名/换标签会被永久吞掉。目录任务本身幂等，这里用「事件签名 +
     * 分钟桶」：同一状态同一分钟内重复事件合并，状态变化或下一分钟可重跑。
     */
    public function dedupeKey(array $context): string
    {
        if (($context['trigger'] ?? null) !== 'event') {
            return parent::dedupeKey($context);
        }

        $eventClass = (string) ($context['event'] ?? '');
        $isReply = $eventClass === Posted::class && (int) ($context['post_number'] ?? 0) > 1;

        // 回复永远不会改变目录，同一机器人只保留一条永久去重键，
        // 避免论坛活跃时每分钟都产生一次无意义的队列任务与运行记录。
        if ($isReply) {
            return implode('|', [
                $this->getKey(),
                (int) ($context['bot_user_id'] ?? 0),
                'reply',
            ]);
        }

        $payload = json_encode([
            $eventClass,
            (string) ($context['target_id'] ?? '0'),
            (string) ($context['discussion_id'] ?? '0'),
            is_array($context['old_tag_ids'] ?? null) ? $context['old_tag_ids'] : [],
            (string) ($context['old_title'] ?? ''),
            (string) ($context['post_number'] ?? ''),
        ]) ?: '';

        return implode('|', [
            $this->getKey(),
            (int) ($context['bot_user_id'] ?? 0),
            (string) intdiv(time(), 60),
            substr(hash('sha256', $payload), 0, 32),
        ]);
    }

    public function execute(array $context, User $actor): void
    {
        // 回复帖不改变目录条目（标题/存在性/标签）；首帖才是新讨论。
        if ($this->isIrrelevantReply($context)) {
            return;
        }

        $config = DirectoryConfig::fromContext($context);
        $catalog = new TagCatalog($this->actions);

        // 事件触发时只重建受影响标签的目录，避免所有标签全量刷新。
        $affectedTagIds = $catalog->affectedTagIds($actor, $context);

        if ($affectedTagIds !== null) {
            $configuredIds = $this->numericTagIds($config->tags);

            // 配置全部为数字标签 ID 时，先做本地交集判断：事件与目标标签
            // 无关就直接返回，连解析标签列表的 GET /tags 也省掉。
            if ($configuredIds !== null && array_intersect($configuredIds, $affectedTagIds) === []) {
                return;
            }
        }

        $sourceTags = $catalog->resolveSourceTags($actor, $config->tags);

        if ($sourceTags === []) {
            throw new BotActionFailed('配置项 tag 未包含有效标签：请在后台重新选择目标标签。');
        }

        if ($affectedTagIds !== null) {
            $sourceTags = array_intersect_key($sourceTags, array_flip($affectedTagIds));

            if ($sourceTags === []) {
                return;
            }
        }

        $isEvent = ($context['trigger'] ?? null) === 'event';
        $eventDiscussionId = $isEvent ? (int) ($context['discussion_id'] ?? 0) : 0;
        $eventClass = $isEvent ? (string) ($context['event'] ?? '') : null;

        $this->syncer->sync(
            $actor,
            (int) ($context['bot_user_id'] ?? 0),
            $config,
            $sourceTags,
            $catalog->resolveExtraTagIds($actor, $config->extraTags),
            $this->baseUrl($config->baseUrl),
            $this->timestamp($config->timezone),
            $eventDiscussionId,
            $eventClass,
        );
    }

    private function isIrrelevantReply(array $context): bool
    {
        if (($context['trigger'] ?? null) !== 'event') {
            return false;
        }

        if (($context['event'] ?? null) !== Posted::class) {
            return false;
        }

        return (int) ($context['post_number'] ?? 0) > 1;
    }

    /**
     * 配置项全部为数字标签 ID 时返回 ID 列表；包含 slug/名称时返回 null。
     *
     * @param list<string> $references
     * @return list<int>|null
     */
    private function numericTagIds(array $references): ?array
    {
        if ($references === []) {
            return null;
        }

        $ids = [];

        foreach ($references as $reference) {
            if (! ctype_digit($reference) || (int) $reference <= 0) {
                return null;
            }

            $ids[] = (int) $reference;
        }

        return array_values(array_unique($ids));
    }

    private function baseUrl(string $configured): string
    {
        if ($configured !== '') {
            return rtrim($configured, '/');
        }

        return rtrim($this->url->to('forum')->base(), '/');
    }

    private function timestamp(string $timezone): string
    {
        $timezone = trim($timezone);

        if ($timezone === '') {
            $ini = ini_get('date.timezone');
            $timezone = is_string($ini) && $ini !== '' ? $ini : 'UTC';
        }

        try {
            $zone = new \DateTimeZone($timezone);
        } catch (\Throwable) {
            $zone = new \DateTimeZone('UTC');
        }

        return (new \DateTimeImmutable('now', $zone))->format('Y-m-d H:i');
    }
}
