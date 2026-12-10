<?php
/**
 * Tailwind Manager - Main orchestrator for Tailwind CSS integration
 *
 * @package ProtoBlocks
 */

declare(strict_types=1);

namespace ProtoBlocks\Tailwind;

use ProtoBlocks\Blocks\Discovery;

/**
 * Main Tailwind CSS manager singleton
 */
final class Manager
{
    /**
     * Singleton instance
     */
    private static ?Manager $instance = null;

    /**
     * Option name for Tailwind settings
     */
    public const OPTION_NAME = 'proto_blocks_tailwind';

    /**
     * Default settings
     */
    private const DEFAULT_SETTINGS = [
        'enabled' => false,
        'mode' => 'cached', // 'cached' or 'on_reload'
        'engine' => 'auto', // 'auto' (by environment), 'cli', or 'browser'
        'last_compiled' => null,
        'content_hash' => null,
        'theme_config' => '',
        'cli_version' => null,
        'cli_sha256' => null, // SHA-256 recorded when the CLI binary was downloaded; re-checked before every exec
        'disable_global_styles' => false, // Disable WordPress global styles
    ];

    /**
     * Transient set after a failed on-reload compile so a broken setup does
     * not re-run the binary (and a full block scan) on every admin request.
     */
    public const RELOAD_BACKOFF_TRANSIENT = 'proto_blocks_tw_compile_backoff';

    /**
     * Default back-off window in seconds.
     */
    public const RELOAD_BACKOFF_SECONDS = 60;

    /**
     * Option holding the last failed compile ({message, time}), cleared by the
     * next successful one. It is what lets a failure be seen outside the
     * Tailwind screen: before it, a refused binary in on-reload mode only
     * backed off and retried, and the site kept serving old CSS unnoticed.
     */
    public const LAST_ERROR_OPTION = 'proto_blocks_tw_last_error';

    /**
     * Services
     */
    private ?BinaryManager $binaryManager = null;
    private ?Scanner $scanner = null;
    private ?Compiler $compiler = null;
    private ?Cache $cache = null;
    private ?Scoper $scoper = null;
    private ?ConfigEditor $configEditor = null;

    /**
     * Block discovery instance
     */
    private ?Discovery $discovery = null;

    /**
     * Private constructor (singleton)
     */
    private function __construct()
    {
    }

    /**
     * Prevent cloning
     */
    private function __clone()
    {
    }

    /**
     * Get singleton instance
     */
    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * Initialize the Tailwind manager with dependencies
     */
    public function init(Discovery $discovery): void
    {
        $this->discovery = $discovery;
    }

    /**
     * Get settings
     *
     * @return array<string, mixed>
     */
    public function getSettings(): array
    {
        $settings = \get_option(self::OPTION_NAME, []);
        return array_merge(self::DEFAULT_SETTINGS, $settings);
    }

    /**
     * Update settings
     *
     * @param array<string, mixed> $settings
     */
    public function updateSettings(array $settings): bool
    {
        $current = \get_option(self::OPTION_NAME, []);
        $updated = array_merge($current, $settings);

        // update_option returns false if value unchanged, but that's still a "success" for our purposes
        \update_option(self::OPTION_NAME, $updated);

        // Always return true - if there was a real error, WordPress would handle it
        return true;
    }

    /**
     * Check if Tailwind is enabled
     */
    public function isEnabled(): bool
    {
        $settings = $this->getSettings();
        return !empty($settings['enabled']);
    }

    /**
     * Get compilation mode
     */
    public function getMode(): string
    {
        $settings = $this->getSettings();
        return $settings['mode'] ?? 'cached';
    }

    /**
     * Check if on-reload mode is active
     */
    public function isOnReloadMode(): bool
    {
        return $this->getMode() === 'on_reload';
    }

    /**
     * Enable Tailwind support
     */
    public function enable(): bool
    {
        return $this->updateSettings(['enabled' => true]);
    }

    /**
     * Disable Tailwind support
     */
    public function disable(): bool
    {
        return $this->updateSettings(['enabled' => false]);
    }

    /**
     * Set compilation mode
     */
    public function setMode(string $mode): bool
    {
        if (!in_array($mode, ['cached', 'on_reload'], true)) {
            return false;
        }
        return $this->updateSettings(['mode' => $mode]);
    }

