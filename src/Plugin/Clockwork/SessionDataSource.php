<?php

namespace Touch\Plugin\Clockwork;

use Clockwork\DataSource\DataSource;
use Clockwork\Helpers\Serializer;
use Clockwork\Request\Request;
use Clockwork\Request\UserData;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Touch\Plugin\Session\SessionReport;

/**
 * Data source for the sessions plugin, from the SessionReport of the request: the session data of the Request tab and
 * a "Session" tab with its state, changes, flash messages and forms. It replaces what Clockwork's PhpDataSource read
 * from `$_SESSION`, and never opens the session. The values of the keys containing `pass` are hidden.
 *
 * It is also a (pass-through) wrap() middleware that forgets the report when a request starts: the one of a request
 * that Clockwork did not resolve must not be shown as the one of the next.
 *
 * @internal
 */
final class SessionDataSource extends DataSource implements MiddlewareInterface
{
    private const string HIDDEN = '*removed*';

    private ?SessionReport $report = null;

    /** The listener of SessionReporter. */
    public function record(SessionReport $report): void
    {
        $this->report = $report;
    }

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $this->report = null;
        return $handler->handle($request);
    }

    #[\Override]
    public function resolve(Request $request): Request
    {
        $report = $this->report ?? new SessionReport();
        $this->report = null;

        $before = $this->normalize($report->before);
        $after = $this->normalize($report->after);
        $request->sessionData = $this->hidePasswords($after);

        // The same Request can be resolved again in a long-running process: the tab starts empty each time.
        unset($request->userData['session']);
        $tab = $request->userData('session')->title('Session');
        $this->table($tab, 'State', $this->state($report));
        if ($report->opened) {
            $this->table($tab, 'Changes', $this->changes($before, $after));
            $this->table($tab, 'Flash for this request', $this->flash($report->flashNow));
            $this->table($tab, 'Flash for the next request', $this->flash($report->flashNext));
            $this->table($tab, 'Previous form', $this->form($report->formNow));
            $this->table($tab, 'Form for the next request', $this->form($report->formNext));
        }

        return $request;
    }

    #[\Override]
    public function reset(): void
    {
        $this->report = null;
    }

    /** @param list<array<string, mixed>> $rows */
    private function table(UserData $tab, string $title, array $rows): void
    {
        if ($rows !== []) {
            $tab->table($title, $rows);
        }
    }

    /** @return list<array{Name: string, Value: string}> */
    private function state(SessionReport $report): array
    {
        $yesNo = fn(bool $value): string => $value ? 'yes' : 'no';
        $saved = match (true) {
            $report->failed => 'no: opening or saving failed',
            $report->changed => 'yes',
            default => 'nothing to save',
        };

        // A session that could not be opened must not look like one of a route that does not use it.
        $opened = !$report->opened && $report->failed ? 'no: opening failed' : $yesNo($report->opened);
        $state = ['Opened' => $opened];
        if ($report->opened) {
            $state += [
                'ID' => $report->id,
                'Regenerated' => $yesNo($report->regenerated),
                'Saved' => $saved,
                'Non-locking' => $yesNo($report->nonLocking),
            ];
        }
        if ($report->opened && $report->failed) {
            $state['Note'] = 'The data shown is what was left in memory, not what is saved';
        }

        $rows = [];
        foreach ($state as $name => $value) {
            $rows[] = ['Name' => $name, 'Value' => $value];
        }
        return $rows;
    }

    /**
     * One row for each first level key that was added (`+`), changed (`~`) or removed (`-`). They are compared before
     * hiding the passwords, so a new password is a change too.
     *
     * @param array<array-key, mixed> $before
     * @param array<array-key, mixed> $after
     * @return list<array{Change: string, Key: array-key, Before: mixed, After: mixed}>
     */
    private function changes(array $before, array $after): array
    {
        $rows = [];
        foreach ($after as $key => $value) {
            if (!array_key_exists($key, $before)) {
                $rows[] = ['Change' => '+', 'Key' => $key, 'Before' => '', 'After' => $this->shown($key, $value)];
            } elseif ($before[$key] !== $value) {
                $rows[] = [
                    'Change' => '~',
                    'Key' => $key,
                    'Before' => $this->shown($key, $before[$key]),
                    'After' => $this->shown($key, $value),
                ];
            }
        }
        foreach (array_diff_key($before, $after) as $key => $value) {
            $rows[] = ['Change' => '-', 'Key' => $key, 'Before' => $this->shown($key, $value), 'After' => ''];
        }
        return $rows;
    }

    /**
     * @param array<array-key, mixed> $messages
     * @return list<array{Key: array-key, Value: mixed}>
     */
    private function flash(array $messages): array
    {
        $rows = [];
        foreach ($this->normalize($messages) as $key => $value) {
            $rows[] = ['Key' => $key, 'Value' => $this->shown($key, $value)];
        }
        return $rows;
    }

    /**
     * One row for each field with errors, and for each value sent without them. Nested fields are named `a.b`, as in
     * the errors and in PreviousForm::old().
     *
     * @param array{errors: array<string, list<string>>, input: array<array-key, mixed>}|null $form
     * @return list<array{Field: array-key, Errors: string, Value: mixed}>
     */
    private function form(?array $form): array
    {
        if ($form === null) {
            return [];
        }
        $values = $this->fields($form['input']);

        $rows = [];
        foreach ($form['errors'] as $field => $errors) {
            $value = $form['input'];
            foreach (explode('.', $field) as $key) {
                $value = is_array($value) && array_key_exists($key, $value) ? $value[$key] : null;
            }
            $rows[] = ['Field' => $field, 'Errors' => implode('; ', $errors), 'Value' => $this->field($field, $value)];
            foreach (array_keys($values) as $name) {
                if ((string) $name === $field || str_starts_with((string) $name, "{$field}.")) {
                    unset($values[$name]);
                }
            }
        }
        foreach ($values as $field => $value) {
            $rows[] = ['Field' => $field, 'Errors' => '', 'Value' => $this->field((string) $field, $value)];
        }
        return $rows;
    }

    /**
     * @param array<array-key, mixed> $input
     * @return array<array-key, mixed> The values that are not arrays with something in them, by their `a.b` name.
     */
    private function fields(array $input, string $prefix = ''): array
    {
        $fields = [];
        foreach ($input as $key => $value) {
            if (is_array($value) && $value !== []) {
                $fields += $this->fields($value, "{$prefix}{$key}.");
            } else {
                $fields["{$prefix}{$key}"] = $value;
            }
        }
        return $fields;
    }

    /** The value of a form field: hidden if any part of its name, `a.b`, contains `pass`. */
    private function field(string $name, mixed $value): mixed
    {
        return $value === null ? null : $this->shown($name, $this->normalize([$value])[0]);
    }

    /** A normalized value as it is shown under `$key`. */
    private function shown(int|string $key, mixed $value): mixed
    {
        return $this->hidePasswords([$key => $value])[$key];
    }

    /**
     * As PhpDataSource normalizes the session data.
     *
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    private function normalize(array $data): array
    {
        return (new Serializer())->normalizeEach($data);
    }

    /**
     * Like Clockwork's removePasswords(), but at any level and whatever the case of the key.
     *
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    private function hidePasswords(array $data): array
    {
        foreach ($data as $key => $value) {
            if (stripos((string) $key, 'pass') !== false) {
                $data[$key] = self::HIDDEN;
            } elseif (is_array($value)) {
                $data[$key] = $this->hidePasswords($value);
            }
        }
        return $data;
    }
}
