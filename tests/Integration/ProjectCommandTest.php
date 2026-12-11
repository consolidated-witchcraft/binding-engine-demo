<?php

declare(strict_types=1);

use ConsolidatedWitchcraft\BindingEngine\Conflicts\Exceptions\InvalidConflictRuleConfigurationException;
use ConsolidatedWitchcraft\BindingEngine\Demo\Command\ProjectCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @return array<string, mixed>
 */
function serializedDemoOutput(CommandTester $tester): array
{
    $display = $tester->getDisplay();
    $outputStart = strpos($display, 'Serialized Output');
    expect($outputStart)->not->toBeFalse();
    $jsonStart = strpos($display, '{', $outputStart);

    expect($jsonStart)->not->toBeFalse();

    return json_decode(substr($display, $jsonStart), true, flags: JSON_THROW_ON_ERROR);
}

function demoExample(string $filename): string
{
    return dirname(__DIR__, 2) . '/examples/' . $filename;
}

it('detects competing claims and preserves their provenance without resolving them', function (): void {
    $tester = (new CommandTester(command: new ProjectCommand()))->setInputs(inputs: ['']);

    $status = $tester->execute(input: [
        '--legacy' => true,
        'document' => demoExample('conflicting-document.md'),
        'vocabulary' => demoExample('vocabulary.json'),
        'conflictRules' => demoExample('conflict-rules.json'),
    ]);

    expect($status)->toBe(Command::SUCCESS);
    $payload = serializedDemoOutput($tester);
    expect($payload['projections'])->toHaveCount(3);
    expect($payload['conflicts'])->toHaveCount(1);
    $conflict = $payload['conflicts'][0];
    expect($conflict['conflictType'])->toBe('relationship_conflict');
    expect($conflict['severity'])->toBe('manual_resolution_required');
    expect($conflict['subjectKey'])->toBe('relationship:born_in:subject:jane-austen');
    expect($conflict['field'])->toBe('object');
    expect(array_column($conflict['candidates'], 'value'))
        ->toEqualCanonicalizing(['steventon-hampshire', 'bath']);

    $source = file_get_contents(demoExample('conflicting-document.md'));
    foreach ($conflict['candidates'] as $candidate) {
        $matches = array_values(array_filter(
            $payload['projections'],
            static fn (array $projection): bool => $projection['projectionKey'] === $candidate['projectionKey'],
        ));
        expect($matches)->toHaveCount(1);
        expect($matches[0]['object'])->toBe($candidate['value']);
        $assertion = $matches[0]['originatingAssertion'];
        expect($assertion['sourceContext'])->toBe([
            'sourceId' => 'demo',
            'documentId' => 'conflicting-document.md',
            'revisionId' => 'demo-revision',
            'vocabularyIdentifier' => 'test-vocabulary',
            'vocabularyVersion' => '0.2.0',
        ]);
        $span = $assertion['sourceSpan'];
        expect(substr($source, $span['start'], $span['end'] - $span['start']))->toBe($assertion['raw']);
    }
});

it('keeps conflict detection optional', function (): void {
    $tester = (new CommandTester(command: new ProjectCommand()))->setInputs(inputs: ['']);

    $status = $tester->execute(input: [
        '--legacy' => true,
        'document' => demoExample('conflicting-document.md'),
        'vocabulary' => demoExample('vocabulary.json'),
    ]);

    expect($status)->toBe(Command::SUCCESS);
    expect(serializedDemoOutput($tester))->not->toHaveKey('conflicts');
});

it('reports no conflicts for the original example under the birthplace rule', function (): void {
    $tester = (new CommandTester(command: new ProjectCommand()))->setInputs(inputs: ['']);

    $status = $tester->execute(input: [
        '--legacy' => true,
        'document' => demoExample('document.md'),
        'vocabulary' => demoExample('vocabulary.json'),
        'conflictRules' => demoExample('conflict-rules.json'),
    ]);

    expect($status)->toBe(Command::SUCCESS);
    expect(serializedDemoOutput($tester)['conflicts'])->toBe([]);
});

it('serializes identical inputs deterministically', function (): void {
    $arguments = [
        '--legacy' => true,
        'document' => demoExample('conflicting-document.md'),
        'vocabulary' => demoExample('vocabulary.json'),
        'conflictRules' => demoExample('conflict-rules.json'),
    ];
    $first = (new CommandTester(command: new ProjectCommand()))->setInputs(inputs: ['']);
    $second = (new CommandTester(command: new ProjectCommand()))->setInputs(inputs: ['']);

    $first->execute(input: $arguments);
    $second->execute(input: $arguments);

    expect(serializedDemoOutput($first))->toBe(serializedDemoOutput($second));
});

it('rejects a missing conflict rules file', function (): void {
    $tester = (new CommandTester(command: new ProjectCommand()))->setInputs(inputs: ['']);

    $status = $tester->execute(input: [
        '--legacy' => true,
        'document' => demoExample('conflicting-document.md'),
        'vocabulary' => demoExample('vocabulary.json'),
        'conflictRules' => demoExample('missing-rules.json'),
    ]);

    expect($status)->toBe(Command::FAILURE);
    expect($tester->getDisplay())->toContain('Conflict rules file not found:');
});