    /**
     * Get the saved compile-engine preference ('auto' | 'cli' | 'browser').
     * 'auto' resolves to the environment default in getStatus().
     */
    public function getEngine(): string
    {
        $settings = $this->getSettings();
        $engine = $settings['engine'] ?? 'auto';
        return in_array($engine, ['auto', 'cli', 'browser'], true) ? $engine : 'auto';
    }

    /**
     * Set the compile-engine preference.
     */
    public function setEngine(string $engine): bool
    {
        if (!in_array($engine, ['auto', 'cli', 'browser'], true)) {
            return false;
        }
        return $this->updateSettings(['engine' => $engine]);
    }

    /**
     * Check if global styles should be disabled
     */
    public function shouldDisableGlobalStyles(): bool
    {
        $settings = $this->getSettings();
        return $this->isEnabled() && !empty($settings['disable_global_styles']);
    }

    /**
     * Set disable global styles option
     */
    public function setDisableGlobalStyles(bool $disable): bool
    {
        return $this->updateSettings(['disable_global_styles' => $disable]);
    }

    /**
     * Disable WordPress global styles (hooked to init)
     */
    public function maybeDisableGlobalStyles(): void
    {
        if (!$this->shouldDisableGlobalStyles()) {
            return;
        }

        // Remove global styles from frontend
        \remove_action('wp_enqueue_scripts', 'wp_enqueue_global_styles');
        \remove_action('wp_footer', 'wp_enqueue_global_styles', 1);
        \remove_action('wp_body_open', 'wp_global_styles_render_svg_filters');

        // Remove global styles from block editor
        \add_filter('block_editor_settings_all', [$this, 'filterEditorGlobalStyles'], 10, 2);

        // Remove inline global styles from editor
        \add_action('enqueue_block_editor_assets', [$this, 'dequeueEditorGlobalStyles'], 100);
    }

    /**
     * Filter editor settings to remove global styles
     *
     * @param array $settings Editor settings
     * @param \WP_Block_Editor_Context $context Editor context
     * @return array Modified settings
     */
    public function filterEditorGlobalStyles(array $settings, $context): array
    {
        // Remove the global styles from editor settings
        if (isset($settings['styles'])) {
            $settings['styles'] = array_filter($settings['styles'], function ($style) {
                // Keep styles that don't contain global-styles markers
                if (isset($style['css'])) {
                    // Filter out styles with wp-style- variables (global styles)
                    if (strpos($style['css'], '--wp--style--') !== false) {
                        return false;
                    }
                    if (strpos($style['css'], '--wp--preset--') !== false) {
                        return false;
                    }
                }
                return true;
            });
            // Re-index array
            $settings['styles'] = array_values($settings['styles']);
        }

        return $settings;
    }

    /**
     * Dequeue global styles in the editor
     */
    public function dequeueEditorGlobalStyles(): void
    {
        // Dequeue global styles in editor context
        \wp_dequeue_style('global-styles');
        \wp_dequeue_style('wp-block-library-theme');
    }

    /**
     * Compile Tailwind CSS
     *
     * @return array{success: bool, message: string, output?: string}
     */
    public function compile(): array
    {
        if (!$this->isEnabled()) {
            return [
                'success' => false,
                'message' => \__('Tailwind CSS support is not enabled.', 'proto-blocks'),
            ];
        }

        $compiler = $this->getCompiler();
        $result = $compiler->compile();

        if ($result['success']) {
            $this->updateSettings([
                'last_compiled' => time(),
                'content_hash' => $this->getScanner()->getContentHash(),
            ]);
            \delete_option(self::LAST_ERROR_OPTION);
        } else {
            \update_option(self::LAST_ERROR_OPTION, [
                'message' => (string) ($result['message'] ?? ''),
                'time' => time(),
            ], false);
        }

        return $result;
    }

    /**
     * Clear cache and optionally recompile
     */
    public function clearCache(bool $recompile = false): array
    {
        $this->getCache()->clear();
        // The compiled CSS is gone, so "last compiled" and its content hash no longer describe anything.
        $this->updateSettings(['last_compiled' => null, 'content_hash' => '']);

        if ($recompile && $this->isEnabled()) {
            return $this->compile();
        }

        return [
            'success' => true,
            'message' => \__('Cache cleared successfully.', 'proto-blocks'),
        ];
    }

