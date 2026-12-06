<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * « Une porte par geste » (lot 6, § 6.1.2): the entities of an exam are made by its doors alone - the
 * session and its candidates by ExamSessions, a line of the journal by ExamJournal, which the doors call.
 * Read token by token: a comment or a string is no finding.
 */
final class ExamDoorsTest extends TestCase
{
    /** @var array<string, list<string>> entity => the files that may make one */
    private const array DOORS = [
        'ExamSession' => ['Service/Exam/ExamSessions.php'],
        'ExamCandidate' => ['Service/Exam/ExamSessions.php'],
        'ExamSuspension' => ['Service/Exam/ExamSessions.php'],
        'ExamExtension' => ['Service/Exam/ExamSessions.php'],
        'ExamEvent' => ['Service/Exam/ExamJournal.php'],
    ];

    public function testOnlyTheExamsDoorsMakeItsEntities(): void
    {
        $root = \dirname(__DIR__, 2).'/src';
        $offenders = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof \SplFileInfo || 'php' !== $file->getExtension()) {
                continue;
            }
            $relative = substr($file->getPathname(), \strlen($root) + 1);
            $source = file_get_contents($file->getPathname());
            self::assertIsString($source);
            $tokens = array_values(array_filter(token_get_all($source), static fn (array|string $token): bool => !\is_array($token) || !\in_array($token[0], [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true)));
            foreach ($tokens as $i => $token) {
                if (!\is_array($token) || \T_NEW !== $token[0]) {
                    continue;
                }
                $class = $tokens[$i + 1] ?? null;
                $name = \is_array($class) ? basename(str_replace('\\', '/', $class[1])) : '';
                if (\array_key_exists($name, self::DOORS) && !\in_array($relative, self::DOORS[$name], true)) {
                    $offenders[] = $relative.':'.$token[2].' new '.$name;
                }
            }
        }

        self::assertSame([], $offenders, 'Les entités d’une épreuve se créent par ses portes seules.');
    }
}
