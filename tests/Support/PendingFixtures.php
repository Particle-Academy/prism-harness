<?php

declare(strict_types=1);

use Prism\Harness\Models\Thread;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Support\StepRows;
use Prism\Harness\Tools\PendingTool;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Tool;

require_once __DIR__.'/FallbackFixtures.php';

// G-391.6 A fixtures: a pending writer tool whose start records the
// capability it is handed, faked providers at the HTTP seam.

final class PendingProbe
{
    public int $starts = 0;

    /** @var list<string> */
    public array $capabilities = [];

    public int $deadline = 900;

    /** @var list<int> per call, in order, before falling back to */
    public array $deadlines = [];

    public ?string $handle = 'job-1';

    public bool $throwOnStart = false;
}

function pwire(): FallbackWire
{
    return app(FallbackWire::class);
}

function probe(): PendingProbe
{
    return app(PendingProbe::class);
}

/** @return array<string, mixed> */
function fakeOpenaiCall(string $name, string $call = 'call_w', string $arguments = '{"topic":"q3"}'): array
{
    return ['id' => 'resp_w', 'object' => 'response', 'status' => 'completed', 'model' => 'gpt-a', 'usage' => openaiUsage(), 'output' => [
        ['id' => 'fc_w', 'type' => 'function_call', 'status' => 'completed', 'arguments' => $arguments, 'call_id' => $call, 'name' => $name],
    ]];
}

/** @param list<string> $tools */
function pendingSession(string $scope = 'pending', array $tools = ['write_report']): Session
{
    $session = fallbackSession('openai', 'gpt-a', [], $tools, $scope);
    $registry = app(ToolRegistry::class);
    if (! in_array('write_report', $registry->names(), true)) {
        $registry->register((new Tool)->as('write_report')->for('Write a long report')
            ->withStringParameter('topic', 'Topic')
            ->using(function (string $topic): PendingTool {
                return PendingTool::start(function (string $capability): void {
                    $probe = app(PendingProbe::class);
                    $probe->starts++;
                    if ($probe->throwOnStart) {
                        throw new RuntimeException('could not start, token '.$capability);
                    }
                    $probe->capabilities[] = $capability;
                }, array_shift(app(PendingProbe::class)->deadlines) ?? app(PendingProbe::class)->deadline, app(PendingProbe::class)->handle);
            }));
    }

    return $session;
}

/** @return list<array{type: string, payload: mixed}> */
function pendingRows(): array
{
    return Thread::query()->firstOrFail()->storedMessages()->orderBy('position')->get()
        // A journal row (G-387 round 16) names itself: it stands for a call
        // that ran until its result is durable.
        ->map(fn ($row): array => ['type' => isset($row->payload[StepRows::JOURNAL]) ? 'journal' : $row->type, 'payload' => $row->payload])->all();
}
