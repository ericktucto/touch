<?php

namespace Touch\Tests\Integration;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\Test;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Keeps the public API explicit: every class of `src` says if it is `@api` or `@internal`, and a public class is
 * only extensible if it is on the list below.
 *
 * It reads the source with the tokenizer and loads no class. The core suite has to pass without the packages of the
 * plugins, and a class that extends one of them (`TwigDataSource`, Clockwork's `Middleware`) fails to autoload
 * without it, which is what reflection would trigger.
 */
class PublicApiTest extends TestCase
{
    /**
     * The public API: every class, interface and trait marked `@api`, and nothing else. Adding or removing one is a
     * decision about what stays frozen in the 1.x series, so it has to be made here (and in the README) too.
     */
    private const array API = [
        'Touch\Application',
        'Touch\Core\Contracts\AbstractServiceProvider',
        'Touch\Core\Contracts\CachingProvider',
        'Touch\Core\Contracts\ServiceProvider',
        'Touch\Core\Contracts\TerminableProvider',
        'Touch\Core\Kernel',
        'Touch\Exceptions\ConfigNotFoundException',
        'Touch\Exceptions\InvalidConfigException',
        'Touch\Exceptions\MissingPackageException',
        'Touch\Http\ArgumentResolver',
        'Touch\Http\CacheRateLimitStorage',
        'Touch\Http\CorsMiddleware',
        'Touch\Http\HtmlErrorRenderer',
        'Touch\Http\InputValidator',
        'Touch\Http\RateLimit',
        'Touch\Http\RateLimitResult',
        'Touch\Http\RateLimitStorage',
        'Touch\Http\Request',
        'Touch\Http\Response',
        'Touch\Http\Route',
        'Touch\Http\Router',
        'Touch\Http\TouchStrategy',
        'Touch\Http\ValidationException',
        'Touch\Plugin\Clockwork\ClockworkProvider',
        'Touch\Plugin\Eloquent\EloquentProvider',
        'Touch\Plugin\Monolog\MonologProvider',
        'Touch\Plugin\Session\CsrfMiddleware',
        'Touch\Plugin\Session\CsrfToken',
        'Touch\Plugin\Session\FormMiddleware',
        'Touch\Plugin\Session\PreviousForm',
        'Touch\Plugin\Session\SessionProvider',
        'Touch\Plugin\Twig\EngineTemplate',
        'Touch\Plugin\Twig\TwigProvider',
        'Touch\Plugin\Whoops\WhoopsProvider',
    ];

    /**
     * The concrete classes that are not `final`: the exceptions, which are meant to be extended. Making another class
     * extensible has to be a decision, so it has to be added here too.
     */
    private const array EXTENSIBLE = [
        'Touch\Exceptions\ConfigNotFoundException',
        'Touch\Exceptions\InvalidConfigException',
        'Touch\Exceptions\MissingPackageException',
        'Touch\Http\ValidationException',
    ];

    #[Test]
    public function every_class_interface_and_trait_is_marked_api_or_internal(): void
    {
        $wrong = [];
        foreach (self::sourceDeclarations() as $declaration) {
            if (count($declaration['tags']) !== 1) {
                $found = $declaration['tags'] === [] ? 'none' : '@' . implode(', @', $declaration['tags']);
                $wrong[] = "{$declaration['file']}: {$declaration['name']} has {$found}";
            }
        }

        $this->assertSame(
            [],
            $wrong,
            "The docblock of the class has to have exactly one of @api or @internal:\n" . implode("\n", $wrong),
        );
    }

    #[Test]
    public function the_api_classes_are_the_expected_ones(): void
    {
        $api = [];
        foreach (self::sourceDeclarations() as $declaration) {
            if (in_array('api', $declaration['tags'], true)) {
                $api[] = $declaration['name'];
            }
        }

        $this->assertEqualsCanonicalizing(
            self::API,
            $api,
            'The classes marked @api are public API and cannot break in the 1.x series. If the change is on purpose, '
            . 'update PublicApiTest::API and the table of the README.',
        );
    }

    #[Test]
    public function the_readme_lists_the_api_classes(): void
    {
        $this->assertEqualsCanonicalizing(
            self::API,
            $this->readmeApiClasses(),
            'The table "The @api classes, by namespace" of the README has to list the same classes as '
            . 'PublicApiTest::API.',
        );
    }

    #[Test]
    public function every_concrete_class_is_final_unless_it_is_an_extension_point(): void
    {
        $extensible = [];
        foreach (self::sourceDeclarations() as $declaration) {
            if ($declaration['kind'] === 'class' && !$declaration['abstract'] && !$declaration['final']) {
                $extensible[] = $declaration['name'];
            }
        }

        $this->assertEqualsCanonicalizing(
            self::EXTENSIBLE,
            $extensible,
            'A concrete class that is not final can be extended, and then everything protected in it is frozen if it '
            . 'is @api. Make it final, or add it to PublicApiTest::EXTENSIBLE if that is what you want.',
        );
    }

    #[Test]
    public function the_scan_finds_the_core_and_the_plugins(): void
    {
        $names = array_column(self::sourceDeclarations(), 'name');

        $this->assertContains('Touch\Application', $names);
        $this->assertContains('Touch\Core\Contracts\ServiceProvider', $names);
        $this->assertContains('Touch\Plugin\Twig\TwigProvider', $names);
        $this->assertContains('Touch\Plugin\Clockwork\TwigDataSource', $names);
    }

    #[Test]
    public function the_scan_reads_modifiers_attributes_and_docblocks(): void
    {
        $code = <<<'PHP'
            <?php

            namespace Demo\Sub;

            use Other\Thing;

            /** @api */
            abstract class First {}

            /**
             * Mentions @api in a line, and is @internal.
             *
             * @internal
             */
            #[\Attribute(['x'])]
            final readonly class Second
            {
                /** @api */
                public function make(): object
                {
                    return new class {};
                }

                public function name(): string
                {
                    return self::class . Thing::class;
                }
            }

            class Third {}

            /**
             * @api
             * @internal
             */
            interface Fourth {}

            trait Fifth {}
            PHP;

        $found = [];
        foreach (self::declarations($code, 'demo.php') as $declaration) {
            $found[$declaration['name']] = [
                $declaration['kind'],
                $declaration['final'],
                $declaration['abstract'],
                $declaration['tags'],
            ];
        }

        $this->assertSame([
            'Demo\Sub\First' => ['class', false, true, ['api']],
            'Demo\Sub\Second' => ['class', true, false, ['internal']],
            'Demo\Sub\Third' => ['class', false, false, []],
            'Demo\Sub\Fourth' => ['interface', false, false, ['api', 'internal']],
            'Demo\Sub\Fifth' => ['trait', false, false, []],
        ], $found);
    }

    /**
     * The classes of the table that follows "The `@api` classes, by namespace:" in the README: rows such as
     * "| `Touch\Core` | `Kernel`, `Foo` |".
     *
     * @return list<string>
     */
    private function readmeApiClasses(): array
    {
        $lines = file(dirname(__DIR__, 2) . '/README.md', FILE_IGNORE_NEW_LINES);
        $this->assertIsArray($lines);
        $start = array_search('The `@api` classes, by namespace:', $lines, true);
        $this->assertIsInt($start, 'The README has no "The `@api` classes, by namespace:" line');

        $classes = [];
        $inTable = false;
        foreach (array_slice($lines, $start + 1) as $line) {
            if (!str_starts_with($line, '|')) {
                if ($inTable) {
                    break;
                }
                continue;
            }
            $inTable = true;
            // the header and the separator rows have no namespace between backticks
            if (preg_match('/^\|\s*`([^`]+)`\s*\|(.*)\|\s*$/', $line, $row) !== 1) {
                continue;
            }
            preg_match_all('/`([^`]+)`/', $row[2], $names);
            foreach ($names[1] as $name) {
                $classes[] = $row[1] . '\\' . $name;
            }
        }
        return $classes;
    }

    /**
     * @return list<array{name: string, kind: string, final: bool, abstract: bool, tags: list<string>, file: string}>
     */
    private static function sourceDeclarations(): array
    {
        $src = dirname(__DIR__, 2) . '/src';
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->getExtension() === 'php' && $file->getPathname() !== "{$src}/config.php") {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        $declarations = [];
        foreach ($files as $path) {
            $code = (string) file_get_contents($path);
            array_push($declarations, ...self::declarations($code, 'src' . substr($path, strlen($src))));
        }
        return $declarations;
    }

    /**
     * @return list<array{name: string, kind: string, final: bool, abstract: bool, tags: list<string>, file: string}>
     */
    private static function declarations(string $code, string $file): array
    {
        $tokens = token_get_all($code);
        $namespace = '';
        $declarations = [];
        foreach ($tokens as $at => $token) {
            if (!is_array($token)) {
                continue;
            }
            if ($token[0] === T_NAMESPACE) {
                $namespace = self::namespaceAfter($tokens, $at);
                continue;
            }
            $kind = match ($token[0]) {
                T_CLASS => 'class',
                T_INTERFACE => 'interface',
                T_TRAIT => 'trait',
                T_ENUM => 'enum',
                default => null,
            };
            if ($kind === null) {
                continue;
            }
            // `new class {}` and `Foo::class` are not declarations: a declaration has a name, and no `::` before it
            $name = self::codeAfter($tokens, $at);
            if (!is_array($name) || $name[0] !== T_STRING || self::codeBefore($tokens, $at) === T_DOUBLE_COLON) {
                continue;
            }

            $leading = self::leading($tokens, $at);
            $declarations[] = [
                'name' => ($namespace === '' ? '' : "{$namespace}\\") . $name[1],
                'kind' => $kind,
                'final' => $leading['final'],
                'abstract' => $leading['abstract'],
                'tags' => self::tags($leading['doc']),
                'file' => $file,
            ];
        }
        return $declarations;
    }

    /** @param list<array{int, string, int}|string> $tokens */
    private static function namespaceAfter(array $tokens, int $at): string
    {
        $namespace = '';
        for ($i = $at + 1; $i < count($tokens); $i++) {
            $token = $tokens[$i];
            if (!is_array($token)) {
                break;
            }
            if ($token[0] === T_STRING || $token[0] === T_NAME_QUALIFIED) {
                $namespace .= $token[1];
            }
        }
        return $namespace;
    }

    /**
     * The next token that is code: neither whitespace nor a comment.
     *
     * @param list<array{int, string, int}|string> $tokens
     * @return array{int, string, int}|string|null
     */
    private static function codeAfter(array $tokens, int $at): array|string|null
    {
        for ($i = $at + 1; $i < count($tokens); $i++) {
            if (!in_array(self::id($tokens[$i]), [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                return $tokens[$i];
            }
        }
        return null;
    }

    /** @param list<array{int, string, int}|string> $tokens */
    private static function codeBefore(array $tokens, int $at): int|string|null
    {
        for ($i = $at - 1; $i >= 0; $i--) {
            if (!in_array(self::id($tokens[$i]), [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                return self::id($tokens[$i]);
            }
        }
        return null;
    }

    /**
     * What comes before the `class` (or `interface`, `trait`) keyword: its modifiers, and the docblock that is right
     * above it, with only modifiers, attributes and plain comments in between.
     *
     * @param list<array{int, string, int}|string> $tokens
     * @return array{doc: string|null, final: bool, abstract: bool}
     */
    private static function leading(array $tokens, int $at): array
    {
        $leading = ['doc' => null, 'final' => false, 'abstract' => false];
        for ($i = $at - 1; $i >= 0; $i--) {
            $id = self::id($tokens[$i]);
            if ($id === T_WHITESPACE || $id === T_COMMENT || $id === T_READONLY) {
                continue;
            }
            if ($id === T_FINAL || $id === T_ABSTRACT) {
                $leading[$id === T_FINAL ? 'final' : 'abstract'] = true;
                continue;
            }
            if ($id === ']') {
                // the end of an attribute: go back to where it starts
                $depth = 0;
                for (; $i >= 0; $i--) {
                    $id = self::id($tokens[$i]);
                    $depth += $id === ']' ? 1 : ($id === '[' || $id === T_ATTRIBUTE ? -1 : 0);
                    if ($depth === 0) {
                        break;
                    }
                }
                continue;
            }
            if ($id === T_DOC_COMMENT && is_array($tokens[$i])) {
                $leading['doc'] = $tokens[$i][1];
            }
            break;
        }
        return $leading;
    }

    /**
     * The `@api` and `@internal` tags that open a line of the docblock (a mention in the middle of a sentence is not
     * a tag).
     *
     * @return list<string>
     */
    private static function tags(?string $doc): array
    {
        if ($doc === null) {
            return [];
        }
        preg_match_all('/(?:^\s*\*|\/\*\*)\s*@(api|internal)(?![\w-])/m', $doc, $matches);
        return $matches[1];
    }

    /** @param array{int, string, int}|string $token */
    private static function id(array|string $token): int|string
    {
        return is_array($token) ? $token[0] : $token;
    }
}
