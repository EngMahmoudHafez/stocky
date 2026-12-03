<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\SafeHtml;
use Tests\TestCase;

/** Store pages keep what the Quill editor produces, and nothing that runs. */
class SafeHtmlTest extends TestCase
{
    private const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    public function test_quill_formatting_survives(): void
    {
        $html = SafeHtml::clean(
            '<h2 class="ql-align-right">سياسة الاستبدال</h2>'
            .'<p class="ql-align-center">خلال <strong>14</strong> <s>يوم</s> <span style="color: rgb(230, 0, 0);">فقط</span></p>'
            .'<ol><li data-list="bullet"><span class="ql-ui" contenteditable="false"></span>بالفاتورة</li></ol>'
            .'<p><img src="'.self::PNG.'"></p><p><a href="https://example.com" target="_blank">رابط</a></p>'
        );

        $this->assertStringContainsString('<h2 class="ql-align-right">سياسة الاستبدال</h2>', $html);
        $this->assertStringContainsString('class="ql-align-center"', $html);
        $this->assertStringContainsString('<s>يوم</s>', $html);
        $this->assertStringContainsString('color:rgb(230,0,0)', $html);
        $this->assertStringContainsString('<li data-list="bullet">', $html);
        $this->assertStringContainsString('src="'.self::PNG.'"', $html);
        $this->assertStringContainsString('href="https://example.com"', $html);
    }

    public function test_anything_that_runs_is_removed(): void
    {
        $html = SafeHtml::clean(
            '<p onclick="x()" class="evil">a</p><script>alert(1)</script>'
            .'<img src="x.png" onerror="alert(1)"><a href="javascript:alert(1)">b</a>'
            .'<img src="data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==">'
            .'<iframe src="https://evil.example"></iframe><style>body{display:none}</style>'
        );

        foreach (['onclick', 'evil', '<script', 'onerror', 'javascript:', 'data:text/html', '<iframe', '<style'] as $bad) {
            $this->assertStringNotContainsString($bad, $html, $bad);
        }
    }
}