it('rejects malformed conflict rule JSON', function (): void {
    $tester = (new CommandTester(command: new ProjectCommand()))->setInputs(inputs: ['']);

    expect(fn () => $tester->execute(input: [
        '--legacy' => true,
        'document' => demoExample('conflicting-document.md'),
        'vocabulary' => demoExample('vocabulary.json'),
        'conflictRules' => demoExample('conflicting-document.md'),
    ]))->toThrow(InvalidConflictRuleConfigurationException::class);
});

it('displays the source and prompts for Enter before processing it', function (): void {
    $tester = (new CommandTester(command: new ProjectCommand()))->setInputs(inputs: ['']);
    $source = file_get_contents(demoExample('conflicting-document.md'));

    $status = $tester->execute(input: [
        '--legacy' => true,
        'document' => demoExample('conflicting-document.md'),
        'vocabulary' => demoExample('vocabulary.json'),
        'conflictRules' => demoExample('conflict-rules.json'),
    ]);

    expect($status)->toBe(Command::SUCCESS);
    $display = $tester->getDisplay();
    expect($display)->toContain($source);
    $sourcePosition = strpos($display, $source);
    $promptPosition = strpos($display, 'Press Enter to continue');
    $processingPosition = strpos($display, 'Loading vocabulary');
    expect($sourcePosition)->not->toBeFalse();
    expect($promptPosition)->not->toBeFalse()->toBeGreaterThan($sourcePosition);
    expect($processingPosition)->not->toBeFalse()->toBeGreaterThan($promptPosition);
    expect(serializedDemoOutput($tester)['conflicts'])->toHaveCount(1);
});

it('displays the source without waiting in non-interactive mode', function (): void {
    $tester = new CommandTester(command: new ProjectCommand());

    $status = $tester->execute(input: [
        '--legacy' => true,
        'document' => demoExample('conflicting-document.md'),
        'vocabulary' => demoExample('vocabulary.json'),
    ], options: ['interactive' => false]);

    expect($status)->toBe(Command::SUCCESS);
    expect($tester->getDisplay())
        ->toContain(file_get_contents(demoExample('conflicting-document.md')))
        ->not->toContain('Press Enter to continue');
    expect(serializedDemoOutput($tester)['projections'])->toHaveCount(3);
});

it('writes a portable dataset with resolvable claim evidence to stdout', function (): void {
    $tester = new CommandTester(command: new ProjectCommand());
    $arguments = [
        'document' => demoExample('conflicting-document.md'),
        'vocabulary' => demoExample('vocabulary.json'),
        'conflictRules' => demoExample('conflict-rules.json'),
    ];

    expect($tester->execute($arguments, ['capture_stderr_separately' => true]))->toBe(Command::SUCCESS);
    expect($tester->getErrorOutput())->toContain('Detected 1 conflict(s).');
    $json = $tester->getDisplay();
    $dataset = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    expect($dataset['schemaVersion'])->toBe('1.0');
    expect($dataset['claims'])->toHaveCount(3);
    expect($dataset['conflicts'])->toHaveCount(1);
    expect($dataset['resolutions'])->toBe([]);
    $conflict = $dataset['conflicts'][0];
    expect($conflict['type'])->toBe('relationship_conflict');
    expect($conflict['field'])->toBe('object');
    expect(array_column($conflict['candidates'], 'value'))->toEqualCanonicalizing(['steventon-hampshire', 'bath']);
    $claims = array_column($dataset['claims'], null, 'id');
    $groups = array_column($dataset['claimGroups'], 'claimIds', 'key');
    expect($groups[$conflict['groupKey']])->toEqualCanonicalizing(array_column($conflict['candidates'], 'claimId'));

    $source = file_get_contents(demoExample('conflicting-document.md'));
    foreach ($conflict['candidates'] as $candidate) {
        $claim = $claims[$candidate['claimId']];
        expect($claim['value'])->toBe($candidate['value']);
        expect($claim['projection']['object'])->toBe($candidate['value']);
        $assertion = $claim['projection']['originatingAssertion'];
        expect($assertion['sourceContext'])->toEqual([
            'sourceId' => 'demo',
            'documentId' => 'conflicting-document.md',
            'revisionId' => 'demo-revision',
            'vocabularyIdentifier' => 'test-vocabulary',
            'vocabularyVersion' => '0.2.0',
        ]);
        $span = $assertion['sourceSpan'];
        expect(substr($source, $span['start'], $span['end'] - $span['start']))->toBe($assertion['raw']);
    }

    expect($tester->execute($arguments))->toBe(Command::SUCCESS);
    expect($tester->getDisplay())->toBe($json);
    unset($arguments['conflictRules']);
    expect($tester->execute($arguments))->toBe(Command::SUCCESS);
    $withoutRules = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
    expect($withoutRules['claims'])->toBe($dataset['claims']);
    expect($withoutRules['conflicts'])->toBe([]);
});

it('reports vocabulary failures on stderr without writing a partial dataset', function (): void {
    $tester = new CommandTester(command: new ProjectCommand());
    $document = tempnam(sys_get_temp_dir(), 'binding-engine-demo-');
    expect($document)->not->toBeFalse();

    try {
        file_put_contents($document, '@unknown[example]');
        expect($tester->execute([
            'document' => $document,
            'vocabulary' => demoExample('vocabulary.json'),
        ], ['capture_stderr_separately' => true]))->toBe(Command::FAILURE);
        expect($tester->getDisplay())->toBe('');
        expect($tester->getErrorOutput())->toContain('Document failed vocabulary validation.');
    } finally {
        unlink($document);
    }
});
