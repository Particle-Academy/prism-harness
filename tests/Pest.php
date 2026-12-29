<?php

declare(strict_types=1);
use Illuminate\Support\Facades\Schema;
use Prism\Harness\Models\Thread;
use Prism\Harness\Models\ThreadMessage;
use Prism\Harness\Sessions\Session;
use Prism\Prism\Providers\OpenAI\Maps\MessageMap as OpenAIMessageMap;
use Tests\TestCase;

uses(TestCase::class)->in(__DIR__);

/*
|--------------------------------------------------------------------------
| The real fancy-flow engine, when its fixture is installed
|--------------------------------------------------------------------------
|
| tools/engine-fixture/fancy-flow pins one exact release. The Flow engine job
| installs it without running its scripts; everywhere else it is absent, the
| contracts below are mirrored, and the engine tests skip by name.
|
*/

$flowEngine = dirname(__DIR__).'/tools/engine-fixture/fancy-flow/vendor/particle-academy/fancy-flow-php/src';

if (is_dir($flowEngine)) {
    spl_autoload_register(static function (string $class) use ($flowEngine): void {
        if (str_starts_with($class, 'FancyFlow\\')) {
            $file = $flowEngine.'/'.str_replace('\\', '/', substr($class, strlen('FancyFlow\\'))).'.php';

            if (is_file($file)) {
                require_once $file;
            }
        }
    });
}

/*
|--------------------------------------------------------------------------
| fancy-flow contracts
|--------------------------------------------------------------------------
|
| fancy-flow-php requires PHP 8.4 and this package supports 8.2, so it cannot
| be a require-dev without dropping two versions from the CI matrix. The
| contracts the Flow bridge implements are declared here when absent, so those
| tests run everywhere.
|
| These MIRROR fancy-flow v0.49.1 and do not define it. The signatures were
| verified against the real package with it temporarily installed:
|
|     LlmClient::complete(string $prompt, array $options = ...): array
|     ToolInvoker::invoke(string $tool, array $args = ...): mixed
|
| If the upstream contract changes, this file and stubs/fancy-flow.php are what
| drift, and nothing here will notice — which is exactly why the check was run
| against the real package rather than reasoned about, and why it is worth
| re-running when fancy-flow moves.
|
*/

if (! interface_exists('FancyFlow\Nodes\Support\LlmClient')) {
    eval('namespace FancyFlow\Nodes\Support; interface LlmClient { public function complete(string $prompt, array $options = []): array; }');
}

if (! interface_exists('FancyFlow\Nodes\Support\ToolInvoker')) {
    eval('namespace FancyFlow\Nodes\Support; interface ToolInvoker { public function invoke(string $tool, array $args = []): mixed; }');
}

if (! interface_exists('FancyFlow\Contracts\NodeExecutor')) {
    eval('namespace FancyFlow\Contracts; interface NodeExecutor { public function execute(\FancyFlow\Runtime\ExecutionContext $ctx): mixed; }');
}

if (! class_exists('FancyFlow\Runtime\ExecutionContext')) {
    eval('namespace FancyFlow\Runtime; class ExecutionContext {}');
}

/*
|--------------------------------------------------------------------------
| Every row the harness writes passes its own replay check
|--------------------------------------------------------------------------
|
| Each stored row is attributed when it is created: to the harness when its
| content is the harness's own (a row it built, or one recorded from a
| provider response), and to the test otherwise (a row a test inserts, or
| hands to record() as a host). After each test, a row the harness wrote,
| still as it wrote it, must not be one the replay check refuses.
|
*/

/**
 * The rows the harness wrote since this was last asked that its own replay
 * check refuses, under the configuration as it is now: a test whose threads
 * send to different providers asks before it changes the provider.
 *
 * @return list<string>
 */
function harnessRowsRefused(): array
{
    $written = $GLOBALS['harnessWrittenRows'] ?? [];
    $GLOBALS['harnessWrittenRows'] = [];
    if ($written === [] || ! Schema::hasTable('harness_thread_messages')) {
        return [];
    }
    $refusedBy = [];
    $failures = [];
    foreach ($written as $id => [$threadId, $position, $payload]) {
        $row = ThreadMessage::query()->find($id);
        if ($row === null || json_encode(is_array($row->payload) ? $row->payload : []) !== $payload) {
            continue;
        }
        $thread = Thread::query()->find($threadId);
        if ($thread === null) {
            continue;
        }
        $refusedBy[$threadId] ??= $thread->replayRefusedRows();
        if (isset($refusedBy[$threadId][$position])) {
            $failures[] = "thread {$threadId} row {$position}: {$refusedBy[$threadId][$position]}";
        }
    }

    return $failures;
}

