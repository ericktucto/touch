<?php

namespace Touch\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Touch\Application;
use Touch\Core\Kernel;
use Touch\Http\InputValidator;
use Touch\Http\Request;
use Touch\Http\Response;
use Touch\Http\ValidationException;
use Touch\Tests\Integration\Fixtures\ArrayLogger;
use Valitron\Validator;

class ValidationTest extends TestCase
{
    private const CONFIG = './tests/Integration/Fixtures/config.yml';

    /** An application with POST /validate, which answers with the validated data, and the given rules. */
    private function app(array $rules, ?Kernel $kernel = null): Application
    {
        $app = Application::create($kernel ?? $this->quietKernel(self::CONFIG));
        $app->route()->post('/validate', fn(Request $request) => Response::json($request->validate($rules)));
        $app->route()->get('/validate', fn(Request $request) => Response::json(
            $request->validate($rules, $request->query()),
        ));
        return $app;
    }

    private function json(array|string $body, string $method = 'POST'): Request
    {
        return new Request(
            $method,
            '/validate',
            ['Content-Type' => 'application/json'],
            is_string($body) ? $body : json_encode($body),
        );
    }

    private function decode(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true);
    }

    /** @return array<array-key, mixed> */
    private static function validated(array $rules, array $data): array
    {
        return (new InputValidator($rules))->validate($data);
    }

    /** @return array<string, list<string>> */
    private static function errorsOf(array $rules, array $data): array
    {
        try {
            (new InputValidator($rules))->validate($data);
        } catch (ValidationException $exception) {
            return $exception->errors();
        }
        self::fail('The data was valid');
    }

    #[Test]
    public function invalid_data_answers_422_problem_json(): void
    {
        $app = $this->app(['email' => ['required', 'email']]);

        $response = $app->handle($this->json(['email' => 'nope']));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('Unprocessable Entity', $response->getReasonPhrase());
        $this->assertSame('application/problem+json', $response->getHeaderLine('content-type'));
        $this->assertSame(
            '{"type":"about:blank","title":"Unprocessable Entity","status":422,'
            . '"errors":{"email":["Email is not a valid email address"]}}',
            (string) $response->getBody(),
        );
    }

    #[Test]
    public function collects_the_errors_of_every_field_and_every_rule(): void
    {
        $app = $this->app([
            'email' => ['required', 'email'],
            'age' => ['integer', ['min', 18]],
            'name' => [['lengthMin', 3]],
        ]);

        $response = $app->handle($this->json(['age' => 'x', 'name' => 'ab']));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(
            [
                'email' => ['Email is required', 'Email is not a valid email address'],
                'age' => ['Age must be an integer', 'Age must be at least 18'],
                'name' => ['Name must be at least 3 characters long'],
            ],
            $this->decode($response)['errors'],
        );
    }

    #[Test]
    public function valid_data_returns_only_the_fields_with_rules(): void
    {
        $app = $this->app(['email' => ['required', 'email'], 'age' => ['integer']]);

        $response = $app->handle($this->json(['email' => 'a@b.co', 'age' => 20, 'is_admin' => true]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('{"email":"a@b.co","age":20}', (string) $response->getBody());
    }

    #[Test]
    public function errors_of_nested_fields_point_to_the_value_that_failed(): void
    {
        $app = $this->app([
            'address.city' => ['required'],
            'tags.*' => [['lengthMax', 3]],
        ]);

        $response = $app->handle($this->json(['address' => ['zip' => '1'], 'tags' => ['abcd', 'ok']]));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(
            [
                'address.city' => ['Address.city is required'],
                'tags.0' => ['Tags.0 must not exceed 3 characters'],
            ],
            $this->decode($response)['errors'],
        );
    }

    #[Test]
    public function rules_can_use_other_fields(): void
    {
        $errors = self::errorsOf(
            ['password' => [['equals', 'confirmation']], 'phone' => [['requiredWith', ['email']]]],
            ['password' => 'a', 'confirmation' => 'b', 'email' => 'a@b.co'],
        );

        $this->assertSame(
            ['password' => ["Password must be the same as 'confirmation'"], 'phone' => ['Phone is required']],
            $errors,
        );
    }

    #[Test]
    public function the_more_specific_rule_wins_over_its_parent(): void
    {
        $data = self::validated(
            ['address' => ['required'], 'address.city' => ['required']],
            ['address' => ['city' => 'Lima', 'is_default' => true], 'is_admin' => true],
        );

        $this->assertSame(['address' => ['city' => 'Lima']], $data);
    }

    #[Test]
    public function a_parent_rule_alone_keeps_the_whole_value(): void
    {
        $data = self::validated(['address' => ['required']], ['address' => ['city' => 'Lima'], 'x' => 1]);

        $this->assertSame(['address' => ['city' => 'Lima']], $data);
    }

    #[Test]
    public function wildcards_keep_only_the_validated_part_of_every_item(): void
    {
        $data = self::validated(
            ['items.*.price' => ['numeric'], 'items.*.qty' => ['integer']],
            ['items' => [['price' => 1, 'qty' => 2, 'sku' => 'a'], ['price' => 4, 'qty' => 5]], 'x' => 1],
        );

        $this->assertSame(['items' => [['price' => 1, 'qty' => 2], ['price' => 4, 'qty' => 5]]], $data);
    }

    #[Test]
    public function a_wildcard_leaf_keeps_the_list(): void
    {
        $this->assertSame(
            ['tags' => ['a', 'b']],
            self::validated(['tags.*' => [['lengthMax', 20]]], ['tags' => ['a', 'b'], 'x' => 1]),
        );
        $this->assertSame(['tags' => []], self::validated(['tags.*' => [['lengthMax', 20]]], ['tags' => []]));
    }

    /**
     * Valitron's own `*` skips these values, so they would be accepted without running the rule.
     */
    #[Test]
    public function empty_values_inside_a_list_are_validated_too(): void
    {
        $this->assertSame(
            ['items.1.price' => ['Items.1.price must be at least 5']],
            self::errorsOf(['items.*.price' => [['min', 5]]], ['items' => [['price' => 7], ['price' => 0]]]),
        );
        $this->assertSame(
            ['tags.0' => ['Tags.0 must be an integer']],
            self::errorsOf(['tags.*' => ['integer']], ['tags' => [false, 1]]),
        );
    }

    #[Test]
    public function a_required_item_field_fails_when_it_or_the_list_is_missing(): void
    {
        $rules = ['items.*.price' => ['required']];

        $this->assertSame(
            ['items.1.price' => ['Items.1.price is required']],
            self::errorsOf($rules, ['items' => [['price' => 1], []]]),
        );
        $this->assertSame(['items.*.price' => ['Items.*.price is required']], self::errorsOf($rules, []));
        $this->assertSame(['items' => []], self::validated($rules, ['items' => []]));
    }

    public static function valuesThatAreNotWhatThePathNeeds(): array
    {
        return [
            'text instead of an object' => ['address.city', ['address' => 'x'], 'address'],
            'text instead of a list' => ['tags.*', ['tags' => 'x'], 'tags'],
            'number in a list of objects' => ['items.*.price', ['items' => [['price' => 'a'], 5]], 'items.1'],
            'key with a dot' => ['map.*', ['map' => ['a.b' => '1']], 'map'],
            'key with a star' => ['map.*', ['map' => ['*' => '1']], 'map'],
            'key with a printf format' => ['map.*', ['map' => ['%s' => '1']], 'map'],
            'key with a dot at the root' => ['*', ['a.b' => '1'], '*'],
        ];
    }

    #[Test]
    #[DataProvider('valuesThatAreNotWhatThePathNeeds')]
    public function a_value_the_path_cannot_go_through_is_invalid(string $field, array $data, string $name): void
    {
        $this->assertSame([$name => [ucfirst($name) . ' is invalid']], self::errorsOf([$field => ['alpha']], $data));
    }

    #[Test]
    public function a_null_parent_counts_as_missing_and_is_kept(): void
    {
        $this->assertSame(['address' => null], self::validated(['address.city' => ['alpha']], ['address' => null]));
        $this->assertSame(
            ['address.city' => ['Address.city is required']],
            self::errorsOf(['address.city' => ['required']], ['address' => null]),
        );
    }

    #[Test]
    public function a_nul_byte_in_a_date_is_a_422_not_a_500(): void
    {
        $app = $this->app(['day' => [['dateFormat', 'Y-m-d']]]);

        $response = $app->handle($this->json('{"day":"2025-01-0\\u00001"}'));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(['day' => ['Day is invalid']], $this->decode($response)['errors']);
    }

    #[Test]
    public function an_absent_optional_field_is_not_returned_but_an_explicit_null_is(): void
    {
        $rules = ['name' => ['alpha'], 'nick' => ['alpha']];

        $this->assertSame([], self::validated($rules, ['other' => 1]));
        $this->assertSame(['name' => null], self::validated($rules, ['name' => null]));
    }

    public static function rulesThatThrowTypeErrorWithAnArray(): array
    {
        return [
            'alpha' => [['alpha']],
            'alphaNum' => [['alphaNum']],
            'regex' => [[['regex', '/^x$/']]],
            'date' => [['date']],
            'dateFormat' => [[['dateFormat', 'Y-m-d']]],
            'ascii' => [['ascii']],
            'creditCard' => [['creditCard']],
        ];
    }

    #[Test]
    #[DataProvider('rulesThatThrowTypeErrorWithAnArray')]
    public function an_array_where_text_is_expected_is_a_422_not_a_500(array $rules): void
    {
        $app = $this->app(['name' => $rules]);

        $response = $app->handle($this->json('{"name":["x"]}'));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(
            '{"type":"about:blank","title":"Unprocessable Entity","status":422,'
            . '"errors":{"name":["Name is invalid"]}}',
            (string) $response->getBody(),
        );
    }

    #[Test]
    public function an_array_where_text_is_expected_does_not_hide_the_other_errors(): void
    {
        $errors = self::errorsOf(
            ['name' => ['alpha'], 'email' => ['required']],
            ['name' => ['x']],
        );

        $this->assertSame(['name' => ['Name is invalid'], 'email' => ['Email is required']], $errors);
    }

    #[Test]
    public function a_type_error_in_a_rule_of_the_application_is_a_500(): void
    {
        Validator::addRule(
            'touch_test_type_error',
            fn($field, $value) => strlen($value) > 1,
            '{field} is too short',
        );
        $app = $this->app(['name' => ['touch_test_type_error']]);

        $response = $app->handle($this->json('{"name":["x"]}'));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame(
            '{"type":"about:blank","title":"Internal Server Error","status":500}',
            (string) $response->getBody(),
        );
    }

    #[Test]
    public function an_unknown_rule_is_a_500(): void
    {
        $app = $this->app(['name' => ['touch_rule_that_does_not_exist']]);

        $response = $app->handle($this->json('{"name":"x"}'));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('Internal Server Error', $response->getReasonPhrase());
    }

    #[Test]
    public function a_rule_can_have_its_own_message(): void
    {
        $app = $this->app(['email' => [['required', 'message' => 'Tell us your email']]]);

        $response = $app->handle($this->json([]));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(['email' => ['Tell us your email']], $this->decode($response)['errors']);
    }

    #[Test]
    public function the_query_can_be_validated(): void
    {
        $app = $this->app(['page' => ['integer'], 'q' => ['required']]);

        $ok = $app->handle(
            (new Request('GET', '/validate'))->withQueryParams(['page' => '2', 'q' => 'x', 'debug' => '1']),
        );
        $bad = $app->handle((new Request('GET', '/validate'))->withQueryParams(['page' => 'abc']));

        $this->assertSame(200, $ok->getStatusCode());
        $this->assertSame('{"page":"2","q":"x"}', (string) $ok->getBody());
        $this->assertSame(422, $bad->getStatusCode());
        $this->assertSame(
            ['page' => ['Page must be an integer'], 'q' => ['Q is required']],
            $this->decode($bad)['errors'],
        );
    }

    #[Test]
    public function a_form_body_is_validated(): void
    {
        $app = $this->app(['name' => ['required'], 'age' => ['integer', ['min', 18]]]);
        $form = fn(array $fields) => (new Request(
            'POST',
            '/validate',
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query($fields),
        ))->withParsedBody($fields);

        $ok = $app->handle($form(['name' => 'Erick', 'age' => '30', 'x' => '1']));
        $bad = $app->handle($form(['age' => '17']));

        $this->assertSame(200, $ok->getStatusCode());
        $this->assertSame('{"name":"Erick","age":"30"}', (string) $ok->getBody());
        $this->assertSame(422, $bad->getStatusCode());
        $this->assertSame(
            ['name' => ['Name is required'], 'age' => ['Age must be at least 18']],
            $this->decode($bad)['errors'],
        );
    }

    #[Test]
    public function validate_reads_the_body_by_default_and_returns_an_array(): void
    {
        $request = $this->json(['name' => 'Erick', 'is_admin' => true]);

        $this->assertSame(['name' => 'Erick'], $request->validate(['name' => ['required']]));
        $this->assertSame(['x' => 'y'], $request->validate(['x' => ['required']], ['x' => 'y', 'name' => 'z']));
    }

    #[Test]
    public function the_exception_carries_the_status_and_the_errors(): void
    {
        $exception = new ValidationException(['email' => ['Taken']]);

        $this->assertSame(422, $exception->getStatusCode());
        $this->assertSame(['email' => ['Taken']], $exception->errors());
        $this->assertSame('', $exception->getMessage());
    }

    #[Test]
    public function an_exception_thrown_by_hand_gives_detail_and_errors(): void
    {
        $app = Application::create($this->quietKernel(self::CONFIG));
        $app->route()->post('/register', function (): never {
            throw new ValidationException(['email' => ['The email is already registered']], 'Could not register');
        });
        $app->route()->post('/bare', function (): never {
            throw new ValidationException([]);
        });

        $response = $app->handle(new Request('POST', '/register'));
        $bare = $app->handle(new Request('POST', '/bare'));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('application/problem+json', $response->getHeaderLine('content-type'));
        $this->assertSame(
            '{"type":"about:blank","title":"Unprocessable Entity","status":422,"detail":"Could not register",'
            . '"errors":{"email":["The email is already registered"]}}',
            (string) $response->getBody(),
        );
        $this->assertSame(
            '{"type":"about:blank","title":"Unprocessable Entity","status":422,"errors":{}}',
            (string) $bare->getBody(),
        );
    }

    #[Test]
    public function malformed_json_answers_400_problem_json(): void
    {
        $app = $this->app(['email' => ['required']]);

        $response = $app->handle($this->json('{"email":'));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('application/problem+json', $response->getHeaderLine('content-type'));
        $this->assertSame(
            '{"type":"about:blank","title":"Bad Request","status":400,'
            . '"detail":"The JSON body is malformed: Syntax error"}',
            (string) $response->getBody(),
        );
    }

    #[Test]
    public function malformed_json_only_matters_to_a_route_that_reads_the_body(): void
    {
        $app = $this->app([]);
        $app->route()->post('/ignores', fn() => Response::json(['ok' => true]));
        $request = fn(string $path) => new Request('POST', $path, ['Content-Type' => 'application/json'], '{"a":');

        $this->assertSame(200, $app->handle($request('/ignores'))->getStatusCode());
        $this->assertSame(404, $app->handle($request('/nope'))->getStatusCode());
    }

    #[Test]
    public function a_400_for_malformed_json_is_not_logged(): void
    {
        $logger = new ArrayLogger();
        $kernel = new Kernel('./tests/Integration/Fixtures/config.prod.yml');
        $kernel->getBuilder()->addDefinitions([LoggerInterface::class => $logger]);
        $app = $this->app(['email' => ['required']], $kernel);

        $this->assertSame(400, $app->handle($this->json('{"email":'))->getStatusCode());
        $this->assertSame([], $logger->records);
    }

    #[Test]
    public function a_422_is_not_logged_but_a_500_still_is(): void
    {
        $logger = new ArrayLogger();
        $kernel = new Kernel('./tests/Integration/Fixtures/config.prod.yml');
        $kernel->getBuilder()->addDefinitions([LoggerInterface::class => $logger]);
        $app = $this->app(['email' => ['required']], $kernel);
        $app->route()->post('/manual', function (): never {
            throw new ValidationException(['a' => ['b']], 'c');
        });
        $app->route()->post('/boom', fn(Request $request) => $request->validate(['a' => ['touch_unknown_rule']]));

        $this->assertSame(422, $app->handle($this->json([]))->getStatusCode());
        $this->assertSame(422, $app->handle(new Request('POST', '/manual'))->getStatusCode());
        $this->assertSame([], $logger->records);

        $this->assertSame(500, $app->handle(new Request('POST', '/boom'))->getStatusCode());
        $this->assertCount(1, $logger->records);
    }
}
