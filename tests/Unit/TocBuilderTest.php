<?php

declare(strict_types=1);

namespace Lcoy\DirectoryBot\Tests\Unit;

use Lcoy\DirectoryBot\Toc\TocBuilder;
use PHPUnit\Framework\TestCase;

final class TocBuilderTest extends TestCase
{
    private TocBuilder $builder;

    protected function setUp(): void
    {
        $this->builder = new TocBuilder();
    }

    public function test_sorts_and_groups_latin_titles_by_initial(): void
    {
        $markdown = $this->builder->build([
            ['id' => 3, 'title' => 'beta'],
            ['id' => 1, 'title' => 'Alpha'],
            ['id' => 2, 'title' => 'Zebra'],
        ], 'https://forum.test/', '公告');

        $this->assertStringContainsString('共 **3** 篇讨论', $markdown);
        $this->assertStringContainsString("## A · 1 篇\n\n- [Alpha](https://forum.test/d/1)", $markdown);
        $this->assertStringContainsString("## B · 1 篇\n\n- [beta](https://forum.test/d/3)", $markdown);
        $this->assertStringContainsString("## Z · 1 篇\n\n- [Zebra](https://forum.test/d/2)", $markdown);

        $this->assertLessThan(strpos($markdown, '## B'), strpos($markdown, '## A'));
        $this->assertLessThan(strpos($markdown, '## Z'), strpos($markdown, '## B'));
    }

    public function test_chinese_titles_use_pinyin_initials(): void
    {
        $this->assertSame('P', $this->builder->initialOf('苹果'));
        $this->assertSame('X', $this->builder->initialOf('香蕉'));
        $this->assertSame('Z', $this->builder->initialOf('中文测试'));

        $markdown = $this->builder->build([
            ['id' => 1, 'title' => '中文测试'],
            ['id' => 2, 'title' => '苹果'],
            ['id' => 3, 'title' => '香蕉'],
        ], 'https://forum.test', '综合');

        $this->assertStringContainsString("## P · 1 篇\n\n- [苹果](https://forum.test/d/2)", $markdown);
        $this->assertStringContainsString("## X · 1 篇\n\n- [香蕉](https://forum.test/d/3)", $markdown);
        $this->assertStringContainsString("## Z · 1 篇\n\n- [中文测试](https://forum.test/d/1)", $markdown);
        $this->assertLessThan(strpos($markdown, '## X'), strpos($markdown, '## P'));
        $this->assertLessThan(strpos($markdown, '## Z'), strpos($markdown, '## X'));
    }

    public function test_numbers_and_symbols_are_grouped_last_under_hash(): void
    {
        $markdown = $this->builder->build([
            ['id' => 1, 'title' => '2026 计划'],
            ['id' => 2, 'title' => 'Alpha'],
            ['id' => 3, 'title' => '☆ 星标'],
        ], 'https://forum.test', '公告');

        $this->assertStringContainsString("## # · 1 篇\n\n- [2026 计划](https://forum.test/d/1)", $markdown);
        $this->assertStringContainsString("## A · 1 篇\n\n- [Alpha](https://forum.test/d/2)", $markdown);
        $this->assertGreaterThan(strpos($markdown, '## A'), strpos($markdown, '## #'));
    }

    public function test_escapes_markdown_characters_in_titles(): void
    {
        $markdown = $this->builder->build([
            ['id' => 9, 'title' => 'A [b] *c* _d_ `e`'],
        ], 'https://forum.test', '公告');

        $this->assertStringContainsString(
            '[A \[b\] \*c\* \_d\_ \`e\`](https://forum.test/d/9)',
            $markdown,
        );
    }

    public function test_same_entries_in_any_order_produce_identical_markdown(): void
    {
        $entries = [
            ['id' => 4, 'title' => 'Delta'],
            ['id' => 1, 'title' => 'Alpha'],
            ['id' => 3, 'title' => '中文'],
            ['id' => 2, 'title' => 'Beta'],
        ];

        $first = $this->builder->build($entries, 'https://forum.test', '公告');
        $second = $this->builder->build(array_reverse($entries), 'https://forum.test', '公告');

        $this->assertSame($first, $second);
        $this->assertSame(hash('sha256', $first), hash('sha256', $second));
    }

    public function test_flat_mode_has_no_group_headings(): void
    {
        $markdown = $this->builder->build([
            ['id' => 2, 'title' => 'Beta'],
            ['id' => 1, 'title' => 'Alpha'],
        ], 'https://forum.test', '公告', false);

        $this->assertStringNotContainsString('## ', $markdown);
        $this->assertLessThan(strpos($markdown, 'Beta'), strpos($markdown, 'Alpha'));
    }

    public function test_empty_entries_render_placeholder(): void
    {
        $markdown = $this->builder->build([], 'https://forum.test', '公告');

        $this->assertStringContainsString('共 **0** 篇讨论', $markdown);
        $this->assertStringContainsString('当前标签下暂无讨论。', $markdown);
    }

    public function test_updated_at_footer_is_optional_and_keeps_body_stable(): void
    {
        $entries = [
            ['id' => 1, 'title' => 'Alpha'],
        ];

        $without = $this->builder->build($entries, 'https://forum.test', '公告');
        $with = $this->builder->build($entries, 'https://forum.test', '公告', true, '2026-12-25 16:30');

        $this->assertStringNotContainsString('最后更新', $without);
        $this->assertStringEndsWith("*最后更新：2026-12-25 16:30*\n", $with);
        $this->assertSame($without."\n---\n\n*最后更新：2026-12-25 16:30*\n", $with);
    }

    public function test_deduplicates_by_id_and_skips_invalid_entries(): void
    {
        $markdown = $this->builder->build([
            ['id' => 1, 'title' => 'Alpha'],
            ['id' => 1, 'title' => 'Alpha Duplicate'],
            ['id' => 0, 'title' => 'Invalid'],
            ['id' => 2, 'title' => '   '],
        ], 'https://forum.test', '公告');

        $this->assertStringContainsString('共 **1** 篇讨论', $markdown);
        $this->assertStringNotContainsString('Duplicate', $markdown);
        $this->assertStringNotContainsString('Invalid', $markdown);
    }

    public function test_leading_punctuation_is_ignored_when_picking_initial(): void
    {
        $this->assertSame('H', $this->builder->initialOf('# Hello'));
        $this->assertSame('C', $this->builder->initialOf('（测试）'));
    }

    public function test_build_toc_returns_body_signature_and_content_in_one_pass(): void
    {
        $entries = [
            ['id' => 2, 'title' => 'Beta'],
            ['id' => 1, 'title' => '（测试）'],
        ];

        $body = $this->builder->build($entries, 'https://forum.test', '公告');
        $toc = $this->builder->buildToc($entries, 'https://forum.test', '公告', true, '2026-12-25 16:30');

        $this->assertSame(hash('sha256', $body), $toc['signature']);
        $this->assertSame(
            $body."\n---\n\n*最后更新：2026-12-25 16:30*\n",
            $toc['content'],
        );
    }
}
