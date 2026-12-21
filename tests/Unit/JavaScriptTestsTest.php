<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Runs the dependency-free browser-script tests in tests/js (node:test) as part of the PHP suite.
 */
class JavaScriptTestsTest extends TestCase
{
    public function test_browser_script_tests_pass(): void
    {
        $node = (new ExecutableFinder)->find('node');

        if ($node === null) {
            $this->markTestSkipped('Node.js is not installed; run `node --test "tests/js/*.test.mjs"` where it is.');
        }

        $root = dirname(__DIR__, 2);
        $process = new Process([$node, '--test', ...glob($root.'/tests/js/*.test.mjs')], $root, null, null, 60);
        $process->run();

        $this->assertTrue($process->isSuccessful(), $process->getOutput().$process->getErrorOutput());
    }
}