    /**
     * Check if recompilation is needed
     */
    public function needsRecompilation(): bool
    {
        if (!$this->isEnabled()) {
            return false;
        }

        $settings = $this->getSettings();
        $currentHash = $this->getScanner()->getContentHash();

        // No previous compilation
        if (empty($settings['content_hash'])) {
            return true;
        }

        // Content has changed
        if ($settings['content_hash'] !== $currentHash) {
            return true;
        }

        // Cache file doesn't exist
        if (!$this->getCache()->exists()) {
            return true;
        }

        return false;
    }

    /**
     * Maybe compile on page load (for on-reload mode)
     */
    public function maybeCompileOnReload(): void
    {
        // Cheap option reads only until the caller is known to be an admin:
        // this hook runs on `init` for EVERY request, and getStatus() /
        // needsRecompilation() exec the binary and read every block template.
        if (!$this->isEnabled() || !$this->isOnReloadMode()) {
            return;
        }

        if (!self::isAdminPageView()) {
            return;
        }

        // Back off after a failure so a broken binary / unwritable cache does
        // not re-run exec() (and, when opted in, an npx run) on every request.
        if (\get_transient(self::RELOAD_BACKOFF_TRANSIENT)) {
            return;
        }

        // Server-side on-reload compilation is the CLI engine's job. When the
        // resolved engine is 'browser', regeneration happens in the admin
        // browser (see Assets::maybeEnqueueAutoCompiler) instead, so skip the
        // CLI path here — otherwise it would run (and fail) the binary on every
        // request despite the browser engine being selected.
        if (($this->getStatus()['engine'] ?? 'cli') !== 'cli') {
            return;
        }

        // Check if recompilation is needed
        if (!$this->needsRecompilation()) {
            return;
        }

        $result = $this->compile();
        if (empty($result['success'])) {
            $seconds = self::RELOAD_BACKOFF_SECONDS;
            if (function_exists('apply_filters')) {
                /**
                 * Filter how long (seconds) on-reload compilation pauses after a failure.
                 *
                 * @param int $seconds Default 60.
                 */
                $seconds = (int) \apply_filters('proto_blocks_tailwind_reload_backoff', $seconds);
            }
            \set_transient(self::RELOAD_BACKOFF_TRANSIENT, time(), max(1, $seconds));
        }
    }

    /**
     * Whether the current request is a page view by a site administrator.
     *
     * On-reload mode exists so an admin sees fresh CSS when they load a page
     * (admin screen or front end). Anonymous and low-privilege users, and the
     * background contexts (admin-ajax/heartbeat, REST, cron, WP-CLI) that an
     * admin session also fires, must never trigger a compile.
     */
    private static function isAdminPageView(): bool
    {
        if (!\is_user_logged_in() || !\current_user_can('manage_options')) {
            return false;
        }

        if (defined('WP_CLI') && \WP_CLI) {
            return false;
        }
        if (defined('REST_REQUEST') && \REST_REQUEST) {
            return false;
        }
        if (function_exists('wp_doing_ajax') && \wp_doing_ajax()) {
            return false;
        }
        if (function_exists('wp_doing_cron') && \wp_doing_cron()) {
            return false;
        }

        return true;
    }

    /**
     * Whether the server can run the Tailwind CLI (has shell access).
     */
    public function isShellAvailable(): bool
    {
        return $this->getBinaryManager()->isShellAvailable();
    }

    /**
     * Get status information
     *
     * @return array<string, mixed>
     */
    public function getStatus(): array
    {
        $settings = $this->getSettings();
        $cache = $this->getCache();
        $binaryManager = $this->getBinaryManager();

        // Resolve the binary state live on every call (the settings page calls
        // getStatus() on each load), reading the version once.
        $cliInstalled = $binaryManager->isInstalled();
        $cliTrustState = $cliInstalled ? $binaryManager->getTrustState() : BinaryManager::TRUST_MISSING;
        $cliTrusted = $cliTrustState === BinaryManager::TRUST_TRUSTED;
        // getVersion() execs the binary, so only a hash-verified file is probed.
        $cliVersion = $cliTrusted ? $binaryManager->getVersion() : null;
        $shellAvailable = $binaryManager->isShellAvailable();

        // Which compile engine to use. Resolution order (highest wins):
        //   1. proto_blocks_tailwind_engine filter
        //   2. PROTO_BLOCKS_TAILWIND_ENGINE constant (wp-config.php)
        //   3. the saved 'engine' setting (auto | cli | browser)
        //   4. environment auto: 'cli' when the server has shell access (the
        //      CLI path self-heals — it auto-downloads the binary if missing),
        //      'browser' otherwise.
        // Binary readiness for the CLI path is reported separately via
        // 'cli_functional'. 'engine_setting' exposes the saved preference so
        // the settings UI can show the chosen option vs the resolved engine.
        $engineSetting = $this->getEngine();
        $engine = $this->resolveEngine($shellAvailable);

        return [
            'enabled' => $this->isEnabled(),
            'mode' => $this->getMode(),
            'disable_global_styles' => !empty($settings['disable_global_styles']),
            'shell_available' => $shellAvailable,
            'engine' => $engine,
            'engine_setting' => $engineSetting,
            'cli_installed' => $cliInstalled,
            'cli_trusted' => $cliTrusted,
            'cli_trust_state' => $cliTrustState,
            'cli_functional' => $cliInstalled && $cliTrusted && $cliVersion !== null,
            'cli_version' => $cliVersion,
            'cache_exists' => $cache->exists(),
            'cache_size' => $cache->getSize(),
            'cache_url' => $cache->getUrl(),
            'last_compiled' => $settings['last_compiled'],
            'needs_recompilation' => $this->needsRecompilation(),
        ];
    }

