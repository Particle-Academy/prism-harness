<?php

declare(strict_types=1);
use Prism\Harness\Models\Thread;
use Prism\Harness\Support\DecisionRecording;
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
| Decisions recorded as decide() records them
|--------------------------------------------------------------------------
|
| Only the session's own decision rows authorize a call on a step this build
| stored. A test that must record a person's decision where decide() cannot
| be called (inside a run that holds the session, say) records it through
| the same private window decide() uses, bound to the paused step as it is
| now, as decide() binds its write to the step it judged.
|
*/

function recordAsDecided(Thread $thread, array $messages): void
{
    $judged = $thread->pausedStepIdentity();
    $during = Closure::bind(static fn (): mixed => DecisionRecording::during(
        Thread::decisionKey($thread), static fn () => $thread->recordUnderLease(array_values($messages), null, null, $judged)), null, DecisionRecording::class);
    $during();
}
