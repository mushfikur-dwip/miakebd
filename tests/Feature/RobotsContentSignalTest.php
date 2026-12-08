<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * robots.txt states the site's content signals explicitly: search, AI input
 * and AI training are all welcome, in every group, so no crawler has to guess.
 */
class RobotsContentSignalTest extends TestCase
{
    private const SIGNAL = 'Content-Signal: search=yes, ai-input=yes, ai-train=yes';

    public function test_every_robots_group_carries_the_content_signal(): void
    {
        $lines  = array_map('rtrim', file(public_path('robots.txt')));
        $groups = 0;

        foreach ($lines as $index => $line) {
            if (!preg_match('/^User-agent:/i', $line)) {
                continue;
            }
            $groups++;
            $next = null;
            for ($i = $index + 1; $i < count($lines); $i++) {
                if ($lines[$i] !== '' && !str_starts_with($lines[$i], '#')) {
                    $next = $lines[$i];
                    break;
                }
            }
            $this->assertSame(self::SIGNAL, $next, 'group at line ' . ($index + 1) . ' (' . $line . ')');
        }

        $this->assertGreaterThanOrEqual(16, $groups, 'the named crawler groups are still there');
        $this->assertStringContainsString('ai-input', implode("\n", array_filter($lines, fn ($line) => str_starts_with($line, '#'))), 'the policy is explained in a comment');
    }
}
