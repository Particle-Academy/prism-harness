<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Exceptions;
use Prism\Harness\Skills\SkillRegistry;
use Prism\Prism\ValueObjects\ToolError;

it('ships Remotion as a Harness-owned skill with readable references', function (): void {
    $skills = app(SkillRegistry::class);

    expect($skills->read('remotion', 'SKILL.md'))->toContain('name: remotion-best-practices')
        ->and($skills->read('remotion', 'remotion-create/REFERENCE.md'))->toContain('Remotion');
});

it('refuses skill path traversal', function (): void {
    expect(fn (): string => app(SkillRegistry::class)->read('remotion', '../composer.json'))
        ->toThrow(InvalidArgumentException::class);
});

it('tells the model why a skill was not read, and does not report it', function (string $skill, string $path, string $why): void {
    Exceptions::fake();
    $told = app(SkillRegistry::class)->readerTool(['remotion', 'Remotion', 'absent'])->handle(skill: $skill, path: $path);

    expect($told)->toBeInstanceOf(ToolError::class)
        ->and($told->message)->toBe("Tool execution error: {$why} This error occurred during tool execution, not due to invalid parameters.");
    Exceptions::assertNothingReported();
})->with([
    'a skill of another mode' => ['other', 'SKILL.md', 'This skill is not available in the active agent mode.'],
    'a name in another form' => ['Remotion', 'SKILL.md', 'Skill name is invalid.'],
    'a path out of the skill' => ['remotion', '../composer.json', 'Skill path must stay inside the registered skill.'],
    'no such file' => ['remotion', 'absent.md', 'Skill resource [remotion/absent.md] was not found.'],
    'no such skill' => ['absent', 'SKILL.md', 'Skill resource [absent/SKILL.md] was not found.'],
]);
