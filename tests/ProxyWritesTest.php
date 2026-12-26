<?php

declare(strict_types=1);

use Tests\Support\ProxyWrites;

it('finds no write through test() that the test case would never see, in any test file', function (): void {
    $found = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__, FilesystemIterator::SKIP_DOTS));
    $read = 0;
    foreach ($files as $file) {
        // This file holds the forms as text for the rows below.
        if ($file->getExtension() !== 'php' || $file->getPathname() === __FILE__) {
            continue;
        }
        $read++;
        foreach (ProxyWrites::in((string) file_get_contents($file->getPathname())) as $line) {
            $found[] = substr($file->getPathname(), strlen(__DIR__) + 1).':'.$line;
        }
    }

    expect($read)->toBeGreaterThan(100)
        ->and($found)->toBe([]);
});

it('finds a write through test() that the test case never sees', function (string $source): void {
    expect(ProxyWrites::in("<?php\n".$source))->toHaveCount(1);
})->with([
    'an append through a variable holding test()' => "\$test = test();\n\$test->ran[] = \$name;",
    'an offset through a variable holding test()' => "\$test = test();\n\$test->ran['pay'] = 1;",
    'an offset increment through a variable holding test()' => "\$test = test();\n\$test->ran['pay']++;",
    'a property of a property through a variable holding test()' => "\$test = test();\n\$test->seen->count = 1;",
    'an append through test() itself' => 'test()->requests[] = $request;',
    'an offset added to through test() itself' => "test()->counts['pay'] += 1;",
    'a property of a property through test() itself' => 'test()->seen->count = 1;',
    'unset of an offset through test() itself' => 'unset(test()->ran[0]);',
]);

it('leaves alone a write the test case does see', function (string $source): void {
    expect(ProxyWrites::in("<?php\n".$source))->toBe([]);
})->with([
    'the property set whole' => "\$test = test();\n\$test->ran = [...\$test->ran, \$name];",
    'the property counted up' => "\$test = test();\n\$test->ran++;",
    'a property set through test() itself' => 'test()->asks = true;',
    'an offset read through test()' => '$body = test()->requests[$before] ?? null;',
    'an offset compared through test()' => "\$same = test()->ran[0] === 'pay';",
    'an append on the test case itself' => '$this->requests[] = $request;',
    'an append on another variable' => "\$tests = [];\n\$tests[] = 1;",
]);
