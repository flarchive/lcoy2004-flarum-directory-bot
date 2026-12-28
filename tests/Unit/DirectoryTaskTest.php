<?php

declare(strict_types=1);

namespace Lcoy\DirectoryBot\Tests\Unit;

use Flarum\Discussion\Discussion;
use Flarum\Discussion\Event\Deleted;
use Flarum\Discussion\Event\Hidden;
use Flarum\Discussion\Event\Renamed;
use Flarum\Discussion\Event\Restored;
use Flarum\Discussion\Event\Started;
use Flarum\Post\CommentPost;
use Flarum\Post\Event\Posted;
use Flarum\Tags\Event\DiscussionWasTagged;
use Flarum\Tags\Tag;
use Flarum\User\User;
use Lcoy\BotPlatform\Task\BotTaskType;
use Lcoy\DirectoryBot\Repository\DirectoryTargetRepository;
use Lcoy\DirectoryBot\Task\DirectorySyncer;
use Lcoy\DirectoryBot\Task\DirectoryTask;
use Lcoy\DirectoryBot\Tests\Support\ArrayTargetRepository;
use Lcoy\DirectoryBot\Tests\Support\FakeBotAction;
use Lcoy\DirectoryBot\Tests\Support\FakeUrlGenerator;
use Lcoy\DirectoryBot\Toc\TocBuilder;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class DirectoryTaskTest extends TestCase
{
    private FakeBotAction $actions;

    private FakeUrlGenerator $url;

    private ArrayTargetRepository $targets;

    private DirectoryTask $task;

    private User $actor;

    protected function setUp(): void
    {
        $this->actions = new FakeBotAction();
        $this->url = new FakeUrlGenerator('https://forum.test');
        $this->targets = new ArrayTargetRepository();
        $this->actor = new User();

        $this->actions->tags['news'] = $this->tagResource(5, '5-news', '公告');
        $this->actions->tags['5'] = $this->actions->tags['news'];
        $this->actions->tags['5-news'] = $this->actions->tags['news'];

        $this->task = new DirectoryTask(
            $this->actions,
            $this->url,
            new DirectorySyncer(
                $this->actions,
                $this->targets,
                new TocBuilder(),
                new NullLogger(),
            ),
        );
    }

    public function test_implements_task_contract_and_declares_metadata(): void
    {
        $this->assertInstanceOf(BotTaskType::class, $this->task);
        $this->assertSame('directory-bot', $this->task->getKey());
        $this->assertSame('*/30 * * * *', $this->task->getSchedule());
        $this->assertSame(['startDiscussion', 'discussion.reply'], $this->task->getRequiredCapabilities());
        $this->assertContains(Posted::class, $this->task->getEvents());
        $this->assertContains(DiscussionWasTagged::class, $this->task->getEvents());

        $schema = $this->task->getConfigSchema();
        $this->assertArrayHasKey('tag', $schema);
        $this->assertSame('tags', $schema['tag']['type']);
        $this->assertSame('tags', $schema['directory_tag']['type']);
        $this->assertArrayHasKey('base_url', $schema);
        $this->assertArrayHasKey('timezone', $schema);
        $this->assertArrayHasKey('label', $schema['tag']);
    }

    public function test_first_run_creates_directory_discussion(): void
    {
        $this->actions->discussionsBySlug['5-news'] = [
            ['id' => 2, 'title' => 'Beta'],
            ['id' => 1, 'title' => 'alpha'],
            ['id' => 3, 'title' => '中文'],
        ];

        $this->task->execute($this->context(), $this->actor);

        $this->assertCount(1, $this->actions->started);

        $created = $this->actions->started[0];
        $this->assertSame('公告 · 目录', $created['title']);
        $this->assertSame([5], $created['tag_ids']);
        $this->assertStringContainsString('收录标签「**公告**」下共 **3** 篇讨论', $created['content']);
        $this->assertStringContainsString('## A · 1 篇', $created['content']);
        $this->assertStringContainsString('- [alpha](https://forum.test/d/1)', $created['content']);
        $this->assertStringContainsString('- [Beta](https://forum.test/d/2)', $created['content']);
        $this->assertStringContainsString('- [中文](https://forum.test/d/3)', $created['content']);
        $this->assertLessThan(strpos($created['content'], 'Beta'), strpos($created['content'], 'alpha'));
        $this->assertMatchesRegularExpression('/\*最后更新：\d{4}-\d{2}-\d{2} \d{2}:\d{2}\*\s*$/', $created['content']);

        $target = $this->targets->find(7, 'directory-bot', 5);
        $this->assertNotNull($target);
        $this->assertSame(1000, $target->discussion_id);
        $this->assertSame(5000, $target->first_post_id);
        $this->assertSame('5-news', $target->tag_slug);
        $this->assertSame(hash('sha256', '5'), $target->tag_signature);
        $this->assertSame(['tags' => 'name,slug'], $this->actions->listTagQueries[0]['fields'] ?? null);
        $this->assertSame(['discussions' => 'title'], $this->actions->discussionListQueries[0]['fields'] ?? null);

        $stableBody = (new TocBuilder())->build([
            ['id' => 2, 'title' => 'Beta'],
            ['id' => 1, 'title' => 'alpha'],
            ['id' => 3, 'title' => '中文'],
        ], 'https://forum.test', '公告', true);
        $this->assertSame(hash('sha256', $stableBody), $target->signature);
    }

    public function test_unchanged_content_skips_editing(): void
    {
        $this->actions->discussionsBySlug['5-news'] = [
            ['id' => 1, 'title' => 'Alpha'],
        ];

        $this->task->execute($this->context(), $this->actor);
        $this->task->execute($this->context(), $this->actor);

        $this->assertCount(1, $this->actions->started);
        $this->assertCount(0, $this->actions->edited);
        $this->assertSame(0, $this->actions->discussionLookups, '内容未变化时不应再 GET 讨论或编辑');
    }

    public function test_updates_when_new_discussion_added_and_removes_when_tag_changed_away(): void
    {
        $this->actions->discussionsBySlug['5-news'] = [
            ['id' => 1, 'title' => 'Alpha'],
            ['id' => 2, 'title' => 'Beta'],
        ];

        $this->task->execute($this->context(), $this->actor);

        // 新增讨论：触发更新且包含新条目。
        $this->actions->discussionsBySlug['5-news'][] = ['id' => 4, 'title' => 'Apple'];
        $this->task->execute($this->context(), $this->actor);

        $this->assertCount(1, $this->actions->edited);
        $this->assertStringContainsString('Apple', $this->actions->edited[0]['content']);
        $this->assertStringContainsString('最后更新：', $this->actions->edited[0]['content']);
        $this->assertSame(1000, $this->actions->edited[0]['discussion_id']);
        $this->assertSame(5000, $this->actions->edited[0]['post_id']);
        $this->assertSame(0, $this->actions->discussionLookups, '已知首帖 ID 时应直接编辑帖子');
        $this->assertCount(1, $this->actions->started, '更新内容不应新开讨论');

        // 讨论改标签后不属于该标签：目录中对应条目消失。
        $this->actions->discussionsBySlug['5-news'] = [
            ['id' => 1, 'title' => 'Alpha'],
            ['id' => 4, 'title' => 'Apple'],
        ];
        $this->task->execute($this->context(), $this->actor);

        $this->assertCount(2, $this->actions->edited);
        $this->assertStringNotContainsString('Beta', $this->actions->edited[1]['content']);
        $this->assertStringContainsString('Apple', $this->actions->edited[1]['content']);
        $this->assertCount(1, $this->actions->started);
    }

    public function test_excludes_directory_discussion_itself_from_listing(): void
    {
        $this->actions->discussionsBySlug['5-news'] = [
            ['id' => 1, 'title' => 'Alpha'],
        ];

        $this->task->execute($this->context(), $this->actor);

        // 第二次读取时列表里出现目录讨论自身（同标签发布场景）。
        $this->actions->discussionsBySlug['5-news'][] = ['id' => 1000, 'title' => '公告 · 目录'];
        $this->task->execute($this->context(), $this->actor);

        $this->assertStringNotContainsString('/d/1000', $this->actions->started[0]['content']);
        $this->assertCount(0, $this->actions->edited);
    }

    public function test_falls_back_to_discussion_edit_when_recorded_first_post_is_stale(): void
    {
        $this->actions->discussionsBySlug['5-news'] = [
            ['id' => 1, 'title' => 'Alpha'],
        ];

        $this->task->execute($this->context(), $this->actor);

        $target = $this->targets->find(7, 'directory-bot', 5);
        $this->assertNotNull($target);
        $target->first_post_id = 4999;

        $this->actions->discussionsBySlug['5-news'][] = ['id' => 2, 'title' => 'Beta'];
        $this->task->execute($this->context(), $this->actor);

        $this->assertCount(1, $this->actions->started);
        $this->assertCount(1, $this->actions->edited);
        $this->assertSame(5000, $this->actions->edited[0]['post_id']);
        $this->assertStringContainsString('Beta', $this->actions->edited[0]['content']);
        $this->assertSame(5000, $target->first_post_id);
    }

    public function test_recreates_directory_when_existing_discussion_disappeared(): void
    {
        $this->actions->discussionsBySlug['5-news'] = [
            ['id' => 1, 'title' => 'Alpha'],
        ];

        $this->task->execute($this->context(), $this->actor);
        $this->assertSame(1000, $this->targets->find(7, 'directory-bot', 5)?->discussion_id);

        unset($this->actions->existingDiscussionIds[1000]);

        // 目录讨论被删除时由 Deleted 事件触发，确认消失后才会重建。
        $this->task->execute($this->eventContext(Deleted::class, 1000), $this->actor);

        $this->assertCount(2, $this->actions->started);
        $this->assertSame(1001, $this->targets->find(7, 'directory-bot', 5)?->discussion_id);
        $this->assertSame(5001, $this->targets->find(7, 'directory-bot', 5)?->first_post_id);
    }

    public function test_empty_tag_fails_before_loading_tag_list(): void
    {
        try {
            $this->task->execute($this->context(['tag' => '']), $this->actor);
            $this->fail('空标签配置应直接报错。');
        } catch (\Lcoy\BotPlatform\Action\BotActionFailed $e) {
            $this->assertStringContainsString('tag', $e->getMessage());
        }

        $this->assertSame(0, $this->actions->listTagsCalls);
    }

    public function test_reply_event_short_circuits_without_api_calls(): void
    {
        $this->task->execute([
            'trigger' => 'event',
            'event' => Posted::class,
            'post_number' => 2,
            'bot_user_id' => 7,
            'config' => $this->config(),
        ], $this->actor);

        $this->assertCount(0, $this->actions->started);
        $this->assertCount(0, $this->actions->edited);
        $this->assertSame(0, $this->actions->discussionLookups);
    }

    public function test_resolves_plain_tag_slug_via_tag_list_fallback(): void
    {
        $action = new FakeBotAction();
        $resource = $this->tagResource(9, '9-plain', '综合');
        $action->tags['9'] = $resource;
        $action->tags['9-plain'] = $resource;

        $task = new DirectoryTask(
            $action,
            new FakeUrlGenerator('https://forum.test'),
            new DirectorySyncer(
                $action,
                new ArrayTargetRepository(),
                new TocBuilder(),
                new NullLogger(),
            ),
        );

        $action->discussionsBySlug['9-plain'] = [
            ['id' => 1, 'title' => 'Alpha'],
        ];

        $task->execute($this->context(['tag' => 'plain']), $this->actor);

        $this->assertSame(1, $action->listTagsCalls);
        $this->assertCount(1, $action->started);
        $this->assertSame([9], $action->started[0]['tag_ids']);
    }

    public function test_custom_title_and_directory_tag_are_supported(): void
    {
        $this->actions->tags['meta'] = $this->tagResource(8, '8-meta', '元数据');
        $this->actions->discussionsBySlug['5-news'] = [
            ['id' => 1, 'title' => 'Alpha'],
        ];

        $this->task->execute($this->context([
            'title' => '新闻目录',
            'directory_tag' => 'meta',
        ]), $this->actor);

        $this->assertCount(1, $this->actions->started);
        $this->assertSame('新闻目录', $this->actions->started[0]['title']);
        $this->assertSame([5, 8], $this->actions->started[0]['tag_ids']);
    }

    public function test_syncs_directory_tags_when_configuration_changes(): void
    {
        $this->actions->tags['meta'] = $this->tagResource(8, '8-meta', '元数据');
        $this->actions->discussionsBySlug['5-news'] = [
            ['id' => 1, 'title' => 'Alpha'],
        ];

        $this->task->execute($this->context(), $this->actor);
        $this->assertSame(hash('sha256', '5'), $this->targets->find(7, 'directory-bot', 5)?->tag_signature);

        // 配置未变化：不额外读取或写入讨论标签。
        $this->task->execute($this->context(), $this->actor);
        $this->assertSame(0, $this->actions->discussionTagCalls);
        $this->assertCount(0, $this->actions->tagUpdates);

        // 仅新增附加标签：目录内容未变则只同步标签，不编辑帖子、不新开讨论。
        $this->task->execute($this->context(['directory_tag' => 'meta']), $this->actor);

        $this->assertCount(1, $this->actions->tagUpdates);
        $this->assertSame(1000, $this->actions->tagUpdates[0]['discussion_id']);
        $this->assertSame([5, 8], $this->actions->tagUpdates[0]['tag_ids']);
        $this->assertCount(0, $this->actions->edited);
        $this->assertCount(1, $this->actions->started);
        $this->assertSame(hash('sha256', '5,8'), $this->targets->find(7, 'directory-bot', 5)?->tag_signature);

        // 标签已对齐后再次执行，不再重复请求讨论标签。
        $tagCalls = $this->actions->discussionTagCalls;
        $this->task->execute($this->context(['directory_tag' => 'meta']), $this->actor);
        $this->assertSame($tagCalls, $this->actions->discussionTagCalls);
        $this->assertCount(1, $this->actions->tagUpdates);
    }

    public function test_hidden_directory_discussion_is_not_recreated(): void
    {
        $this->actions->discussionsBySlug['5-news'] = [
            ['id' => 1, 'title' => 'Alpha'],
        ];
        $this->task->execute($this->context(), $this->actor);
        $this->assertCount(1, $this->actions->started);

        // 模拟目录讨论被隐藏后机器人不可见。
        $this->actions->existingDiscussionIds[1000] = false;
        $listCalls = $this->actions->discussionListCalls;

        $this->task->execute($this->eventContext(Hidden::class, 1000), $this->actor);

        $this->assertCount(1, $this->actions->started, '被隐藏的目录讨论不应被重建为重复目录');
        $this->assertSame($listCalls, $this->actions->discussionListCalls);
    }

    public function test_legacy_target_without_tag_signature_avoids_unnecessary_tag_patch(): void
    {
        $this->actions->discussionsBySlug['5-news'] = [
            ['id' => 1, 'title' => 'Alpha'],
        ];

        $this->task->execute($this->context(), $this->actor);

        $target = $this->targets->find(7, 'directory-bot', 5);
        $this->assertNotNull($target);
        $target->tag_signature = null;

        $this->task->execute($this->context(), $this->actor);

        $this->assertSame(1, $this->actions->discussionTagCalls);
        $this->assertCount(0, $this->actions->tagUpdates, '实际标签已匹配时不应 PATCH 讨论标签');
        $this->assertSame(hash('sha256', '5'), $target->tag_signature);
    }

    public function test_numeric_config_event_for_unrelated_tag_skips_tag_list(): void
    {
        $this->actions->discussionsBySlug['5-news'] = [
            ['id' => 1, 'title' => 'Alpha'],
        ];

        $config = ['tag' => '5'];
        $this->task->execute($this->context($config), $this->actor);
        $this->assertCount(1, $this->actions->started);

        $this->actions->existingDiscussionIds[99] = true;
        $this->actions->discussionTagsById[99] = [$this->tagResource(9, '9-else', '其他')];
        $listTagCalls = $this->actions->listTagsCalls;
        $listDiscussionCalls = $this->actions->discussionListCalls;

        $this->task->execute($this->eventContext(Posted::class, 99, $config, [
            'target_id' => 99,
            'post_number' => 1,
        ]), $this->actor);

        $this->assertSame($listTagCalls, $this->actions->listTagsCalls, '无关标签事件不应再拉取标签列表');
        $this->assertSame($listDiscussionCalls, $this->actions->discussionListCalls);
        $this->assertCount(1, $this->actions->started);
        $this->assertCount(0, $this->actions->edited);
    }

    public function test_start_discussion_tag_count_failure_adds_hint(): void
    {
        $this->actions->discussionsBySlug['5-news'] = [
            ['id' => 1, 'title' => 'Alpha'],
        ];
        $this->actions->startFailure = new \Lcoy\BotPlatform\Action\BotActionFailed('The tag count secondary must be between 1 and 4.');

        try {
            $this->task->execute($this->context(), $this->actor);
            $this->fail('Expected BotActionFailed to be thrown.');
        } catch (\Lcoy\BotPlatform\Action\BotActionFailed $e) {
            $this->assertStringContainsString('附加标签', $e->getMessage());
            $this->assertStringContainsString('bypassTagCounts', $e->getMessage());
        }
    }

    public function test_multiple_tags_maintain_separate_directory_discussions(): void
    {
        $this->actions->tags['other'] = $this->tagResource(6, '6-other', '转载');
        $this->actions->tags['6'] = $this->actions->tags['other'];
        $this->actions->tags['6-other'] = $this->actions->tags['other'];
        $this->actions->discussionsBySlug['5-news'] = [
            ['id' => 1, 'title' => 'Alpha'],
        ];
        $this->actions->discussionsBySlug['6-other'] = [
            ['id' => 2, 'title' => 'Beta'],
        ];

        $config = ['tag' => 'news,other'];
        $this->task->execute($this->context($config), $this->actor);

        $this->assertCount(2, $this->actions->started);
        $this->assertSame('公告 · 目录', $this->actions->started[0]['title']);
        $this->assertSame([5], $this->actions->started[0]['tag_ids']);
        $this->assertStringContainsString('- [Alpha](https://forum.test/d/1)', $this->actions->started[0]['content']);
        $this->assertStringNotContainsString('/d/2', $this->actions->started[0]['content']);
        $this->assertSame('转载 · 目录', $this->actions->started[1]['title']);
        $this->assertSame([6], $this->actions->started[1]['tag_ids']);
        $this->assertStringContainsString('- [Beta](https://forum.test/d/2)', $this->actions->started[1]['content']);
        $this->assertStringNotContainsString('/d/1', $this->actions->started[1]['content']);

        $newsTarget = $this->targets->find(7, 'directory-bot', 5);
        $otherTarget = $this->targets->find(7, 'directory-bot', 6);
        $this->assertSame(1000, $newsTarget?->discussion_id);
        $this->assertSame(1001, $otherTarget?->discussion_id);

        // 目录讨论出现在各自标签列表里时，既不互相收录也不重复创建/编辑。
        $this->actions->discussionsBySlug['5-news'][] = ['id' => 1000, 'title' => '公告 · 目录'];
        $this->actions->discussionsBySlug['6-other'][] = ['id' => 1001, 'title' => '转载 · 目录'];
        $this->task->execute($this->context($config), $this->actor);
        $this->assertCount(2, $this->actions->started);
        $this->assertCount(0, $this->actions->edited);

        // 只新增一个标签的条目：仅编辑该标签的目录讨论，不新开帖子。
        $this->actions->discussionsBySlug['5-news'][] = ['id' => 3, 'title' => 'Apple'];
        $this->task->execute($this->context($config), $this->actor);
        $this->assertCount(2, $this->actions->started);
        $this->assertCount(1, $this->actions->edited);
        $this->assertSame(1000, $this->actions->edited[0]['discussion_id']);
        $this->assertStringContainsString('Apple', $this->actions->edited[0]['content']);

        $newsBody = $this->targets->find(7, 'directory-bot', 5)?->signature;
        $otherBody = $this->targets->find(7, 'directory-bot', 6)?->signature;
        $this->assertNotSame($newsBody, $otherBody);
    }

    public function test_event_rebuilds_only_affected_tag(): void
    {
        $this->actions->tags['other'] = $this->tagResource(6, '6-other', '转载');
        $this->actions->tags['6'] = $this->actions->tags['other'];
        $this->actions->tags['6-other'] = $this->actions->tags['other'];
        $this->actions->discussionsBySlug['5-news'] = [
            ['id' => 1, 'title' => 'Alpha'],
        ];
        $this->actions->discussionsBySlug['6-other'] = [
            ['id' => 2, 'title' => 'Beta'],
        ];

        $config = ['tag' => 'news,other'];
        $this->task->execute($this->context($config), $this->actor);
        $this->assertCount(2, $this->actions->started);

        $this->actions->discussionsBySlug['5-news'][] = ['id' => 3, 'title' => 'Apple'];
        $this->actions->existingDiscussionIds[3] = true;
        $this->actions->discussionTagsById[3] = [$this->actions->tags['news']];
        $listCallsBefore = $this->actions->discussionListCalls;

        $this->task->execute($this->eventContext(Posted::class, 3, ['tag' => 'news,other'], [
            'target_id' => 3,
            'post_number' => 1,
        ]), $this->actor);

        $this->assertSame($listCallsBefore + 1, $this->actions->discussionListCalls, '事件只应读取受影响标签的讨论列表');
        $this->assertCount(1, $this->actions->edited);
        $this->assertSame(1000, $this->actions->edited[0]['discussion_id']);
        $this->assertCount(2, $this->actions->started);
    }

    public function test_event_for_unrelated_tag_skips_rebuild(): void
    {
        $this->actions->tags['other'] = $this->tagResource(6, '6-other', '转载');
        $this->actions->tags['6'] = $this->actions->tags['other'];
        $this->actions->tags['6-other'] = $this->actions->tags['other'];
        $this->actions->discussionsBySlug['5-news'] = [
            ['id' => 1, 'title' => 'Alpha'],
        ];
        $this->actions->discussionsBySlug['6-other'] = [
            ['id' => 2, 'title' => 'Beta'],
        ];

        $config = ['tag' => 'news,other'];
        $this->task->execute($this->context($config), $this->actor);
        $this->assertCount(2, $this->actions->started);

        $this->actions->existingDiscussionIds[99] = true;
        $this->actions->discussionTagsById[99] = [$this->tagResource(9, '9-else', '其他')];
        $listCallsBefore = $this->actions->discussionListCalls;

        $this->task->execute($this->eventContext(Posted::class, 99, ['tag' => 'news,other'], [
            'target_id' => 99,
            'post_number' => 1,
        ]), $this->actor);

        $this->assertSame($listCallsBefore, $this->actions->discussionListCalls);
        $this->assertCount(0, $this->actions->edited);
        $this->assertCount(2, $this->actions->started);
    }

    public function test_base_url_and_timezone_control_output(): void
    {
        $this->actions->discussionsBySlug['5-news'] = [
            ['id' => 1, 'title' => 'Alpha'],
        ];

        $before = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Shanghai')))->format('Y-m-d H:i');

        $this->task->execute($this->context([
            'base_url' => 'https://ly.863454.xyz/',
            'timezone' => 'Asia/Shanghai',
        ]), $this->actor);

        $after = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Shanghai')))->format('Y-m-d H:i');

        $content = $this->actions->started[0]['content'];
        $this->assertStringContainsString('- [Alpha](https://ly.863454.xyz/d/1)', $content);
        $this->assertMatchesRegularExpression('/\*最后更新：([0-9:-]+ [0-9:]+)\*\s*$/', $content);
        preg_match('/\*最后更新：([^*]+)\*/', $content, $matches);
        $this->assertContains($matches[1], [$before, $after]);
    }

    public function test_validate_context_rejects_missing_or_invalid_config(): void
    {
        $this->assertNotNull($this->task->validateContext(['config' => []]));
        $this->assertNotNull($this->task->validateContext(['config' => ['tag' => '  ']]));
        $this->assertNotNull($this->task->validateContext(['config' => ['tag' => ['x']]]));
        $this->assertNotNull($this->task->validateContext(['config' => ['tag' => 'news', 'title' => 123]]));
        $this->assertNotNull($this->task->validateContext(['config' => ['tag' => 'news', 'base_url' => 123]]));
        $this->assertNotNull($this->task->validateContext(['config' => ['tag' => 'news', 'timezone' => []]]));
        $this->assertNotNull($this->task->validateContext(['config' => ['tag' => 'news', 'group_by_initial' => 'maybe']]));

        $this->assertNull($this->task->validateContext(['config' => ['tag' => 'news']]));
        $this->assertNull($this->task->validateContext(['config' => [
            'tag' => '5,6',
            'title' => '目录',
            'directory_tag' => 'meta',
            'group_by_initial' => false,
            'base_url' => 'https://ly.863454.xyz',
            'timezone' => 'Asia/Shanghai',
        ]]));
    }

    public function test_event_dedupe_keys_vary_by_state_and_bot(): void
    {
        $base = [
            'trigger' => 'event',
            'event' => Renamed::class,
            'bot_user_id' => 7,
            'target_id' => 1,
            'discussion_id' => 1,
            'old_title' => 'Old',
        ];

        $keyA = $this->task->dedupeKey($base);
        $keyB = $this->task->dedupeKey(['old_title' => 'Another'] + $base);
        $keyOtherBot = $this->task->dedupeKey(['bot_user_id' => 8] + $base);

        $this->assertStringStartsWith('directory-bot|7|', $keyA);
        $this->assertNotSame($keyA, $keyB);
        $this->assertNotSame($keyA, $keyOtherBot);
        $this->assertStringStartsWith('directory-bot|7|', $this->task->dedupeKey([
            'trigger' => 'cron',
            'bot_user_id' => 7,
            'event' => 'cron',
            'target_id' => 0,
        ]));

        $reply = [
            'trigger' => 'event',
            'event' => Posted::class,
            'post_number' => 2,
            'bot_user_id' => 7,
        ];
        $this->assertSame('directory-bot|7|reply', $this->task->dedupeKey($reply));
        $this->assertSame(
            'directory-bot|7|reply',
            $this->task->dedupeKey(['post_number' => 99, 'discussion_id' => 123] + $reply),
        );
    }

    public function test_build_context_extracts_scalar_fields_from_events(): void
    {
        $post = new CommentPost();
        $post->id = 11;
        $post->discussion_id = 22;
        $post->number = 1;

        $posted = $this->task->buildContext(new Posted($post));
        $this->assertSame(11, $posted['target_id']);
        $this->assertSame(22, $posted['discussion_id']);
        $this->assertSame(1, $posted['post_number']);

        $discussion = new Discussion();
        $discussion->setRawAttributes(['id' => 22, 'title' => 'New title', 'slug' => 'slug']);

        $started = $this->task->buildContext(new Started($discussion));
        $this->assertSame(22, $started['target_id']);

        $renamed = $this->task->buildContext(new Renamed($discussion, 'Old title'));
        $this->assertSame('Old title', $renamed['old_title']);

        $hidden = $this->task->buildContext(new Hidden($discussion));
        $this->assertSame(22, $hidden['target_id']);

        $restored = $this->task->buildContext(new Restored($discussion));
        $this->assertSame(22, $restored['target_id']);

        $deleted = $this->task->buildContext(new Deleted($discussion));
        $this->assertSame(22, $deleted['target_id']);

        $tagA = new Tag();
        $tagA->id = 3;
        $tagB = new Tag();
        $tagB->id = 4;

        $tagged = $this->task->buildContext(new DiscussionWasTagged($discussion, new User(), [$tagA, $tagB]));
        $this->assertSame(22, $tagged['target_id']);
        $this->assertSame([3, 4], $tagged['old_tag_ids']);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function context(array $overrides = []): array
    {
        return [
            'trigger' => 'cron',
            'bot_user_id' => 7,
            'config' => $this->config($overrides),
        ];
    }

    /**
     * @param array<string, mixed> $configOverrides
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function eventContext(
        string $event,
        int $discussionId,
        array $configOverrides = [],
        array $extra = [],
    ): array {
        return array_merge([
            'trigger' => 'event',
            'event' => $event,
            'discussion_id' => $discussionId,
            'bot_user_id' => 7,
            'config' => $this->config($configOverrides),
        ], $extra);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function config(array $overrides = []): array
    {
        return array_merge([
            'tag' => 'news',
            'title' => '{tag} · 目录',
            'directory_tag' => '',
            'group_by_initial' => true,
        ], $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    private function tagResource(int $id, string $slug, string $name): array
    {
        return [
            'type' => 'tags',
            'id' => (string) $id,
            'attributes' => [
                'slug' => $slug,
                'name' => $name,
            ],
        ];
    }
}
