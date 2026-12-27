<?php

declare(strict_types=1);

use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\PrismHarness;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;
use Tests\Fixtures\Participant;

// A tool is registered under a name with at least one visible character. A
// name that is empty or made only of invisible characters (the shared set
// of 30 codepoints) is refused with invalid_tool_name, on every way into
// the registry, and nothing is registered. Any other name is kept exactly
// as given: U+180E is visible, and a padded visible name keeps its padding.

/** A tool class that names itself: core refuses such a name in as(), before it reaches the registry. */
function tnTool(string $name): Tool
{
    return (new class($name) extends Tool
    {
        public function __construct(private readonly string $named)
        {
            parent::__construct();
        }

        #[Override]
        public function name(): string
        {
            return $this->named;
        }
    })->for('A tool.')->using(fn (): string => 'output');
}

function tnCode(Closure $act): ?string
{
    try {
        $act();
    } catch (Throwable $failure) {
        return $failure instanceof HasErrorCode ? $failure->code() : $failure::class;
    }

    return null;
}

function tnSession(): Session
{
    return app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
}

dataset('invisible names', [
    'empty' => [''],
    'a space' => [' '],
    'two spaces' => ['  '],
    'a tab and a newline' => ["\t\n"],
    'NUL' => ["\u{0000}"],
    'NEL' => ["\u{0085}"],
    'no-break space' => ["\u{00A0}"],
    'ogham space' => ["\u{1680}"],
    'em space' => ["\u{2003}"],
    'zero-width space' => ["\u{200B}"],
    'zero-width joiner' => ["\u{200D}"],
    'line separator' => ["\u{2028}"],
    'narrow no-break space' => ["\u{202F}"],
    'ideographic space' => ["\u{3000}"],
    'byte order mark' => ["\u{FEFF}"],
    'a mix' => ["\u{200B} \u{FEFF}\u{3000}"],
]);

it('refuses a tool registered under a name with no visible character, registering nothing', function (string $name): void {
    $registry = new ToolRegistry;

    expect(tnCode(fn () => $registry->register(tnTool($name))))->toBe('invalid_tool_name')
        ->and(tnCode(fn () => $registry->registerMany([tnTool('kept'), tnTool($name)])))->toBe('invalid_tool_name')
        ->and(tnCode(fn () => $registry->registerFactory($name, fn (Session $session): Tool => tnTool($name))))->toBe('invalid_tool_name')
        ->and($registry->names())->toBe(['kept']);
})->with('invisible names');

it('refuses such a name as a replacement, keeping the tool it would replace', function (string $name): void {
    $registry = new ToolRegistry;

    expect(tnCode(fn () => $registry->replace(tnTool($name), 'app')))->toBe('invalid_tool_name')
        ->and(tnCode(fn () => $registry->replaceFactory($name, fn (Session $session): Tool => tnTool($name), 'app')))->toBe('invalid_tool_name')
        ->and($registry->names())->toBe([]);
})->with('invisible names');

it('refuses such a name from a tool provider when the tools are resolved', function (string $name): void {
    $registry = new ToolRegistry;
    $registry->registerProvider(fn (Session $session): array => [tnTool($name)]);

    expect(tnCode(fn () => $registry->resolveDetailed(['*'], tnSession())))->toBe('invalid_tool_name');
})->with('invisible names');

it('keeps every other name exactly as given, and looks it up exactly', function (string $name): void {
    $registry = new ToolRegistry;
    $registry->register(tnTool($name));

    expect($registry->names())->toBe([$name])
        ->and(array_map('bin2hex', array_keys($registry->resolve([$name]))))->toBe([bin2hex($name)])
        ->and($registry->resolve([trim($name)]))->toBe(trim($name) === $name ? $registry->resolve([$name]) : []);
})->with([
    'U+180E' => ["\u{180E}"],
    'a padded visible name' => [' echo '],
    'a visible name between invisible ones' => ["\u{200B}echo\u{200B}"],
]);
