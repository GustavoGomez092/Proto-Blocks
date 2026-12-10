<?php
/**
 * Admin notice: Tailwind CSS is not being compiled.
 *
 * A refused binary or a failing compile used to show only on the Tailwind
 * screen. In on-reload mode the compile backed off and retried quietly, so a
 * site could serve weeks-old CSS while new utility classes did nothing, and
 * nobody looking at the site or the editor would know why. This puts the
 * reason on every admin screen, for administrators, until it is fixed.
 *
 * @package ProtoBlocks
 */

declare(strict_types=1);

namespace ProtoBlocks\Tailwind;

use ProtoBlocks\Admin\AdminPage;

final class CompileNotice
{
    /**
     * The reason compiles are blocked, or null when nothing is in the way.
     *
     * Pure, so it can be tested without WordPress. Only the CLI engine is
     * considered: the browser engine never runs the binary, and a failure
     * recorded while the CLI was in use says nothing about it.
     *
     * @param string     $engine     'cli' or 'browser'.
     * @param string     $trustState One of the BinaryManager::TRUST_* values.
     * @param mixed      $lastError  The stored last error ({message, time}) or null.
     */
    public static function problem(string $engine, string $trustState, $lastError): ?string
    {
        if ($engine !== 'cli') {
            return null;
        }

        if (in_array($trustState, [BinaryManager::TRUST_UNVERIFIED, BinaryManager::TRUST_MISMATCH], true)) {
            return Compiler::untrustedBinaryMessage($trustState);
        }

        if (is_array($lastError) && is_string($lastError['message'] ?? null) && trim($lastError['message']) !== '') {
            return trim($lastError['message']);
        }

        return null;
    }

    /** Hooked to `admin_notices`. */
    public static function render(): void
    {
        if (!\current_user_can('manage_options')) {
            return;
        }

        // The Tailwind screen already shows the same state in full.
        if (function_exists('get_current_screen')) {
            $screen = \get_current_screen();
            $id = is_object($screen) && is_string($screen->id ?? null) ? $screen->id : '';
            if (str_contains($id, AdminPage::SLUG . '-settings')) {
                return;
            }
        }

        $problem = Manager::getInstance()->getCompileProblem();
        if ($problem === null) {
            return;
        }

        printf(
            '<div class="notice notice-error"><p><strong>%1$s</strong> %2$s</p><p>%3$s <a href="%4$s">%5$s</a></p></div>',
            \esc_html__('Proto-Blocks: Tailwind CSS is not being compiled.', 'proto-blocks'),
            \esc_html__('Styles from new or changed Tailwind classes will not appear until this is fixed.', 'proto-blocks'),
            \esc_html($problem),
            \esc_url(\admin_url('admin.php?page=' . AdminPage::SLUG . '-settings')),
            \esc_html__('Open Tailwind settings', 'proto-blocks')
        );
    }
}
