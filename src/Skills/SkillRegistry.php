<?php

declare(strict_types=1);

namespace Prism\Harness\Skills;

use InvalidArgumentException;
use Prism\Harness\Support\RunHooks;
use Prism\Prism\Tool;

final readonly class SkillRegistry
{
    public function __construct(private string $root) {}

    /** @param list<string> $names */
    public function augmentPrompt(string $systemPrompt, array $names): string
    {
        $sections = [];
        foreach ($names as $name) {
            $sections[] = sprintf("<skill name=\"%s\">\n%s\n</skill>", $name, $this->read($name, 'SKILL.md'));
        }

        if ($sections === []) {
            return $systemPrompt;
        }

        return trim($systemPrompt."\n\nThe following Harness-owned skills are available. Follow their routing instructions and use skill_read for referenced files. Do not copy skill files into the project workspace.\n\n".implode("\n\n", $sections));
    }

    public function read(string $name, string $path): string
    {
        if (preg_match('/^[a-z0-9][a-z0-9_-]*$/', $name) !== 1) {
            throw new InvalidArgumentException('Skill name is invalid.');
        }

        $relative = str_replace('\\', '/', trim($path));
        if ($relative === '' || str_starts_with($relative, '/') || preg_match('#(^|/)\.\.(/|$)#', $relative) === 1) {
            throw new InvalidArgumentException('Skill path must stay inside the registered skill.');
        }

        $skillRoot = realpath($this->root.DIRECTORY_SEPARATOR.$name);
        $file = realpath($this->root.DIRECTORY_SEPARATOR.$name.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative));
        if ($skillRoot === false || $file === false || ! is_file($file) || ! str_starts_with($file, $skillRoot.DIRECTORY_SEPARATOR)) {
            throw new InvalidArgumentException(sprintf('Skill resource [%s/%s] was not found.', $name, $relative));
        }

        $contents = file_get_contents($file);
        if ($contents === false) {
            throw new \RuntimeException(sprintf('Skill resource [%s/%s] could not be read.', $name, $relative));
        }

        return $contents;
    }

    /**
     * The tools a skill declares in its SKILL.md front matter (G-391.4):
     *
     *     ---
     *     tools: [search, weather]
     *     ---
     *
     * or a block list (`tools:` then `  - search` lines). A DECLARATION,
     * never a grant: a declared tool reaches a run only when the run was
     * already authorised to offer it (see the README, "Skills that bring
     * tools"). Parsed by the same rules in every port: the front matter is
     * the lines between a first line `---` and the next `---`; items are
     * split on `,` (inline) or one per `-` line, stripped of ASCII spaces and
     * tabs only, and unquoted once. A name that is not EXACTLY a tool name
     * ({@see self::TOOL_NAME}) is dropped, never normalised, so a padded or
     * look-alike name can never stand for a real tool.
     *
     * @return list<string>
     */
    public function declaredTools(string $name): array
    {
        try {
            $contents = $this->read($name, 'SKILL.md');
        } catch (\Throwable) {
            return [];
        }

        return self::parseDeclaredTools($contents);
    }

    /** The exact form a declared tool name must have: the tool policy's name rule. */
    public const TOOL_NAME = '/\A[A-Za-z0-9_][A-Za-z0-9_.:-]{0,127}\z/';

    /**
     * @internal Pure, so the cross-language corpus drives it.
     *
     * @return list<string>
     */
    public static function parseDeclaredTools(string $contents): array
    {
        $lines = explode("\n", $contents);
        if (self::line($lines[0]) !== '---') {
            return [];
        }
        $items = null;
        $block = false;
        for ($i = 1, $count = count($lines); $i < $count; $i++) {
            $line = self::line($lines[$i]);
            if ($line === '---') {
                break;
            }
            if ($block) {
                if (preg_match('/\A[ \t]+-(.*)\z/', $line, $match) === 1) {
                    $items[] = $match[1];

                    continue;
                }
                $block = false;
            }
            if ($items === null && str_starts_with($line, 'tools:')) {
                $rest = self::strip(substr($line, 6));
                if ($rest === '') {
                    $items = [];
                    $block = true;
                } elseif (str_starts_with($rest, '[') && str_ends_with($rest, ']')) {
                    $items = explode(',', substr($rest, 1, -1));
                } else {
                    $items = [];
                }
            }
        }
        if ($i >= count($lines)) {
            // No closing `---`: not front matter.
            return [];
        }
        $names = [];
        foreach ($items ?? [] as $item) {
            $item = self::unquote(self::strip($item));
            if ($item !== '' && preg_match(self::TOOL_NAME, $item) === 1 && ! in_array($item, $names, true)) {
                $names[] = $item;
            }
        }

        return $names;
    }

    /** A line without its one trailing carriage return. */
    private static function line(string $line): string
    {
        return str_ends_with($line, "\r") ? substr($line, 0, -1) : $line;
    }

    /** Stripped of ASCII spaces and tabs only: the syntax around a name, never the name. */
    private static function strip(string $value): string
    {
        return trim($value, " \t");
    }

    private static function unquote(string $value): string
    {
        $length = strlen($value);
        if ($length >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[$length - 1] === $value[0]) {
            return substr($value, 1, -1);
        }

        return $value;
    }

    /** @param list<string>|null $allowedSkills */
    public function readerTool(?array $allowedSkills = null): Tool
    {
        return (new Tool)->as('skill_read')->for('Read a referenced file from a Harness-owned skill. Skill resources are capabilities, not project files.')
            ->withStringParameter('skill', 'Registered skill name.')
            ->withStringParameter('path', 'Path relative to that skill root, such as remotion-create/REFERENCE.md.')
            ->using(function (string $skill, string $path) use ($allowedSkills): string {
                if ($allowedSkills !== null && ! in_array($skill, $allowedSkills, true)) {
                    throw new InvalidArgumentException('This skill is not available in the active agent mode.');
                }

                $contents = $this->read($skill, $path);
                // Read: the tools this skill declares may enter the run's
                // offer at its next step, if the run was authorised for them
                // when it started (G-391.4).
                RunHooks::skillRead($skill);

                return $contents;
            });
    }
}
