<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Contracts\HasErrorCode;
use Prism\Harness\PrismHarness;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Contracts\Message;
use Prism\Prism\Facades\Prism as PrismFacade;
use Prism\Prism\Prism;
use Prism\Prism\Text\PendingRequest as TextPending;
use Prism\Prism\Text\Request as TextRequest;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\SystemMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Tests\Fixtures\Participant;

// The run keeps the messages it gave core. When what core reads back from a
// request does not line up with those messages, position by position, the
// request is refused with a code before it is sent: nothing is recorded,
// no tool runs and nothing goes to the provider.

/** A request whose read, or whose held messages, a test changes. */
class LineUpTextRequest extends TextRequest
{
    /** @var (Closure(array<int, Message>): array<int, Message>)|null */
    public static ?Closure $read = null;

    /** @var (Closure(array<int, Message>): array<int|string, mixed>)|null */
    public static ?Closure $held = null;

    /** How many times core's read was taken: proof the run goes through this request. */
    public static int $reads = 0;

    public static function from(TextRequest $request): self
    {
        $copy = (new ReflectionClass(self::class))->newInstanceWithoutConstructor();
        foreach ((new ReflectionClass(TextRequest::class))->getProperties() as $property) {
            if (! $property->isStatic() && $property->isInitialized($request)) {
                $property->setValue($copy, $property->getValue($request));
            }
        }
        if (self::$held !== null) {
            $messages = new ReflectionProperty(TextRequest::class, 'messages');
            $messages->setValue($copy, (self::$held)($messages->getValue($copy)));
        }

        return $copy;
    }

    public function messages(): array
    {
        $read = parent::messages();
        self::$reads++;

        return self::$read === null ? $read : (self::$read)($read);
    }
}

class LineUpTextPending extends TextPending
{
    public function toRequest(): TextRequest
    {
        return LineUpTextRequest::from(parent::toRequest());
    }
}

class LineUpPrism extends Prism
{
    public function text(): TextPending
    {
        return new LineUpTextPending;
    }
}

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('prism.providers.anthropic.api_key', 'sk-test');
    config()->set('prism-harness.agent.provider', 'anthropic');
    config()->set('prism-harness.agent.model', 'claude-sonnet-5-5');
    config()->set('prism-harness.agent.modes.chat', ['tools' => ['weather'], 'max_steps' => 10]);

    LineUpTextRequest::$read = null;
    LineUpTextRequest::$held = null;
    LineUpTextRequest::$reads = 0;
    app()->instance('prism', new LineUpPrism);
    app()->instance(Prism::class, app('prism'));
    PrismFacade::clearResolvedInstance('prism');

    $this->ran = [];
    $ran = &$this->ran;
    app(ToolRegistry::class)->register((new Tool)->as('weather')->for('Weather.')->withStringParameter('city', 'City')
        ->using(function (string $city) use (&$ran): string {
            $ran[] = $city;

            return "Sunny in {$city}";
        }));

    // A call, then its answer's turn, then a plain reply to anything after.
    $this->sent = 0;
    $sent = &$this->sent;
    Http::fake(function (Request $request) use (&$sent) {
        $sent++;
        $content = $sent === 1
            ? [['type' => 'tool_use', 'id' => 'toolu_w', 'name' => 'weather', 'input' => ['city' => 'Paris']]]
            : [['type' => 'text', 'text' => 'Done '.$sent.'.']];

        return Http::response(['id' => 'm'.$sent, 'type' => 'message', 'role' => 'assistant', 'model' => 'x', 'content' => $content,
            'stop_reason' => $sent === 1 ? 'tool_use' : 'end_turn', 'stop_sequence' => null,
            'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
    });
});

/** @return list<array<string, mixed>> */
function lineUpStoredRows(int|string $thread): array
{
    return DB::table('harness_thread_messages')->where('thread_id', $thread)->orderBy('position')
        ->get(['position', 'type', 'payload'])->map(fn (object $row): array => (array) $row)->all();
}

function lineUpCode(Throwable $thrown): ?string
{
    for ($at = $thrown; $at !== null; $at = $at->getPrevious()) {
        if ($at instanceof HasErrorCode) {
            return $at->code();
        }
    }

    return null;
}

