<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use BackedEnum;
use Prism\Harness\Exceptions\UnmappableContent;
use Prism\Prism\Enums\Citations\CitationSourcePositionType;
use Prism\Prism\Enums\Citations\CitationSourceType;
use Prism\Prism\Providers\Anthropic\ValueObjects\LegacyAnthropicCitation;
use Prism\Prism\Providers\Anthropic\ValueObjects\LegacyAnthropicMessagePartWithCitations;
use Prism\Prism\Providers\Gemini\ValueObjects\MessagePartWithSearchGroundings;
use Prism\Prism\Providers\Gemini\ValueObjects\SearchGrounding;
use Prism\Prism\ValueObjects\Citation;
use Prism\Prism\ValueObjects\MessagePartWithCitations;
use Prism\Prism\ValueObjects\ProviderToolCall;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use stdClass;
use TypeError;

/**
 * Round-trips the Prism value objects that live inside a message's
 * `additionalContent`.
 *
 * That field is typed `array<string, mixed>` and carries whatever a provider
 * decided to attach, which in practice includes OBJECTS. Anthropic wraps every
 * assistant reply in a `MessagePartWithCitations` — not only replies that cite
 * something, every one of them.
 *
 * Storing those as plain JSON turns them into arrays, and an array coming back
 * where a value object is expected does not fail at load time. It fails on the
 * NEXT provider call, inside a mapper, with a TypeError that names a class the
 * application never mentioned. Found exactly that way: a two-turn Anthropic
 * conversation through a thread died on turn two.
 *
 * So objects are stored with their class and rebuilt from it.
 *
 * ---
 *
 * Rebuilding a class named by stored data is dynamic instantiation, so it is
 * bounded: only Prism's own value objects and enums are eligible, and anything
 * else is refused rather than attempted. Combined with the fact that
 * reaching this requires write access to the messages table, the exposure is
 * the same one the README already names — but the allowlist means a thread row
 * cannot be used to construct arbitrary application objects.
 */
final class ValueObjectMapper
{
    /**
     * The only namespaces this will rebuild.
     *
     * Prism's value objects are plain public-property carriers and its enums
     * are backed enums — both safe to reconstruct from data. Providers and
     * handlers are deliberately NOT eligible: they take clients and API keys,
     * and nothing should be able to name one of those from a stored row.
     *
     * Six providers ship value objects of their own — Gemini's search
     * groundings, Anthropic's legacy citations — under
     * `Prism\Prism\Providers\<Name>\ValueObjects\`. Those are the same kind
     * of plain carrier as the core ones, and refusing them meant the harness
     * could not store a Gemini response that used search grounding: a provider
     * Prism supports and the harness did not.
     *
     * They are admitted by the SHAPE of the namespace rather than by adding
     * `Prism\Prism\Providers\` to this list, because that prefix also covers
     * the provider and handler classes the paragraph above rules out.
     *
     * @var list<string>
     */
    private const ALLOWED_NAMESPACES = [
        'Prism\\Prism\\ValueObjects\\',
        'Prism\\Prism\\Enums\\',
    ];

    private const CLASS_KEY = '__prism_class';

    private const PROPS_KEY = '__prism_props';

    /**
     * The plain objects being encoded right now, by object id.
     *
     * @var array<int, true>
     */
    private static array $encoding = [];

    /**
     * The array properties that hold a list of value objects, by class, and
     * what each holds; every other array property is data. Each element must
     * be a stored record of exactly that class. A list that is not a list, or an
     * element of any other kind (a part, another part's citation, data), is a
     * malformed record, refused on read rather than failing a later send.
     *
     * @var array<class-string, array<string, class-string>>
     */
    private const LIST_ELEMENTS = [
        MessagePartWithCitations::class => ['citations' => Citation::class],
        LegacyAnthropicMessagePartWithCitations::class => ['citations' => LegacyAnthropicCitation::class],
        MessagePartWithSearchGroundings::class => ['groundings' => SearchGrounding::class],
    ];

