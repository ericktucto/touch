<?php

namespace Touch\Tests\Plugin\Clockwork;

use Clockwork\Request\Request;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Touch\Http\Response;
use Touch\Plugin\Clockwork\SessionDataSource;
use Touch\Plugin\Session\SessionReport;

/**
 * What the built-in server cannot show, as each of its requests is a new application. The rest is covered end to end by
 * Touch\Tests\Plugin\Session\ClockworkSessionTest.
 */
class SessionDataSourceTest extends TestCase
{
    private function loginReport(): SessionReport
    {
        return new SessionReport(opened: true, changed: true, id: 'abc', after: ['user_id' => 7]);
    }

    /** @return array<array-key, mixed> */
    private function resolve(SessionDataSource $source, Request $request): array
    {
        $source->resolve($request);
        return $request->userData('session')->toArray();
    }

    private function assertNotOpened(SessionDataSource $source, Request $request): void
    {
        $tab = $this->resolve($source, $request);

        $this->assertSame([], $request->sessionData);
        $this->assertCount(2, $tab, 'Only the State table and the metadata');
        $this->assertSame(['Name' => 'Opened', 'Value' => 'no'], $tab[0][0]);
    }

    #[Test]
    public function without_a_report_the_session_was_not_opened(): void
    {
        $request = new Request();
        // What PhpDataSource read from $_SESSION.
        $request->sessionData = ['user_id' => 1];

        $this->assertNotOpened(new SessionDataSource(), $request);
    }

    #[Test]
    public function a_report_is_shown_only_once_and_the_tab_does_not_accumulate(): void
    {
        $source = new SessionDataSource();
        $request = new Request();
        $source->record($this->loginReport());

        $tab = $this->resolve($source, $request);
        $this->assertSame(['user_id' => 7], $request->sessionData);
        $this->assertCount(3, $tab, 'State, Changes and the metadata');

        $this->assertNotOpened($source, $request);
    }

    #[Test]
    public function the_report_of_a_request_that_was_not_resolved_is_forgotten_by_the_next(): void
    {
        $source = new SessionDataSource();
        $source->record($this->loginReport());

        $source->process(new ServerRequest('GET', '/'), new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return Response::json([]);
            }
        });

        $this->assertNotOpened($source, new Request());
    }

    #[Test]
    public function a_session_that_could_not_be_opened_is_not_shown_as_unused(): void
    {
        $source = new SessionDataSource();
        $source->record(new SessionReport(failed: true));

        $tab = $this->resolve($source, new Request());

        unset($tab[0]['__meta']);
        $this->assertSame([['Name' => 'Opened', 'Value' => 'no: opening failed']], array_values($tab[0]));
    }
}