uses()->beforeEach(function (): void {
    $GLOBALS['harnessWrittenRows'] = [];
    ThreadMessage::created(static function (ThreadMessage $row): void {
        $src = dirname(__DIR__).DIRECTORY_SEPARATOR.'src'.DIRECTORY_SEPARATOR;
        $tests = __DIR__.DIRECTORY_SEPARATOR;
        $harness = null;
        $hostRecord = false;
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 80) as $frame) {
            $file = isset($frame['file']) ? str_replace('/', DIRECTORY_SEPARATOR, $frame['file']) : '';
            // The model's own save() stands behind every row, also behind one
            // a test inserts: who called it decides.
            if ($file === __FILE__ || $file === $src.'Models'.DIRECTORY_SEPARATOR.'ThreadMessage.php') {
                continue;
            }
            if (($frame['class'] ?? null) === Thread::class
                && in_array($frame['function'], ['record', 'recordForRun'], true) && str_starts_with($file, $tests)) {
                $hostRecord = true;
            }
            if ($harness === null && $file !== '' && ! str_contains($file, DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR)) {
                $harness = str_starts_with($file, $src);
            }
        }
        $payload = is_array($row->payload) ? $row->payload : [];
        $built = array_key_exists(Thread::REPLACED_MARK, $payload);
        if ($harness !== true || ($hostRecord && ! $built) || ($payload['additional_content'][Thread::HOST_ROW] ?? null) === true) {
            return;
        }
        $GLOBALS['harnessWrittenRows'][$row->getKey()] = [(int) $row->thread_id, (int) $row->position, json_encode($payload)];
    });
})->afterEach(function (): void {
    if (($GLOBALS['harnessWrittenRows'] ?? []) !== []) {
        expect(harnessRowsRefused())->toBe([], 'The harness wrote a row its own replay check refuses');
    }
})->in(__DIR__);

// A statement of its own: Pest keeps one afterEach() per uses(), the last.
uses()->afterEach(function (): void {
    // Independent of the harness's rule: what core writes for each thread
    // the harness would send on OpenAI's Responses format. Every call is
    // sent with a call id, and every result names a call sent before it.
    if (! Schema::hasTable('harness_thread_messages') || config('prism-harness.agent.provider') !== 'openai'
        || (config('prism.providers.openai.api_format') ?? 'responses') !== 'responses') {
        return;
    }
    $failures = [];
    foreach (Thread::query()->get() as $thread) {
        try {
            $input = (new OpenAIMessageMap(iterator_to_array($thread->messages(), false), []))();
        } catch (Throwable) {
            // Refused: nothing is sent.
            continue;
        }
        $calls = [];
        foreach ($input as $item) {
            $type = is_array($item) ? ($item['type'] ?? null) : null;
            if ($type === 'function_call') {
                $id = $item['call_id'] ?? null;
                if (! is_string($id) || $id === '') {
                    $failures[] = "thread {$thread->getKey()}: a call sent with call id ".json_encode($id);
                }
                $calls[is_string($id) ? $id : ''] = true;
            } elseif ($type === 'function_call_output') {
                $id = $item['call_id'] ?? null;
                if (! is_string($id) || ! isset($calls[$id])) {
                    $failures[] = "thread {$thread->getKey()}: a result sent with call id ".json_encode($id);
                }
            }
        }
    }
    expect($failures)->toBe([], 'The harness would send a call and its result that do not pair');
})->in(__DIR__);

// Which session locks this process holds is kept in a static list, and every
// test runs in one process: a lock a test takes and never releases must not
// count as held in the tests after it. Cleared before as well, because a
// failure above ends the after-checks of its test.
uses()->beforeEach(function (): void {
    harnessPrintHeldLocks('before '.static::class.'::'.$this->nameWithDataSet());
    harnessForgetHeldLocks();
})->afterEach(function (): void {
    harnessPrintHeldLocks('after '.static::class.'::'.$this->nameWithDataSet());
    harnessForgetHeldLocks();
})->in(__DIR__);

function harnessPrintHeldLocks(string $when): void
{
    $held = (new ReflectionProperty(Session::class, 'held'))->getValue();
    if ($held !== []) {
        fwrite(STDERR, PHP_EOL."[held-lock] {$when} | ".json_encode($held).PHP_EOL);
    }
}

function harnessForgetHeldLocks(): void
{
    (new ReflectionProperty(Session::class, 'held'))->setValue(null, []);
}