    /**
     * How deep encode() follows arrays and objects: JSON's own default, so a
     * value that could be stored is never refused, and one that refers to
     * itself through a reference ends in the coded refusal, not without end.
     */
    private const MAX_DEPTH = 512;

    private static int $depth = 0;

    /**
     * What a message's `citations` list holds: the citation parts core stores
     * there.
     *
     * @var list<class-string>
     */
    private const CITATION_PARTS = [
        MessagePartWithCitations::class,
        LegacyAnthropicMessagePartWithCitations::class,
        MessagePartWithSearchGroundings::class,
    ];

    /**
     * Everything a citation part can hold, itself included: its citations or
     * groundings, and the backed enums a citation is typed with. Nothing
     * else is rebuilt at that position; a media class there would be read as
     * a file on the next send, and a pure enum cannot be built from a value.
     *
     * @var list<class-string>
     */
    private const CITATION_CLASSES = [
        ...self::CITATION_PARTS,
        Citation::class,
        CitationSourceType::class,
        CitationSourcePositionType::class,
        LegacyAnthropicCitation::class,
        SearchGrounding::class,
    ];

    /**
     * What a message's `provider_tool_calls` list holds, and all that is
     * rebuilt there: the provider tool calls core keeps from a reply. A call's
     * `data` is the provider's own content, so it comes back as data.
     *
     * @var list<class-string>
     */
    private const PROVIDER_TOOL_CALL_CLASSES = [ProviderToolCall::class];

    /**
     * Encode a value for storage, descending into arrays and objects.
     */
    public static function encode(mixed $value): mixed
    {
        if (self::$depth >= self::MAX_DEPTH) {
            throw UnmappableContent::unserialisableValue();
        }
        self::$depth++;
        try {
            return self::encodeOne($value);
        } finally {
            self::$depth--;
        }
    }

