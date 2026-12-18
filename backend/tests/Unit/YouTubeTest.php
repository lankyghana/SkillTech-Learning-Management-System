<?php

namespace Tests\Unit;

use App\Support\RichText;
use App\Support\YouTube;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Lesson videos are YouTube links in any usual form, and lesson text may carry safe links. */
class YouTubeTest extends TestCase
{
    #[DataProvider('accepted')]
    public function test_every_usual_youtube_link_becomes_the_same_canonical_address(string $input): void
    {
        $this->assertSame('https://www.youtube.com/watch?v=dQw4w9WgXcQ', YouTube::normalize($input));
    }

    public static function accepted(): array
    {
        return [
            'watch page' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ'],
            'watch with other parameters' => ['https://www.youtube.com/watch?feature=share&v=dQw4w9WgXcQ&t=42s'],
            'short link' => ['https://youtu.be/dQw4w9WgXcQ'],
            'short link with time' => ['https://youtu.be/dQw4w9WgXcQ?t=10'],
            'mobile' => ['https://m.youtube.com/watch?v=dQw4w9WgXcQ'],
            'embed' => ['https://www.youtube.com/embed/dQw4w9WgXcQ'],
            'no-cookie embed' => ['https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ'],
            'shorts' => ['https://www.youtube.com/shorts/dQw4w9WgXcQ'],
            'no scheme' => ['youtu.be/dQw4w9WgXcQ'],
            'padded' => ["  https://youtu.be/dQw4w9WgXcQ \n"],
        ];
    }

    #[DataProvider('refused')]
    public function test_anything_else_is_refused(?string $input): void
    {
        $this->assertNull(YouTube::normalize($input));
    }

    public static function refused(): array
    {
        return [
            'empty' => [''],
            'null' => [null],
            'other site' => ['https://vimeo.com/123456789'],
            'lookalike host' => ['https://youtube.com.evil.example/watch?v=dQw4w9WgXcQ'],
            'host in the path' => ['https://evil.example/youtube.com/watch?v=dQw4w9WgXcQ'],
            'javascript' => ['javascript:alert(1)'],
            'no video id' => ['https://www.youtube.com/watch'],
            'channel page' => ['https://www.youtube.com/@someone'],
            'id too short' => ['https://youtu.be/short'],
            'id with markup' => ['https://www.youtube.com/watch?v="><script>x</script>'],
        ];
    }

    public function test_lesson_text_keeps_safe_links_and_writes_them_out_itself(): void
    {
        $html = '<p>Read <a href="https://example.com/guide" onclick="x()" style="color:red">the guide</a> and <a href="/api/course-files/abc/notes.pdf">the notes</a>.</p>';

        $this->assertSame(
            '<p>Read <a href="https://example.com/guide" target="_blank" rel="noopener noreferrer">the guide</a> and <a href="/api/course-files/abc/notes.pdf" target="_blank" rel="noopener noreferrer">the notes</a>.</p>',
            RichText::sanitizeLesson($html)
        );
    }

    #[DataProvider('unsafeLinks')]
    public function test_lesson_text_drops_unsafe_link_addresses_but_keeps_the_words(string $href): void
    {
        $this->assertSame('<p>click</p>', RichText::sanitizeLesson('<p><a href="' . $href . '">click</a></p>'));
    }

    public static function unsafeLinks(): array
    {
        return [
            'javascript' => ['javascript:alert(1)'],
            'javascript with tab' => ["java\tscript:alert(1)"],
            'data' => ['data:text/html,<script>x</script>'],
            'protocol relative' => ['//evil.example/x'],
            'empty' => [''],
            'relative without slash' => ['evil.example/x'],
        ];
    }

    public function test_a_description_still_has_no_links(): void
    {
        $this->assertSame('<p>the guide</p>', RichText::sanitize('<p><a href="https://example.com">the guide</a></p>'));
    }
}