$misreads = [
    'core reads one message fewer' => ['read', static fn (array $read): array => array_slice(array_values($read), 0, -1)],
    'core reads a different call id at a position' => ['read', static function (array $read): array {
        foreach ($read as $at => $message) {
            if ($message instanceof AssistantMessage && $message->toolCalls !== []) {
                $read[$at] = $message->withToolCalls(array_map(
                    static fn (ToolCall $call): ToolCall => new ToolCall('toolu_other', $call->name, $call->arguments()),
                    $message->toolCalls));
            }
        }

        return $read;
    }],
    'core reads the messages in another order' => ['read', static fn (array $read): array => array_reverse(array_values($read))],
    'the request holds its messages as something other than a list' => ['held', static fn (array $held): array => array_combine(
        array_map(static fn (int $at): int => $at + 1, array_keys(array_values($held))), array_values($held))],
];

foreach (['sent' => false, 'streamed' => true] as $how => $streamed) {
    foreach ($misreads as $label => [$side, $misread]) {
        it("refuses a {$how} request with a code and records, runs and sends nothing when {$label}", function () use ($side, $misread, $streamed): void {
            $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
            $session->send('Weather in Paris?');
            expect($this->ran)->toBe(['Paris'])->and($this->sent)->toBe(2)->and(LineUpTextRequest::$reads)->toBeGreaterThan(0);

            $before = lineUpStoredRows($session->thread()->getKey());
            if ($side === 'read') {
                LineUpTextRequest::$read = $misread;
            } else {
                LineUpTextRequest::$held = $misread;
            }

            $thrown = null;
            try {
                if ($streamed) {
                    foreach ($session->stream('And now?') as $event) {
                        // Read to the end.
                    }
                } else {
                    $session->send('And now?');
                }
            } catch (Throwable $failure) {
                $thrown = $failure;
            }
            LineUpTextRequest::$read = null;
            LineUpTextRequest::$held = null;

            expect($thrown)->not->toBeNull()
                ->and(lineUpCode($thrown))->toBe('unmappable_content')
                // Nothing went to the provider, no tool ran, and the stored bytes are as they were.
                ->and($this->sent)->toBe(2)
                ->and($this->ran)->toBe(['Paris'])
                ->and(lineUpStoredRows($session->thread()->getKey()))->toBe($before);
        });
    }
}

foreach (['sent' => false, 'streamed' => true] as $how => $streamed) {
    $loose = [
        'core reads the prompt as a different value that compares loosely equal to it' => static fn (array $read): array => array_map(
            static fn (Message $message): Message => $message instanceof UserMessage && $message->content === '1' ? new UserMessage('1.0') : $message, $read),
        'core reads the prompt as a message of another class with the same text' => static fn (array $read): array => array_map(
            static fn (Message $message): Message => $message instanceof UserMessage && $message->content === '1' ? new SystemMessage('1') : $message, $read),
    ];
    foreach ($loose as $label => $misread) {
        it("refuses a {$how} request with a code and records, runs and sends nothing when {$label}", function () use ($misread, $streamed): void {
            $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
            $session->send('Weather in Paris?');
            $before = lineUpStoredRows($session->thread()->getKey());
            LineUpTextRequest::$read = $misread;

            $thrown = null;
            try {
                if ($streamed) {
                    foreach ($session->stream('1') as $event) {
                        // Read to the end.
                    }
                } else {
                    $session->send('1');
                }
            } catch (Throwable $failure) {
                $thrown = $failure;
            }
            LineUpTextRequest::$read = null;

            expect(lineUpCode($thrown ?? new RuntimeException))->toBe('unmappable_content')
                ->and($this->sent)->toBe(2)
                ->and($this->ran)->toBe(['Paris'])
                ->and(lineUpStoredRows($session->thread()->getKey()))->toBe($before);
        });
    }

    it("stores and sends the run's own messages, not core's read of them, on a {$how} request", function () use ($streamed): void {
        $session = app(PrismHarness::class)->for(Participant::query()->firstOrCreate(['name' => 'Ada']))->session('chat');
        $session->send('Weather in Paris?');
        // Core's read of the step holding the call carries other text under
        // the same call: the run's own message is the one stored and sent.
        LineUpTextRequest::$read = static fn (array $read): array => array_map(
            static fn (Message $message): Message => $message instanceof AssistantMessage && $message->toolCalls !== []
                ? new AssistantMessage('core read this', $message->toolCalls, $message->additionalContent) : $message, $read);

        if ($streamed) {
            foreach ($session->stream('And now?') as $event) {
                // Read to the end.
            }
        } else {
            $session->send('And now?');
        }
        LineUpTextRequest::$read = null;

        $sent = array_map(static fn (array $pair): string => $pair[0]->body(), Http::recorded()->all());
        $stored = json_encode(lineUpStoredRows($session->thread()->getKey()));
        expect($this->sent)->toBe(3)
            ->and(end($sent))->not->toContain('core read this')
            ->and($stored)->not->toContain('core read this');
    });
}