    private static function encodeOne(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::encode(...), $value);
        }

        if ($value instanceof BackedEnum) {
            return [
                self::CLASS_KEY => $value::class,
                self::PROPS_KEY => ['value' => $value->value],
            ];
        }

        // What JSON cannot carry is refused here, while the message is mapped,
        // so nothing of the write happens.
        if (is_float($value) && ! is_finite($value)) {
            throw UnmappableContent::unserialisableValue();
        }
        if (is_resource($value) || gettype($value) === 'resource (closed)') {
            throw UnmappableContent::unserialisableValue();
        }

        if (! is_object($value)) {
            return $value;
        }

        // A plain JSON object, as a reply's content holds one: stored as
        // `{...}`, so an empty one is not written as a list. It has no class
        // to rebuild and runs no code; its values are encoded like any other.
        if ($value::class === stdClass::class) {
            // One that holds itself has no JSON form: refused, as json_encode
            // would refuse it, rather than walked without end.
            $id = spl_object_id($value);
            if (isset(self::$encoding[$id])) {
                throw UnmappableContent::unstorableObject(stdClass::class);
            }
            self::$encoding[$id] = true;
            try {
                $object = new stdClass;
                foreach (get_object_vars($value) as $name => $prop) {
                    $object->{$name} = self::encode($prop);
                }
            } finally {
                unset(self::$encoding[$id]);
            }

            return $object;
        }

        if (! self::isAllowed($value::class)) {
            throw UnmappableContent::unstorableObject($value::class);
        }

        $props = [];

        foreach (get_object_vars($value) as $name => $prop) {
            $props[$name] = self::encode($prop);
        }

        return [
            self::CLASS_KEY => $value::class,
            self::PROPS_KEY => $props,
        ];
    }

    /**
     * Rebuild the value object encode() wrote at a position where the harness
     * stores one; any other value is returned as it is.
     *
     * POSITIONAL. A value is rebuilt only where the caller says the harness
     * wrote a value object, never because a map holds the class keys: inside
     * a rebuilt object, only a constructor parameter typed as a class or enum,
     * or a list of value objects the class declares ({@see self::LIST_ELEMENTS}),
     * is read as one. Everything else, a provider's own content above all, is
     * data and comes back byte for byte, whatever keys it holds.
     */
    public static function decode(mixed $value): mixed
    {
        return self::decodeWithin($value, null);
    }

    /**
     * Rebuild one element of a message's `citations` list, one of the two
     * positions in a message the harness stores value objects at.
     *
     * Narrower than {@see self::decode()}: the element must be a citation
     * part, and nothing but a citation part and what it holds
     * ({@see self::CITATION_CLASSES}) is rebuilt inside it. Any other class
     * named there is refused, on write as on read, before it is loaded. A
     * value that is not a stored record is data, as everywhere else.
     */
    public static function decodeCitationPart(mixed $value): mixed
    {
        if (self::isRecord($value)) {
            $class = $value[self::CLASS_KEY];
            if (! is_string($class) || ! in_array($class, self::CITATION_PARTS, true)) {
                throw UnmappableContent::notACitationPart(is_string($class) ? $class : gettype($class));
            }
        }

        return self::decodeWithin($value, self::CITATION_CLASSES);
    }

    /**
     * Rebuild one element of a message's `provider_tool_calls` list, the
     * other position the harness stores value objects at.
     *
     * The element must be exactly a {@see ProviderToolCall}, and nothing is
     * rebuilt inside it: its `data` is the provider's own content and comes
     * back as data. Any other class named there is refused, on write as on
     * read, before it is loaded. A value that is not a stored record (a call
     * core already flattened to an array) is data, as everywhere else.
     */
    public static function decodeProviderToolCall(mixed $value): mixed
    {
        return self::decodeWithin($value, self::PROVIDER_TOOL_CALL_CLASSES);
    }

    /**
     * @phpstan-assert-if-true array<array-key, mixed> $value
     */
    private static function isRecord(mixed $value): bool
    {
        return is_array($value) && array_key_exists(self::CLASS_KEY, $value);
    }

    /**
     * @param  list<class-string>|null  $only  the classes this position may hold; null for any eligible one
     */
    private static function decodeWithin(mixed $value, ?array $only): mixed
    {
        if (! self::isRecord($value)) {
            return $value;
        }

        $class = $value[self::CLASS_KEY];
        $stored = $value[self::PROPS_KEY] ?? [];
        /** @var array<string, mixed> $props */
        $props = $stored instanceof stdClass ? get_object_vars($stored) : (is_array($stored) ? $stored : []);

        // A narrowed position is checked by exact name first, so a class it
        // cannot hold is never even loaded.
        if ($only !== null && (! is_string($class) || ! in_array($class, $only, true))) {
            $named = is_string($class) ? $class : gettype($class);

            throw $only === self::PROVIDER_TOOL_CALL_CLASSES
                ? UnmappableContent::notAProviderToolCall($named)
                : UnmappableContent::notACitationPart($named);
        }

        if (! is_string($class) || ! self::isAllowed($class) || ! class_exists($class)) {
            throw UnmappableContent::unknownStoredClass(is_string($class) ? $class : gettype($class));
        }

        if (is_subclass_of($class, BackedEnum::class)) {
            /** @var class-string<BackedEnum> $class */
            $backing = $props['value'] ?? null;
            $case = is_int($backing) || is_string($backing) ? $class::tryFrom($backing) : null;

            return $case ?? throw UnmappableContent::unknownStoredClass($class);
        }

        // An enum with no backing value, an abstract class or an interface
        // has nothing to build from stored data: refused, never attempted.
        if (enum_exists($class) || ! (new ReflectionClass($class))->isInstantiable()) {
            throw UnmappableContent::unknownStoredClass($class);
        }

        return self::construct($class, $props, $only);
    }

    private static function isAllowed(string $class): bool
    {
        foreach (self::ALLOWED_NAMESPACES as $namespace) {
            if (str_starts_with($class, $namespace)) {
                return true;
            }
        }

        return self::isProviderValueObject($class);
    }

    /**
     * A value object shipped by one of Prism's own providers.
     *
     * Matched on shape — `Prism\Prism\Providers\<Name>\ValueObjects\<Class>`
     * — so a provider or handler class cannot slip through. `Gemini\Gemini`
     * and `Gemini\Handlers\Text` do not match; `Gemini\ValueObjects     * MessagePartWithSearchGroundings` does.
     *
     * The `<Name>` segment is bounded to a single identifier deliberately: a
     * looser pattern would let a nested `ValueObjects` anywhere under
     * Providers qualify, which is a wider door than this needs to open.
     */
    private static function isProviderValueObject(string $class): bool
    {
        $prefix = 'Prism\\Prism\\Providers\\';

        if (! str_starts_with($class, $prefix)) {
            return false;
        }

        // Exactly <Name>\\ValueObjects\\<Class> after the prefix. Written as
        // segment comparison rather than a pattern: the same rule as a regex,
        // without three layers of backslash escaping between the source and
        // the matcher, where a lost backslash reads as a Unicode property
        // escape and silently matches nothing.
        $segments = explode('\\', substr($class, strlen($prefix)));

        return count($segments) === 3 && $segments[1] === 'ValueObjects';
    }

    /**
     * @param  class-string  $class
     * @param  array<string, mixed>  $props
     * @param  list<class-string>|null  $only
     */
    private static function construct(string $class, array $props, ?array $only): object
    {
        $reflection = new ReflectionClass($class);
        $constructor = $reflection->getConstructor();

        if ($constructor === null) {
            return $reflection->newInstance();
        }

        $arguments = [];

        foreach ($constructor->getParameters() as $parameter) {
            $name = $parameter->getName();

            if (array_key_exists($name, $props)) {
                $arguments[$name] = self::property($class, $parameter, $props[$name], $only);

                continue;
            }

            if ($parameter->isDefaultValueAvailable()) {
                $arguments[$name] = $parameter->getDefaultValue();

                continue;
            }

            // A required parameter with nothing stored for it means the shape
            // changed under us. Say so rather than passing null and letting it
            // surface as a TypeError somewhere else entirely.
            $type = $parameter->getType();

            if ($type instanceof ReflectionNamedType && $type->allowsNull()) {
                $arguments[$name] = null;

                continue;
            }

            throw UnmappableContent::missingStoredProperty($class, $name);
        }

        // A stored value of the wrong type is a malformed record, refused
        // here rather than surfacing as a TypeError on the next send.
        try {
            return $reflection->newInstanceArgs(array_values($arguments));
        } catch (TypeError) {
            throw UnmappableContent::malformedStoredRecord($class);
        }
    }

    /**
     * A stored property, read by the position the class gives it: a value
     * object where the parameter is typed as a class or enum, each element of
     * a declared list of value objects, and data everywhere else.
     *
     * @param  class-string  $class
     * @param  list<class-string>|null  $only
     */
    private static function property(string $class, ReflectionParameter $parameter, mixed $value, ?array $only): mixed
    {
        $type = $parameter->getType();
        if ($type instanceof ReflectionNamedType && ! $type->isBuiltin()) {
            // A narrowed position holds only the type the parameter declares.
            if ($only !== null && self::isRecord($value) && $value[self::CLASS_KEY] !== $type->getName()) {
                throw UnmappableContent::malformedStoredRecord($class);
            }

            return self::decodeWithin($value, $only);
        }
        $element = self::LIST_ELEMENTS[$class][$parameter->getName()] ?? null;
        if ($element !== null) {
            if (! is_array($value) || ! array_is_list($value)) {
                throw UnmappableContent::malformedStoredRecord($class);
            }

            return array_map(static function (mixed $item) use ($class, $element, $only): mixed {
                if (! self::isRecord($item) || $item[self::CLASS_KEY] !== $element) {
                    throw UnmappableContent::malformedStoredRecord($class);
                }

                return self::decodeWithin($item, $only);
            }, $value);
        }

        return $value;
    }
}
