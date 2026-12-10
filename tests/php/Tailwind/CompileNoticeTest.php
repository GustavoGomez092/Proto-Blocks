<?php

declare(strict_types=1);

namespace ProtoBlocks\Tests\Tailwind;

use PHPUnit\Framework\TestCase;
use ProtoBlocks\Tailwind\BinaryManager;
use ProtoBlocks\Tailwind\CompileNotice;

/**
 * When Tailwind compiles are blocked, administrators are told on every admin
 * screen, not only on the Tailwind screen. Before this, a refused binary in
 * on-reload mode backed off and retried silently while the site kept serving
 * old CSS.
 */
final class CompileNoticeTest extends TestCase
{
    public function test_an_unverified_binary_is_reported(): void
    {
        $problem = CompileNotice::problem('cli', BinaryManager::TRUST_UNVERIFIED, null);

        $this->assertNotNull($problem);
        $this->assertStringContainsString('no recorded checksum', $problem);
    }

    public function test_a_tampered_binary_is_reported(): void
    {
        $problem = CompileNotice::problem('cli', BinaryManager::TRUST_MISMATCH, null);

        $this->assertNotNull($problem);
        $this->assertStringContainsString('does not match', $problem);
    }

    public function test_the_last_failed_compile_is_reported(): void
    {
        $problem = CompileNotice::problem('cli', BinaryManager::TRUST_TRUSTED, ['message' => 'Tailwind compilation failed', 'time' => 1]);

        $this->assertSame('Tailwind compilation failed', $problem);
    }

    public function test_the_binary_state_outranks_an_older_failure(): void
    {
        $problem = CompileNotice::problem('cli', BinaryManager::TRUST_UNVERIFIED, ['message' => 'older', 'time' => 1]);

        $this->assertStringContainsString('no recorded checksum', (string) $problem);
    }

    public function test_nothing_is_reported_when_compiles_work(): void
    {
        $this->assertNull(CompileNotice::problem('cli', BinaryManager::TRUST_TRUSTED, null));
        $this->assertNull(CompileNotice::problem('cli', BinaryManager::TRUST_TRUSTED, false));
        $this->assertNull(CompileNotice::problem('cli', BinaryManager::TRUST_TRUSTED, ['message' => '  ']));
    }

    public function test_the_browser_engine_is_never_blamed_for_the_binary(): void
    {
        // The browser engine never runs the binary, and a failure recorded
        // while the CLI was in use says nothing about it.
        $this->assertNull(CompileNotice::problem('browser', BinaryManager::TRUST_UNVERIFIED, ['message' => 'old CLI failure']));
    }
}
