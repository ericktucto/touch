<?php

namespace Touch\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Touch\Http\AcceptHeader;

class AcceptHeaderTest extends TestCase
{
    public static function headers(): array
    {
        $chrome = 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8,'
            . 'application/signed-exchange;v=b3;q=0.7';
        return [
            'Firefox' => ['text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8', true],
            'Chrome' => [$chrome, true],
            'html' => ['text/html', true],
            'uppercase' => ['TEXT/HTML', true],
            'xhtml' => ['application/xhtml+xml', true],
            'spaces around q' => ['text/html ; Q = 0.9 , application/json;q=0.8', true],
            'html over json' => ['application/json;q=0.5, text/html', true],
            'application range beats the wildcard' => ['text/html;q=0.5, */*, application/*;q=0.1', true],
            'exact json ranges beat the wildcard' => [
                'text/html;q=0.1, application/json;q=0, application/problem+json;q=0, */*',
                true,
            ],
            'empty' => ['', false],
            'any' => ['*/*', false],
            'json' => ['application/json', false],
            'tie' => ['text/html, application/json', false],
            'json over html' => ['text/html;q=0.5, application/json;q=0.9', false],
            'problem+json over html' => ['text/html;q=0.5, application/problem+json', false],
            'html refused' => ['text/html;q=0', false],
            'text wildcard' => ['text/*', false],
            'q is not a number' => ['text/html;q=abc', false],
            'q above 1' => ['text/html;q=2', false],
            'negative q' => ['text/html;q=-1', false],
            'q without value' => ['text/html;q', false],
            'application wildcard' => ['application/*, text/html;q=0.9', false],
            'garbage' => [',;=,;q=', false],
        ];
    }

    #[Test]
    #[DataProvider('headers')]
    public function prefers_html(string $accept, bool $expected): void
    {
        $this->assertSame($expected, AcceptHeader::prefersHtml($accept));
    }
}
