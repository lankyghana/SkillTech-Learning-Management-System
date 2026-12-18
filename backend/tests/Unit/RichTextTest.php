<?php

namespace Tests\Unit;

use App\Support\RichText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What a course description may contain once it has been saved. */
class RichTextTest extends TestCase
{
    public function test_the_formats_the_editor_offers_are_kept(): void
    {
        $html = '<h2>Overview</h2><h3>Who it is for</h3><p>Learn <strong>fast</strong> and <em>well</em>.<br>Second line</p>'
            . '<ul><li>One</li><li>Two</li></ul><ol><li>First</li><li>Second</li></ol>';

        $this->assertSame($html, RichText::sanitize($html));
    }

    #[DataProvider('attacks')]
    public function test_script_and_other_active_content_is_removed(string $input, string $expected): void
    {
        $this->assertSame($expected, RichText::sanitize($input));
    }

    public static function attacks(): array
    {
        return [
            'script block and its code' => ['<p>Hi</p><script>alert(1)</script>', '<p>Hi</p>'],
            'script in upper case' => ['<SCRIPT SRC=//evil.test/x.js></SCRIPT><p>a</p>', '<p>a</p>'],
            'event handler on an image' => ['<img src=x onerror=alert(1)><p>a</p>', '<p>a</p>'],
            'event handler on an allowed tag' => ['<p onclick="steal()" style="x:y">a</p>', '<p>a</p>'],
            'javascript link keeps only the words' => ['<p><a href="javascript:alert(1)">Click</a></p>', '<p>Click</p>'],
            'iframe' => ['<iframe src="https://evil.test"></iframe><p>a</p>', '<p>a</p>'],
            'svg with onload' => ['<svg onload=alert(1)><circle/></svg><p>a</p>', '<p>a</p>'],
            'style block' => ['<style>body{display:none}</style><p>a</p>', '<p>a</p>'],
            'comment' => ['<p>a</p><!-- <script>alert(1)</script> -->', '<p>a</p>'],
            'broken tag cannot reopen markup' => ['<p>a</p><scr<script>ipt>alert(1)</scr</script>ipt>', '<p>a</p>ipt&gt;alert(1)ipt&gt;'],
            'text that looks like markup is escaped' => ['<p>1 &lt; 2 &amp; 3 &gt; 2</p>', '<p>1 &lt; 2 &amp; 3 &gt; 2</p>'],
            'escaped script stays text' => ['<p>&lt;script&gt;alert(1)&lt;/script&gt;</p>', '<p>&lt;script&gt;alert(1)&lt;/script&gt;</p>'],
        ];
    }

    public function test_other_tags_become_the_nearest_allowed_one_or_lose_their_wrapper(): void
    {
        $this->assertSame('<h2>T</h2><strong>b</strong><em>i</em>', RichText::sanitize('<h1>T</h1><b>b</b><i>i</i>'));
        $this->assertSame('<h3>Small</h3>', RichText::sanitize('<h5 class="x">Small</h5>'));
        $this->assertSame('<p>one</p>two', RichText::sanitize('<div>one</div><span style="color:red">two</span>'));
    }

    public function test_plain_text_is_left_exactly_as_written(): void
    {
        $this->assertSame("Line one\n\nLine two & more", RichText::sanitize("Line one\n\nLine two & more"));
        $this->assertSame('Costs < 5 and > 2', RichText::sanitize('Costs < 5 and > 2'));
        $this->assertNull(RichText::sanitize(null));
    }

    public function test_deeply_nested_markup_is_flattened_not_followed(): void
    {
        $deep = str_repeat('<ul><li>', 60) . 'bottom' . str_repeat('</li></ul>', 60);
        $out = RichText::sanitize($deep);

        $this->assertStringContainsString('bottom', $out);
        $this->assertLessThanOrEqual(13, substr_count($out, '<ul>'));
    }

    public function test_non_ascii_text_survives(): void
    {
        $this->assertSame('<p>Café — ñ 日本</p>', RichText::sanitize('<p>Café — ñ 日本</p>'));
    }

    public function test_an_editor_with_nothing_in_it_is_blank(): void
    {
        $this->assertTrue(RichText::isBlank('<p></p>'));
        $this->assertTrue(RichText::isBlank('<p> </p><ul><li></li></ul>'));
        $this->assertTrue(RichText::isBlank('<script>alert(1)</script>'));
        $this->assertTrue(RichText::isBlank("  \n"));
        $this->assertFalse(RichText::isBlank('<p>Hello</p>'));
        $this->assertFalse(RichText::isBlank('Plain words'));
    }
}
