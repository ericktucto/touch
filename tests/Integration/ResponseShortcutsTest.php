<?php

namespace Touch\Tests\Integration;

use GuzzleHttp\Psr7\Response as GuzzleResponse;
use GuzzleHttp\Psr7\ServerRequest;
use GuzzleHttp\Psr7\Utils;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Touch\Application;
use Touch\Http\Response;

/**
 * Response::created(), noContent() and download(). How they reach the client is in ResponseEmitterTest.
 */
class ResponseShortcutsTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/touch-download-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (array_diff(scandir($this->directory) ?: [], ['.', '..']) as $file) {
            unlink("{$this->directory}/{$file}");
        }
        rmdir($this->directory);
    }

    private function file(string $name, string $content = 'content'): string
    {
        file_put_contents("{$this->directory}/{$name}", $content);

        return "{$this->directory}/{$name}";
    }

    #[Test]
    public function created_has_the_location_and_the_data_as_json(): void
    {
        $response = Response::created(['id' => 5], '/users/5');

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('/users/5', $response->getHeaderLine('Location'));
        $this->assertSame('application/json; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertSame('{"id":5}', (string) $response->getBody());
    }

    #[Test]
    public function created_without_data_has_no_body(): void
    {
        $response = Response::created(null, '/users/5');

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('/users/5', $response->getHeaderLine('Location'));
        $this->assertFalse($response->hasHeader('Content-Type'));
        $this->assertSame('', (string) $response->getBody());
    }

    #[Test]
    public function created_refuses_a_location_with_a_line_break(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Response::created([], "/users/5\r\nX-Injected: 1");
    }

    #[Test]
    public function no_content_is_a_204_without_body_or_content_type(): void
    {
        $response = Response::noContent();

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame([], $response->getHeaders());
        $this->assertSame('', (string) $response->getBody());
    }

    #[Test]
    public function a_route_does_not_give_a_content_type_to_the_responses_without_a_body(): void
    {
        $app = Application::create($this->quietKernel(__DIR__ . '/Fixtures/config.prod.yml'));
        $app->route()->delete('/users/5', fn() => Response::noContent());
        $app->route()->post('/users', fn() => Response::created(null, '/users/5'));
        $app->route()->get('/plain', fn() => new GuzzleResponse(200, [], '{}'));

        $deleted = $app->handle(new ServerRequest('DELETE', '/users/5'));
        $created = $app->handle(new ServerRequest('POST', '/users'));
        $plain = $app->handle(new ServerRequest('GET', '/plain'));

        $this->assertSame(204, $deleted->getStatusCode());
        $this->assertFalse($deleted->hasHeader('Content-Type'));
        $this->assertSame(201, $created->getStatusCode());
        $this->assertFalse($created->hasHeader('Content-Type'));
        $this->assertSame('application/json', $plain->getHeaderLine('Content-Type'));
    }

    #[Test]
    public function download_of_a_path_is_an_attachment_with_its_name_and_length(): void
    {
        $response = Response::download($this->file('report.csv', 'a,b'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/octet-stream', $response->getHeaderLine('Content-Type'));
        $this->assertSame('attachment; filename="report.csv"', $response->getHeaderLine('Content-Disposition'));
        $this->assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        $this->assertSame('3', $response->getHeaderLine('Content-Length'));
        $this->assertSame('a,b', (string) $response->getBody());
    }

    #[Test]
    public function download_takes_a_name_and_a_content_type(): void
    {
        $response = Response::download($this->file('x'), 'users.csv', 'text/csv');

        $this->assertSame('text/csv', $response->getHeaderLine('Content-Type'));
        $this->assertSame('attachment; filename="users.csv"', $response->getHeaderLine('Content-Disposition'));
    }

    #[Test]
    public function the_default_name_keeps_characters_that_are_not_ascii(): void
    {
        $response = Response::download($this->file('ñandú.txt'));

        $this->assertStringContainsString(
            "filename*=UTF-8''%C3%B1and%C3%BA.txt",
            $response->getHeaderLine('Content-Disposition'),
        );
    }

    /** @return array<string, array{string, string}> */
    public static function names(): array
    {
        return [
            'quotes' => ['a "b".txt', 'attachment; filename="a _b_.txt"'],
            'backslash and slash' => ['..\\a/b.txt', 'attachment; filename=".._a_b.txt"'],
            'line breaks' => ["a\r\nX-Injected: 1", 'attachment; filename="a__X-Injected: 1"'],
            'control characters' => ["a\0\t\x7F", 'attachment; filename="a___"'],
            'utf-8' => [
                'año "1".pdf',
                'attachment; filename="a_o _1_.pdf"; filename*=UTF-8\'\'a%C3%B1o%20%221%22.pdf',
            ],
            'utf-8 with a line break' => ["ñ\n", 'attachment; filename="__"; filename*=UTF-8\'\'%C3%B1_'],
            'a C1 control' => ["a\u{85}b", 'attachment; filename="a_b"'],
            'not utf-8' => ["a\xF1o\n.txt", 'attachment; filename="a_o_.txt"'],
        ];
    }

    #[Test]
    #[DataProvider('names')]
    public function a_name_cannot_break_the_header(string $name, string $disposition): void
    {
        $response = Response::download(Utils::streamFor('x'), $name);

        $this->assertSame($disposition, $response->getHeaderLine('Content-Disposition'));
    }

    #[Test]
    public function download_of_a_stream_sends_it_with_its_length(): void
    {
        $stream = Utils::streamFor('generated');

        $response = Response::download($stream, 'data.txt');

        $this->assertSame($stream, $response->getBody());
        $this->assertSame('9', $response->getHeaderLine('Content-Length'));
    }

    #[Test]
    public function a_stream_of_unknown_size_has_no_length_and_is_not_read(): void
    {
        $reads = 0;
        $stream = new \GuzzleHttp\Psr7\PumpStream(function () use (&$reads): string {
            $reads++;
            return 'x';
        });

        $response = Response::download($stream, 'data.txt');

        $this->assertFalse($response->hasHeader('Content-Length'));
        $this->assertSame(0, $reads);
    }

    /** @return array<string, array{string|null}> */
    public static function missingNames(): array
    {
        return ['none' => [null], 'empty' => ['']];
    }

    #[Test]
    #[DataProvider('missingNames')]
    public function a_stream_needs_a_name(?string $name): void
    {
        $this->expectException(InvalidArgumentException::class);

        Response::download(Utils::streamFor('x'), $name);
    }

    #[Test]
    public function a_file_that_does_not_exist_throws_when_called(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('is not a file that can be read');

        Response::download("{$this->directory}/missing");
    }

    #[Test]
    public function a_directory_is_not_a_download(): void
    {
        $this->expectException(RuntimeException::class);

        Response::download($this->directory, 'x');
    }
}