    /**
     * The compile engine in effect: 'cli' or 'browser'.
     *
     * Resolution order (highest wins): the proto_blocks_tailwind_engine
     * filter, the PROTO_BLOCKS_TAILWIND_ENGINE constant, the saved setting,
     * then the environment ('cli' with shell access, 'browser' without).
     */
    public function resolveEngine(?bool $shellAvailable = null): string
    {
        $shellAvailable ??= $this->getBinaryManager()->isShellAvailable();

        $engineSetting = $this->getEngine();
        $engine = $engineSetting === 'auto'
            ? ($shellAvailable ? 'cli' : 'browser')
            : $engineSetting;
        if (defined('PROTO_BLOCKS_TAILWIND_ENGINE')) {
            $forced = (string) \PROTO_BLOCKS_TAILWIND_ENGINE;
            if (in_array($forced, ['cli', 'browser'], true)) {
                $engine = $forced;
            }
        }

        return (string) \apply_filters('proto_blocks_tailwind_engine', $engine, $shellAvailable);
    }

    /**
     * Why Tailwind CSS is not being compiled right now, or null when nothing
     * is in the way. Never executes the binary (only hashes it), so it is
     * cheap enough for an admin notice.
     */
    public function getCompileProblem(): ?string
    {
        if (!$this->isEnabled()) {
            return null;
        }

        $engine = $this->resolveEngine();
        $trustState = $engine === 'cli' && $this->getBinaryManager()->isInstalled()
            ? $this->getBinaryManager()->getTrustState()
            : BinaryManager::TRUST_MISSING;

        return CompileNotice::problem($engine, $trustState, \get_option(self::LAST_ERROR_OPTION, null));
    }

    // Service getters

    /**
     * Get BinaryManager instance
     */
    public function getBinaryManager(): BinaryManager
    {
        if ($this->binaryManager === null) {
            $this->binaryManager = new BinaryManager();
        }
        return $this->binaryManager;
    }

    /**
     * Get Scanner instance
     */
    public function getScanner(): Scanner
    {
        if ($this->scanner === null) {
            $this->scanner = new Scanner($this->discovery);
        }
        return $this->scanner;
    }

    /**
     * Get Compiler instance
     */
    public function getCompiler(): Compiler
    {
        if ($this->compiler === null) {
            $this->compiler = new Compiler(
                $this->getBinaryManager(),
                $this->getScanner(),
                $this->getCache(),
                $this->getScoper(),
                $this->getConfigEditor()
            );
        }
        return $this->compiler;
    }

    /**
     * Get Cache instance
     */
    public function getCache(): Cache
    {
        if ($this->cache === null) {
            $this->cache = new Cache();
        }
        return $this->cache;
    }

    /**
     * Get Scoper instance
     */
    public function getScoper(): Scoper
    {
        if ($this->scoper === null) {
            $this->scoper = new Scoper();
        }
        return $this->scoper;
    }

    /**
     * Get ConfigEditor instance
     */
    public function getConfigEditor(): ConfigEditor
    {
        if ($this->configEditor === null) {
            $this->configEditor = new ConfigEditor();
        }
        return $this->configEditor;
    }

    /**
     * Get Discovery instance
     */
    public function getDiscovery(): ?Discovery
    {
        return $this->discovery;
    }
}
