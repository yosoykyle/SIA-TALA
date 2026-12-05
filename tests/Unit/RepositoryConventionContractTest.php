<?php

namespace Tests\Unit;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\TestCase;

final class RepositoryConventionContractTest extends TestCase
{
    public function test_boost_agents_and_pointer_docs_stay_unbloated(): void
    {
        $boostConfig = json_decode((string) file_get_contents(base_path('boost.json')), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(
            ['antigravity', 'claude_code', 'opencode', 'codex'],
            $boostConfig['agents'] ?? [],
            'boost.json should only target active agents (antigravity, claude_code, opencode, codex).',
        );

        $this->assertNotContains(
            'laravel-filament',
            $boostConfig['skills'] ?? [],
            'Use official filament-development instead of the overlapping laravel-filament skill.',
        );

        foreach (['CLAUDE.md', 'GEMINI.md'] as $pointerFile) {
            $contents = (string) file_get_contents(base_path($pointerFile));

            $this->assertStringNotContainsString(
                '<laravel-boost-guidelines>',
                $contents,
                "{$pointerFile} should stay a lightweight pointer to AGENTS.md without duplicating Boost guidelines.",
            );
        }

        $this->assertDirectoryDoesNotExist(base_path('.github/skills'));
    }

    public function test_spa_redirects_do_not_force_navigate_across_print_download_or_auth_boundaries(): void
    {
        $violations = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(app_path('Filament')),
        );

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $lines = file($file->getPathname(), FILE_IGNORE_NEW_LINES) ?: [];

            foreach ($lines as $index => $line) {
                if (! str_contains($line, 'navigate: true')) {
                    continue;
                }

                if (preg_match('/\b(logout|login|print|download|pdf|export)\b/i', $line) === 1) {
                    $relativePath = str_replace(base_path().DIRECTORY_SEPARATOR, '', $file->getPathname());
                    $violations[] = sprintf('%s:%d: %s', $relativePath, $index + 1, trim($line));
                }
            }
        }

        $this->assertSame(
            [],
            $violations,
            "Do not force navigate: true across auth, print, or download boundaries:\n".implode("\n", $violations),
        );
    }
}
