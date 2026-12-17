<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

use BackedEnum;
use Prism\Harness\Exceptions\UnmappableContent;
use Prism\Prism\Providers\Anthropic\ValueObjects\LegacyAnthropicMessagePartWithCitations;
use Prism\Prism\Providers\Gemini\ValueObjects\MessagePartWithSearchGroundings;
use Prism\Prism\ValueObjects\MessagePartWithCitations;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use stdClass;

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
     * The array properties that hold a list of value objects, by class. Each
     * element of these is rebuilt; every other array property is data.
     *
     * @var array<class-string, list<string>>
     */
    private const OBJECT_LISTS = [
        MessagePartWithCitations::class => ['citations'],
        LegacyAnthropicMessagePartWithCitations::class => ['citations'],
        MessagePartWithSearchGroundings::class => ['groundings'],
    ];

    /**
     * Encode a value for storage, descending into arrays and objects.
     */
    public static function encode(mixed $value): mixed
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
            throw UnmappableContent::unserialisableValue('a number that is not finite');
        }
        if (is_resource($value) || gettype($value) === 'resource (closed)') {
            throw UnmappableContent::unserialisableValue('a resource');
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
     * or a list of value objects the class declares ({@see self::OBJECT_LISTS}),
     * is read as one. Everything else, a provider's own content above all, is
     * data and comes back byte for byte, whatever keys it holds.
     */
    public static function decode(mixed $value): mixed
    {
        if (! is_array($value) || ! array_key_exists(self::CLASS_KEY, $value)) {
            return $value;
        }

        $class = $value[self::CLASS_KEY];
        $stored = $value[self::PROPS_KEY] ?? [];
        /** @var array<string, mixed> $props */
        $props = $stored instanceof stdClass ? get_object_vars($stored) : (is_array($stored) ? $stored : []);

        if (! is_string($class) || ! self::isAllowed($class) || ! class_exists($class)) {
            throw UnmappableContent::unknownStoredClass(is_string($class) ? $class : gettype($class));
        }

        if (is_subclass_of($class, BackedEnum::class)) {
            /** @var class-string<BackedEnum> $class */
            $case = $class::tryFrom($props['value'] ?? '');

            return $case ?? throw UnmappableContent::unknownStoredClass($class);
        }

        return self::construct($class, $props);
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
     */
    private static function construct(string $class, array $props): object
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
                $arguments[$name] = self::property($class, $parameter, $props[$name]);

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

        return $reflection->newInstanceArgs(array_values($arguments));
    }

    /**
     * A stored property, read by the position the class gives it: a value
     * object where the parameter is typed as a class or enum, each element of
     * a declared list of value objects, and data everywhere else.
     *
     * @param  class-string  $class
     */
    private static function property(string $class, ReflectionParameter $parameter, mixed $value): mixed
    {
        $type = $parameter->getType();
        if ($type instanceof ReflectionNamedType && ! $type->isBuiltin()) {
            return self::decode($value);
        }
        if (is_array($value) && array_is_list($value) && in_array($parameter->getName(), self::OBJECT_LISTS[$class] ?? [], true)) {
            return array_map(self::decode(...), $value);
        }

        return $value;
    }
}
