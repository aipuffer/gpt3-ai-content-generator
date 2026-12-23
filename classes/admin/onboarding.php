<?php
/**
 * First-run setup: goals -> AI connection -> first result. Shown once to new installs.
 */
namespace WPAICG\Admin;

use WPAICG\AIPKit_Providers;
use WPAICG\AIPKit_Role_Manager;
use WPAICG\Chat\Storage\SiteWideBotManager;
use WPAICG\Cloud\Connection;
use WPAICG\Core\Models\AIPKit_Model_Catalog;
use WPAICG\Core\Models\AIPKit_Model_Registry;
use WPAICG\Mcp\Store;

if (!defined('ABSPATH')) {
    exit;
}

final class Onboarding
{
    public const OPTION = 'aipkit_onboarding';
    public const WELCOME = 'aipkit_onboarding_welcome';
    public const PAGE = 'aipkit-setup';
    private const NONCE = 'aipkit_onboarding';

    /** Goal -> keys of aipkit_dashboard::$default_module_settings. */
    private const GOALS = ['website' => [], 'chatbot' => ['chat_bot'], 'forms' => ['ai_forms']];
    /** Byok providers offered during setup (keys of AIPKit_Providers defaults). */
    public const KEY_PROVIDERS = ['OpenAI' => 'OpenAI', 'Claude' => 'Anthropic', 'Google' => 'Google', 'OpenRouter' => 'OpenRouter', 'DeepSeek' => 'DeepSeek', 'xAI' => 'xAI'];

    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'add_page'], 20);
        add_action('admin_init', [self::class, 'maybe_redirect']);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue_assets']);
        add_action('wp_ajax_aipkit_onboarding', [self::class, 'handle']);
        add_filter('admin_title', [self::class, 'admin_title']);
        wpaicg_gacg_fs()->add_action('account_page_load_before_departure', [self::class, 'return_from_account_change']);
    }

    /** Called on activation: only a site that never had AI Puffer settings gets the setup flow. */
    public static function mark_fresh_install(bool $fresh): void
    {
        if ($fresh && get_option(self::OPTION, null) === null) {
            add_option(self::OPTION, ['status' => 'pending', 'created' => time(), 'website_basics' => true], '', false);
        }
    }

    public static function state(): array
    {
        $state = get_option(self::OPTION, []);
        if (!is_array($state)) { return []; }
        // Resume only supported choices and outcomes from older setup screens.
        foreach (['goals', 'results', 'saved'] as $key) {
            if (isset($state[$key])) {
                $state[$key] = array_values(array_intersect(array_keys(self::GOALS), (array) $state[$key]));
            }
        }
        if (isset($state['previews'])) {
            $state['previews'] = array_intersect_key((array) $state['previews'], ['forms' => true]);
        }
        return $state;
    }

    private static function save(array $changes): void
    {
        update_option(self::OPTION, array_merge(self::state(), $changes), false);
    }

    public static function url(): string
    {
        return admin_url('admin.php?page=' . self::PAGE);
    }

    /** Let the SDK finish validating the email callback before returning an unfinished setup to AI connection. */
    public static function return_from_account_change(): void
    {
        if (!AIPKit_Role_Manager::user_can_manage_settings() || wp_doing_ajax()) { return; }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Routing only, after the SDK handles the account action.
        $action = sanitize_key(wp_unslash($_GET['fs_action'] ?? ''));
        $return = $action === 'sync_user' ? Connection::verification_return_url() : '';
        if ($return !== '') {
            wp_safe_redirect($return);
            exit;
        }
        if ((self::state()['status'] ?? '') !== 'pending' || empty(self::state()['goals'])) { return; }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Routing only, after the SDK handles the account action.
        $state = sanitize_key(wp_unslash($_GET['state'] ?? ''));
        if ($action !== 'sync_user'
            && ($action !== 'change_owner' || !in_array($state, ['owner_confirmed', 'candidate_confirmed'], true))) { return; }
        // This is an informational hint, not proof of a completed transfer.
        $pending = $action === 'change_owner' && $state === 'owner_confirmed';
        $url = $action === 'sync_user' ? add_query_arg('aipkit_email_return', '1', self::url()) : self::url();
        wp_safe_redirect(($pending ? add_query_arg('aipkit_account_change', 'pending', $url) : $url) . '#connect');
        exit;
    }

    public static function add_page(): void
    {
        if (!AIPKit_Role_Manager::user_can_manage_settings()) { return; }
        // Hidden page (no menu entry): reached by the first-visit redirect or from Settings.
        $hook = add_submenu_page('', __('Set up AI Puffer', 'gpt3-ai-content-generator'), '', 'read', self::PAGE, [self::class, 'render']);
        if ($hook) {
            add_action('load-' . $hook, static function (): void {
                // After WordPress resolves the hidden route, highlight its actual menu.
                remove_submenu_page('', self::PAGE);
                $GLOBALS['parent_file'] = 'wpaicg';
                $GLOBALS['title'] = __('Set up AI Puffer', 'gpt3-ai-content-generator');
            });
        }
    }

    /**
     * New installs are sent to setup once, on their first visit to the plugin dashboard. Freemius's own
     * opt-in screen (shown on that same page until the user opts in or skips) comes first and is left alone.
     */
    public static function maybe_redirect(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only dashboard routing.
        if (wp_doing_ajax() || sanitize_key(wp_unslash($_GET['page'] ?? '')) !== 'wpaicg' || !AIPKit_Role_Manager::user_can_manage_settings()) { return; }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- complete() verifies the nonce for this setup before any write.
        $finishing = sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? '')) === 'POST' && isset($_POST['aipkit_finish']);
        // A reload preserves the setup referrer. Keep Back responsive on both visits.
        if ($finishing || wp_get_referer() === self::url()) {
            add_action('admin_enqueue_scripts', static function (): void {
                wp_dequeue_style('wp-view-transitions-admin');
            });
        }
        if ($finishing) {
            // The first navigation saves before the ordinary dashboard redirect can run.
            $changed = self::complete();
            if (is_wp_error($changed)) {
                wp_safe_redirect(add_query_arg('aipkit_finish_retry', '1', self::url()) . '#finish', 303);
                exit;
            }
            add_action('admin_head', static function () use ($changed): void {
                // Replace the POST history entry so reload and Forward are ordinary GETs.
                $script = 'history.replaceState(history.state, "", location.href);';
                if ($changed && !empty(Connection::display()['connected'])) {
                    $fields = ['action' => 'aipkit_onboarding', 'op' => 'progress', '_wpnonce' => wp_create_nonce(self::NONCE)];
                    $script .= 'fetch(' . wp_json_encode(admin_url('admin-ajax.php')) . ',{method:"POST",body:new URLSearchParams('
                        . wp_json_encode($fields) . '),keepalive:true}).catch(()=>{});';
                }
                wp_print_inline_script_tag($script);
            });
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Direct module links bypass the first-run redirect.
        if (isset($_GET['aipkit_module']) || (self::state()['status'] ?? '') !== 'pending') { return; }
        if (function_exists('wpaicg_gacg_fs')) {
            $fs = wpaicg_gacg_fs();
            if (!$fs->is_registered() && !$fs->is_anonymous() && !$fs->is_pending_activation()) { return; }
        }
        wp_safe_redirect(self::url());
        exit;
    }

    /** Hidden pages have no menu title for WordPress to use in the browser tab. */
    public static function admin_title($title)
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || strpos((string) $screen->id, self::PAGE) === false) { return $title; }
        /* translators: %s: site name. */
        return sprintf(__('Set up AI Puffer ‹ %s', 'gpt3-ai-content-generator'), get_bloginfo('name'));
    }

    private static function resume(): bool
    {
        $state = self::state();
        return ($state['status'] ?? '') === 'pending' && !empty($state['goals']);
    }

    /** Queue screen styles before WordPress prints the document head, avoiding an unstyled first paint. */
    public static function enqueue_assets(string $hook): void
    {
        if ($hook !== 'admin_page_' . self::PAGE || !AIPKit_Role_Manager::user_can_manage_settings()) { return; }
        // Setup animates its own steps. A WordPress page snapshot can intercept the first click.
        wp_dequeue_style('wp-view-transitions-admin');
        $css = WPAICG_PLUGIN_DIR . 'dist/css/admin-onboarding.bundle.css';
        $js = WPAICG_PLUGIN_DIR . 'dist/js/admin-onboarding.bundle.js';
        wp_enqueue_style('aipkit-onboarding', WPAICG_PLUGIN_URL . 'dist/css/admin-onboarding.bundle.css', [], file_exists($css) ? (string) filemtime($css) : WPAICG_VERSION);
        wp_enqueue_script('aipkit-onboarding', WPAICG_PLUGIN_URL . 'dist/js/admin-onboarding.bundle.js', ['wp-i18n'], file_exists($js) ? (string) filemtime($js) : WPAICG_VERSION, true);
        wp_set_script_translations('aipkit-onboarding', 'gpt3-ai-content-generator', WPAICG_PLUGIN_DIR . 'languages');
        // Keep the chatbot runtime and Markdown parser off the initial setup page.
        if (class_exists(\WPAICG\Includes\AIPKit_Shared_Assets_Manager::class)) {
            \WPAICG\Includes\AIPKit_Shared_Assets_Manager::register(WPAICG_VERSION);
            \WPAICG\Includes\AIPKit_Shared_Assets_Manager::attach_public_asset_urls('aipkit-onboarding');
        }
        wp_register_script('aipkit-public-main', WPAICG_PLUGIN_URL . 'dist/js/public-main.bundle.js', ['wp-i18n', 'aipkit_markdown-it'], WPAICG_VERSION, true);
        wp_set_script_translations('aipkit-public-main', 'gpt3-ai-content-generator', WPAICG_PLUGIN_DIR . 'languages');
        $translations = wp_scripts()->print_translations('aipkit-public-main', false);
        if ($translations) { wp_add_inline_script('aipkit-onboarding', $translations, 'before'); }
    }

    private static function preview_assets(): array
    {
        $assets = [];
        foreach (['css' => 'css/public-main.bundle.css', 'markdown' => 'vendor/js/markdown-it.min.js', 'js' => 'js/public-main.bundle.js'] as $key => $path) {
            $file = WPAICG_PLUGIN_DIR . 'dist/' . $path;
            $assets[$key] = add_query_arg('ver', file_exists($file) ? filemtime($file) : WPAICG_VERSION, WPAICG_PLUGIN_URL . 'dist/' . $path);
        }
        return $assets;
    }

    public static function render(): void
    {
        if (!AIPKit_Role_Manager::user_can_manage_settings()) {
            wp_die(esc_html__('You do not have permission to set up AI Puffer.', 'gpt3-ai-content-generator'), 403);
        }
        $chosen = self::chosen();
        $provider = $chosen[0] ?? '';
        $cloud = self::cloud_view_data();
        $ai_ready = $provider === 'AIPufferCloud' ? $cloud['ready'] : ($provider !== '' && trim((string) (AIPKit_Providers::get_provider_data($provider)['api_key'] ?? '')) !== '');
        $assistants = \WPAICG\Mcp\Settings::onboarding_connections();
        $state = self::state();
        $finished = ($state['status'] ?? '') === 'done';
        wp_localize_script('aipkit-onboarding', 'aipkitSetup', [
            'finished' => $finished,
            'finishNonce' => wp_create_nonce(self::finish_action($state)),
            'finishRetry' => isset($_GET['aipkit_finish_retry']), // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce(self::NONCE),
            'syncNonce' => wp_create_nonce('aipkit_nonce'),
            'chatAssets' => self::preview_assets(),
            'allowanceOffer' => $cloud['allowanceOffer'],
            'chatModel' => $ai_ready ? implode(':', array_slice($chosen, 0, 2)) : '',
            'dashboardUrl' => admin_url('admin.php?page=wpaicg'),
            'cloudConnected' => !empty($cloud['connected']),
            'resume' => self::resume(),
            'cloudConsent' => self::pending_cloud_consent(),
            'mcpNonce' => wp_create_nonce('aipkit_mcp_settings'),
            'assistants' => $assistants,
            'websiteReadGrant' => self::verified_website_read($assistants),
            'goals' => $state['goals'] ?? [],
            'websiteLater' => !empty($state['website_later']),
            'power' => $state['power'] ?? 'cloud',
            'connection' => $ai_ready ? ($provider === 'AIPufferCloud' ? __('AI Puffer Cloud', 'gpt3-ai-content-generator') : (self::KEY_PROVIDERS[$provider] ?? $provider) . ' · ' . $chosen[1]) : '',
            // Outcome names only (tried, published, created), so Done describes what setup actually did.
            'results' => array_values((array) ($state['results'] ?? [])),
            'saved' => self::saved_tools(),
            'previews' => ($finished || self::resume()) ? self::previews() : [],
        ]);
        include WPAICG_PLUGIN_DIR . 'admin/views/onboarding/page.php';
    }

    /** Values the view needs; never secrets. */
    public static function view_data(): array
    {
        $cloud = self::cloud_view_data();
        $provider_keys = [];
        foreach (array_keys(self::KEY_PROVIDERS) as $provider) {
            $provider_keys[$provider] = trim((string) (AIPKit_Providers::get_provider_data($provider)['api_key'] ?? '')) !== '';
        }
        return [
            'resume' => self::resume(),
            'cloud' => $cloud,
            'registered' => $cloud['registered'],
            'providers' => self::KEY_PROVIDERS,
            'has_provider_key' => $provider_keys,
            'key_provider' => self::state()['provider'] ?? AIPKit_Providers::get_current_provider(),
        ];
    }

    /**
     * The setup checklist once setup is finished: the same steps as Done (account, website, each picked tool),
     * done or open. Null when setup was skipped, the checklist was hidden, or every step is done. Local state only.
     *
     * @return array<int, array{done: bool, title: string, text: string, action: string, url: string}>|null
     */
    public static function checklist(): ?array
    {
        $state = self::state();
        $goals = (array) ($state['goals'] ?? []);
        if (($state['status'] ?? '') !== 'done' || !$goals || !empty($state['checklist_hidden']) || !AIPKit_Role_Manager::user_can_manage_settings()) { return null; }
        $display = class_exists(Connection::class) && Connection::allowed() ? Connection::display() : [];
        $cloud = !empty($display['connected']);
        $website = in_array('website', $goals, true);
        $settings = admin_url('admin.php?page=wpaicg&aipkit_module=settings&aipkit_settings_page=');
        $items = [];
        if ($website || ($state['power'] ?? '') === 'cloud') {
            $ready = $cloud && ($display['email_verified'] ?? null) === true;
            $items[] = ['done' => $ready, 'title' => $ready ? __('Account ready', 'gpt3-ai-content-generator') : __('Finish your free account', 'gpt3-ai-content-generator'),
                'text' => __('Confirm your email to get your free monthly allowances.', 'gpt3-ai-content-generator'), 'action' => __('Finish', 'gpt3-ai-content-generator'), 'url' => self::url() . ($website ? '#website' : '#connect')];
        }
        if ($website) {
            $ready = $cloud && \WPAICG\Mcp\Identity::active() && array_filter(\WPAICG\Mcp\Settings::onboarding_connections(), static fn (array $item): bool => $item['state'] === 'active');
            $items[] = ['done' => (bool) $ready, 'title' => $ready ? __('Assistant connected', 'gpt3-ai-content-generator') : __('Connect an assistant', 'gpt3-ai-content-generator'),
                /* translators: %s: this website's address, such as example.com. */
                'text' => sprintf(__('Then ask it to write a post, update products or redesign a page on %s.', 'gpt3-ai-content-generator'), (string) wp_parse_url(home_url('/'), PHP_URL_HOST)),
                'action' => __('Connect now', 'gpt3-ai-content-generator'), 'url' => self::url() . ($website ? '#website' : '#connect')];
        }
        // Each picked tool needs the site's AI connection: Cloud, or a provider key.
        $provider = AIPKit_Providers::get_current_provider();
        $ai_ready = $provider === 'AIPufferCloud' ? $cloud : trim((string) (AIPKit_Providers::get_provider_data($provider)['api_key'] ?? '')) !== '';
        $names = ['chatbot' => __('Chatbot', 'gpt3-ai-content-generator'), 'forms' => __('AI Forms', 'gpt3-ai-content-generator')];
        $saved = (array) ($state['saved'] ?? []);
        // Done titles say what happened: live only after it was added to the site, tested after a real reply.
        $outcomes = [
            'chatbot' => in_array('chatbot', $saved, true) ? __('Chatbot enabled', 'gpt3-ai-content-generator') : (in_array('chatbot', (array) ($state['results'] ?? []), true) ? __('Chatbot tested', 'gpt3-ai-content-generator') : ''),
            'forms' => in_array('forms', $saved, true) ? __('AI form created', 'gpt3-ai-content-generator') : '',
        ];
        foreach (array_intersect(array_keys($names), $goals) as $goal) {
            $items[] = ['done' => $ai_ready,
                /* translators: %s: tool name, such as "Chatbot". */
                'title' => $ai_ready ? ($outcomes[$goal] ?: sprintf(__('%s is ready', 'gpt3-ai-content-generator'), $names[$goal])) : sprintf(__('Connect AI for %s', 'gpt3-ai-content-generator'), $names[$goal]),
                'text' => __('Use AI Puffer Cloud for free or your own API key.', 'gpt3-ai-content-generator'), 'action' => __('Connect AI', 'gpt3-ai-content-generator'), 'url' => $settings . 'ai'];
        }
        return array_filter($items, static fn (array $item): bool => !$item['done']) ? $items : null;
    }

    /** Dashboard card: Finish setting up, its open steps with their action, the done steps on one line, and Hide. */
    public static function render_checklist(): void
    {
        $items = self::checklist();
        if (!$items) { return; }
        $done = array_values(array_filter($items, static fn (array $item): bool => $item['done']));
        $percent = (int) round(count($done) / count($items) * 100);
        ?>
        <section class="aipkit_setup_checklist" data-aipkit-setup-checklist data-nonce="<?php echo esc_attr(wp_create_nonce(self::NONCE)); ?>" aria-labelledby="aipkit_setup_checklist_title">
            <div class="aipkit_setup_checklist_head">
                <div class="aipkit_setup_checklist_heading">
                    <?php /* translators: 1: steps done. 2: all steps. */ ?>
                    <h2 id="aipkit_setup_checklist_title"><?php echo esc_html(sprintf(__('Finish setting up · %1$d of %2$d done', 'gpt3-ai-content-generator'), count($done), count($items))); ?></h2>
                    <span class="aipkit_setup_checklist_meter" style="<?php echo esc_attr('--aipkit-setup-done: ' . $percent . '%'); ?>" aria-hidden="true"></span>
                </div>
                <button type="button" class="aipkit_setup_checklist_hide" data-aipkit-setup-checklist-hide aria-label="<?php esc_attr_e('Hide setup checklist', 'gpt3-ai-content-generator'); ?>" title="<?php esc_attr_e('Hide', 'gpt3-ai-content-generator'); ?>">×</button>
            </div>
            <?php foreach ($items as $item) : if ($item['done']) { continue; } ?>
                <div class="aipkit_setup_checklist_item">
                    <span class="aipkit_setup_checklist_open" aria-hidden="true"></span>
                    <span class="aipkit_setup_checklist_text"><strong><?php echo esc_html($item['title']); ?></strong><span><?php echo esc_html($item['text']); ?></span></span>
                    <a class="aipkit_btn aipkit_btn-primary" href="<?php echo esc_url($item['url']); ?>"><?php echo esc_html($item['action']); ?></a>
                </div>
            <?php endforeach; ?>
            <?php if ($done) : ?>
                <p class="aipkit_setup_checklist_done"><?php foreach ($done as $item) : ?><span>✓ <?php echo esc_html($item['title']); ?></span><?php endforeach; ?></p>
            <?php endif; ?>
        </section>
        <?php
    }

    /** Keep the signup offer separate from current balances and subscription amounts. */
    private static function format_allowance_offer(?array $credits, ?int $actions, bool $signup): array
    {
        $issued = ($credits['allowance']['state'] ?? '') === 'issued' && ($credits['allowance']['total'] ?? '') === '25000';
        if ((!$signup && !$issued) || !empty($credits['restricted']) || (int) ($credits['includedAllowance']['total'] ?? 0) > 0) {
            return [
                'label' => __('AI Puffer', 'gpt3-ai-content-generator'),
                'amount' => __('Use AI credits', 'gpt3-ai-content-generator'),
                'description' => __('No API key needed. Use frontier models from OpenAI, Anthropic and Google.', 'gpt3-ai-content-generator'),
            ];
        }
        $offer = [
            'label' => __('Free monthly allowance', 'gpt3-ai-content-generator'),
            'amount' => __('25 AI credits', 'gpt3-ai-content-generator'),
            'description' => __('No API key needed. Start free with frontier models from OpenAI, Anthropic and Google.', 'gpt3-ai-content-generator'),
        ];
        if ($signup || $actions === 2000) {
            $offer['combinedLabel'] = __('Free monthly allowances', 'gpt3-ai-content-generator');
            $offer['combinedAmount'] = __('25 AI credits + 2,000 website actions', 'gpt3-ai-content-generator');
        }
        return $offer;
    }

    /** Cached connection state for both initial rendering and manual setup actions. */
    private static function cloud_view_data(bool $models_ready = true, bool $credits_ready = true): array
    {
        $display = Connection::display();
        $connected = !empty($display['connected']);
        $credits = $display['credits'];
        $has_credits = $credits_ready && is_array($credits) && (float) $credits['available'] > 0 && empty($credits['restricted']);
        $model = Connection::default_model();
        $models_ready = $models_ready && $model !== '' && in_array($model, array_column(Connection::models(), 'id'), true);
        $ready = $connected && $has_credits && $models_ready;
        // The SDK may finish email confirmation before Cloud connects. Keep this user's
        // consented signup pending so the return page performs its one-time reconciliation.
        $pending = !empty($display['confirm_email']) || ($connected && $display['email_verified'] === false)
            || (!$connected && !empty($display['registered']) && self::pending_cloud_consent());
        $message = '';
        if ($pending) {
            /* translators: %s: email address awaiting confirmation. */
            $message = sprintf(__('Check %s for a confirmation link, then return here. Your place is saved.', 'gpt3-ai-content-generator'), $display['email']);
        } elseif ($connected) {
            if (!$credits_ready || !is_array($credits)) {
                $message = Connection::verification_message('balance_unavailable');
            } elseif (!$has_credits) {
                $message = Connection::allowance_message($credits);
                if ($message === '' && $display['email_verified'] === true) {
                    $message = __('You have no available credits. Add credits in Dashboard, use your own API key, or set this up later.', 'gpt3-ai-content-generator');
                }
            } elseif (!$models_ready) {
                $message = __('Cloud is connected, but its models could not be loaded. Try again.', 'gpt3-ai-content-generator');
            }
        }
        if ($connected && $display['email_verified'] === null && $message === '') {
            $message = Connection::verification_message('verification_unavailable');
        }
        return [
            'websiteReady' => $connected && $display['email_verified'] === true,
            'websiteTermsAccepted' => self::website_terms_accepted($display),
            'connected' => $connected, 'registered' => !empty($display['registered']), 'pendingEmail' => $pending,
            'email' => (string) ($display['email'] ?? ''), 'manageEmailUrl' => (string) ($display['manage_email_url'] ?? ''),
            'emailVerified' => $display['email_verified'] === true,
            'accountChangeMessage' => Connection::account_change_message(),
            'emailUpdate' => $display['email_update'] ?? null,
            'connectionDiagnostic' => \WPAICG\Cloud\ConnectionDiagnostics::report(),
            'allowanceOffer' => self::format_allowance_offer(
                $connected && $credits_ready ? $credits : null,
                $connected && !$pending ? (\WPAICG\Mcp\Settings::usage_data()['monthly_allowance'] ?? null) : null,
                !$connected || $pending
            ),
            'resendNonce' => (string) ($display['resend_nonce'] ?? ''), 'ready' => $ready, 'message' => $message,
            'retry' => $connected && ($display['email_verified'] === null || (!$ready && (!$credits_ready || !is_array($credits) || $display['email_verified'] === true || $has_credits))),
        ];
    }

    public static function handle(): void
    {
        if (!AIPKit_Role_Manager::user_can_manage_settings() || !check_ajax_referer(self::NONCE, '_wpnonce', false)) {
            wp_send_json_error(['message' => __('Your session expired. Reload this page and try again.', 'gpt3-ai-content-generator')], 403);
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked above.
        $op = isset($_POST['op']) ? sanitize_key(wp_unslash($_POST['op'])) : '';
        switch ($op) {
            case 'goals': self::op_goals(); break;
            case 'progress':
                $state = self::state();
                if (!empty($state['goals'])) {
                    Connection::record_onboarding([
                        'goals' => $state['goals'], 'power' => $state['power'] ?? 'later',
                        // Reporting counts activation as a result. Locally only an actual reply counts as tested.
                        'results' => array_values(array_unique(array_merge($state['results'] ?? [], $state['saved'] ?? []))),
                        'saved' => $state['saved'] ?? [],
                        'status' => $state['status'] ?? 'pending',
                    ]);
                }
                wp_send_json_success();
                break;
            case 'website_verification': self::op_website_verification(); break;
            case 'cloud': self::op_cloud(); break;
            case 'cloud_state':
                // Explicit email-editor actions reconcile verification without reconnecting
                // a transferred account or changing the site's selected AI provider.
                $display = Connection::display();
                $credits_ready = true;
                if (self::post('verify_email') === 'yes' && $display['connected'] && $display['email_verified'] !== true) {
                    $credits_ready = Connection::transition('verify') !== 'balance_unavailable';
                }
                wp_send_json_success(self::cloud_view_data(true, $credits_ready));
                break;
            case 'cloud_disconnect':
                if (Connection::transition('disconnect') !== 'disconnected') {
                    wp_send_json_error(['message' => __('Could not disconnect. Your connection has been preserved. Try again.', 'gpt3-ai-content-generator')], 400);
                }
                self::save(['cloud_consent' => null, 'website_terms' => null]);
                wp_send_json_success(self::cloud_view_data());
                break;
            case 'use_key': self::op_use_key(); break;
            case 'chat_widget': self::op_chat_widget(); break;
            case 'chat_welcome':
                require_once __DIR__ . '/onboarding-welcome.php';
                wp_send_json_success(OnboardingWelcome::refine(self::default_bot_id(), self::state(), self::post('version'), (int) self::post('budget_ms')));
                break;
            case 'chat_result': self::record_result('chatbot'); wp_send_json_success(); break;
            case 'defer_bot':
            case 'publish_bot':
            case 'undo_bot': self::op_bot_action($op); break;
            case 'template': self::op_template(); break;
            case 'updates': self::op_updates(); break;
            case 'finish':
                $changed = self::complete();
                if (is_wp_error($changed)) { wp_send_json_error(['message' => $changed->get_error_message()], 409); }
                wp_send_json_success(['changed' => $changed]);
                break;
            case 'skip':
                delete_option(self::WELCOME);
                self::save(['status' => 'skipped', 'finished' => time(), 'goals' => [], 'previews' => [], 'bot_undo' => null]);
                wp_send_json_success(['url' => admin_url('admin.php?page=wpaicg')]);
                break;
            case 'hide_checklist': self::save(['checklist_hidden' => true]); wp_send_json_success(); break;
            // Mixed picks: "Do this later" on the website step survives a reload or an email-confirmation return.
            case 'ai_later': self::save(['power' => 'later']); wp_send_json_success(); break;
            case 'website_later': self::save(['website_later' => self::post('later') === 'yes']); wp_send_json_success(); break;
            case 'assistant_status': self::op_assistant_status(); break;
            default: wp_send_json_error(['message' => __('Unknown setup step.', 'gpt3-ai-content-generator')], 400);
        }
    }

    // phpcs:disable WordPress.Security.NonceVerification.Missing -- All ops run after handle()'s nonce check.
    private static function post(string $key): string
    {
        return isset($_POST[$key]) && is_string($_POST[$key]) ? sanitize_text_field(wp_unslash($_POST[$key])) : '';
    }

    /** Keep the selected order for both the preview and the final destination. */
    private static function op_goals(): void
    {
        $raw = isset($_POST['goals']) && is_array($_POST['goals']) ? array_map('sanitize_key', wp_unslash($_POST['goals'])) : [];
        $goals = array_values(array_intersect(array_keys(self::GOALS), $raw));
        if (!$goals) { wp_send_json_error(['message' => __('Choose at least one option.', 'gpt3-ai-content-generator')], 400); }
        if (class_exists('\\WPAICG\\aipkit_dashboard')) {
            // Only configure a pristine first install from scratch. Reopening setup adds tools
            // without disabling the modules the owner already configured.
            $opts = get_option('aipkit_options');
            $opts = is_array($opts) ? $opts : [];
            $defaults = \WPAICG\aipkit_dashboard::$default_module_settings;
            $existing = $opts['module_settings'] ?? [];
            $modules = is_array($existing) ? array_replace($defaults, $existing) : $defaults;
            $state = self::state();
            if (!empty($state['website_basics']) && !isset($state['goals']) && ($state['status'] ?? '') === 'pending' && $modules == $defaults) {
                $modules = array_fill_keys(array_keys($defaults), false);
                $modules['stats_viewer'] = true;
                $modules['sources'] = true;
            }
            foreach ($goals as $goal) { foreach (self::GOALS[$goal] as $module) { $modules[$module] = true; } }
            $opts['module_settings'] = $modules;
            update_option('aipkit_options', $opts, 'no');
        }
        $changes = ['goals' => $goals, 'status' => 'pending', 'website_later' => false, 'run' => wp_generate_uuid4()];
        if ((self::state()['status'] ?? '') === 'done') { $changes['previews'] = []; }
        self::save($changes);
        wp_send_json_success(['goals' => $goals, 'finishNonce' => wp_create_nonce(self::finish_action($changes))]);
    }

    /** Resume only the consent this administrator gave for this exact pending account. */
    private static function pending_cloud_consent(): bool
    {
        $consent = self::state()['cloud_consent'] ?? null;
        return is_array($consent) && ($consent['version'] ?? '') === Connection::CONSENT_VERSION && ($consent['user'] ?? 0) === get_current_user_id()
            && ($consent['email'] ?? '') !== '' && ($consent['email'] ?? '') === Connection::display()['email'];
    }

    /** Only suppresses repeated copy. MCP registration and access still require their own actions. */
    private static function website_terms_key(string $email): string
    {
        return hash('sha256', serialize([get_current_user_id(), $email, Connection::CONSENT_VERSION, Store::CONSENT_VERSION]));
    }

    private static function website_terms_accepted(array $display): bool
    {
        if (!empty($display['email']) && (self::state()['website_terms'] ?? '') === self::website_terms_key($display['email'])) {
            return true;
        }
        return !empty($display['connected']) && Store::has_consent()
            && (Store::config()['consent']['user_id'] ?? 0) === get_current_user_id();
    }

    /** One-click Cloud connect (same rules and consent as Settings), then make Cloud the default. */
    private static function op_cloud(): void
    {
        if (!class_exists(Connection::class)) { wp_send_json_error(['message' => __('AI Puffer Cloud is not available.', 'gpt3-ai-content-generator')], 400); }
        $consent = self::post('consent') === 'yes' || (self::post('check_email') === 'yes' && self::post('consent') !== 'no' && self::pending_cloud_consent());
        $display = Connection::display();
        $website_only = self::post('website_only') === 'yes' && in_array('website', (array) (self::state()['goals'] ?? []), true);
        $connected = $display['connected'];
        // Confirmation returns through Freemius's own activation handler. Checking never resends email.
        if (self::post('check_email') === 'yes' && (!$display['registered'] || (!$connected && !self::pending_cloud_consent()))) {
            wp_send_json_success(self::cloud_view_data());
        }
        $status = $connected ? 'connected' : Connection::transition('connect', $consent, !$website_only && self::post('marketing') === 'yes', self::post('email'), 'onboarding');
        if ($status !== 'connected' && $status !== 'confirm_email') {
            wp_send_json_error(['status' => $status, 'connectionDiagnostic' => \WPAICG\Cloud\ConnectionDiagnostics::report(), 'message' => Connection::connection_message($status) ?: __('Could not connect to AI Puffer Cloud. Please try again.', 'gpt3-ai-content-generator')], 400);
        }
        $signup = ['power' => $website_only ? (self::state()['power'] ?? 'cloud') : 'cloud', 'cloud_consent' => null];
        $email = Connection::display()['email'] ?? '';
        if ($status === 'confirm_email' && $consent) {
            $signup['cloud_consent'] = ['version' => Connection::CONSENT_VERSION, 'user' => get_current_user_id(), 'email' => $email];
        }
        if ($website_only && !$connected && $consent && $email !== '' && self::post('check_email') !== 'yes'
            && self::post('website_terms') === Store::CONSENT_VERSION) {
            $signup['website_terms'] = self::website_terms_key($email);
        }
        self::save($signup);
        if ($status === 'confirm_email') { wp_send_json_success(self::cloud_view_data()); }
        $credits_ready = !$connected || Connection::transition('verify') !== 'balance_unavailable';
        // Re-entry and an explicit retry refresh the catalog before making Cloud active.
        $synced = !$connected || Connection::transition('sync') === 'synced';
        $view = self::cloud_view_data($synced, $credits_ready);
        if (!$view['ready']) { wp_send_json_success($view); }
        if ($website_only) { wp_send_json_success($view); }
        $model = Connection::default_model();
        self::use_provider('AIPufferCloud', $model);
        wp_send_json_success($view + ['provider' => 'AIPufferCloud', 'model' => $model, 'label' => __('AI Puffer Cloud', 'gpt3-ai-content-generator')]);
    }

    /** After a successful model sync: make that provider (and its default model) the site default. */
    private static function op_use_key(): void
    {
        $provider = self::post('provider');
        if (!isset(self::KEY_PROVIDERS[$provider]) || empty(AIPKit_Providers::get_provider_data($provider)['api_key'])) {
            wp_send_json_error(['code' => 'saved_key_missing', 'message' => __('Add a working API key first.', 'gpt3-ai-content-generator')], 400);
        }
        $connection = AIPKit_Providers::get_provider_connection_states()[strtolower($provider)] ?? [];
        if (empty($connection['last_success']) || !empty($connection['connection_changed'])) {
            wp_send_json_error(['code' => 'key_changed', 'message' => __('Check your API key before continuing.', 'gpt3-ai-content-generator')], 400);
        }
        $model = self::key_model($provider);
        if (is_wp_error($model)) {
            wp_send_json_error(['code' => $model->get_error_code(), 'message' => $model->get_error_message()], 400);
        }
        self::use_provider($provider, $model);
        self::save(['power' => 'key']);
        wp_send_json_success(['provider' => $provider, 'model' => $model, 'label' => self::KEY_PROVIDERS[$provider] . ' · ' . $model]);
    }

    /**
     * Check and Continue must agree on whether setup can use the verified catalog.
     * @return string|\WP_Error
     */
    public static function key_model(string $provider)
    {
        $models = AIPKit_Providers::query_models([
            'catalog_keys' => [$provider], 'required_capabilities' => ['text_generation'],
            'statuses' => ['available'], 'include_bootstrap' => false,
        ]);
        if (!$models) { return new \WP_Error('no_models', __('No models are available for this key yet. Try Check key again.', 'gpt3-ai-content-generator')); }
        $saved = (string) (AIPKit_Providers::get_provider_data($provider)['model'] ?? '');
        $model = AIPKit_Model_Registry::select_new_model($provider, $models, $saved)['model'];
        if ($model === '') {
            return new \WP_Error('no_default', __('The default model is unavailable for this key. Select a model in Settings or choose another provider.', 'gpt3-ai-content-generator'));
        }
        return $model;
    }

    /** Site default provider/model and the default chatbot follow the choice made during setup. */
    private static function use_provider(string $provider, string $model): void
    {
        AIPKit_Providers::save_current_provider($provider);
        AIPKit_Providers::save_provider_data($provider, ['model' => $model]);
        $bot = self::default_bot_id();
        if ($bot) {
            update_post_meta($bot, '_aipkit_provider', $provider);
            update_post_meta($bot, '_aipkit_model', $model);
            \WPAICG\Chat\Storage\AIPKit_Bot_Settings_Initializer::initialize_feature_defaults($bot, $provider, true);
        }
        self::save(['provider' => $provider, 'model' => $model]);
    }

    private static function default_bot_id(): int
    {
        if (!class_exists('\\WPAICG\\Chat\\Storage\\DefaultBotSetup')) {
            $path = WPAICG_PLUGIN_DIR . 'classes/chatbot/bots.php';
            if (file_exists($path)) { require_once $path; }
        }
        return class_exists('\\WPAICG\\Chat\\Storage\\DefaultBotSetup') ? (int) \WPAICG\Chat\Storage\DefaultBotSetup::get_default_bot_id() : 0;
    }

    private static function live_popup(int $bot): bool
    {
        return $bot && get_post_status($bot) === 'publish'
            && get_post_meta($bot, '_aipkit_popup_enabled', true) === '1'
            && get_post_meta($bot, '_aipkit_site_wide_enabled', true) === '1';
    }

    /** A site owner may have enabled or removed the bubble since the last setup visit. */
    private static function saved_tools(): array
    {
        $state = self::state();
        $saved = array_values(array_diff((array) ($state['saved'] ?? []), ['chatbot']));
        $form = $state['previews']['forms']['form'] ?? 0;
        if ($form && (get_post_type($form) !== 'aipkit_ai_form' || get_post_status($form) === 'trash')) {
            $saved = array_values(array_diff($saved, ['forms']));
        }
        if (self::live_popup(self::default_bot_id())) { $saved[] = 'chatbot'; }
        return $saved;
    }

    /** @return array{0: string, 1: string}|null The provider and model chosen during setup. */
    private static function chosen(): ?array
    {
        $state = self::state();
        return !empty($state['provider']) && !empty($state['model']) ? [$state['provider'], $state['model']] : null;
    }

    /** The same current identity and actor binding governs polling and reload restoration. */
    private static function website_verification_binding(array $grant): ?string
    {
        $registration = \WPAICG\Mcp\Identity::registration();
        if (!in_array('website', (array) (self::state()['goals'] ?? []), true)
            || !\WPAICG\Mcp\Identity::active() || $grant['state'] !== 'active'
            || (int) $grant['wp_user_id'] !== get_current_user_id() || $grant['instance_id'] !== ($registration['instance_id'] ?? '')) {
            return null;
        }
        $config = \WPAICG\Mcp\Store::config();
        return hash('sha256', serialize([$registration['instance_id'] ?? '', (int) ($registration['epoch'] ?? 0), $registration['consent_version'] ?? '', $config['account_id'] ?? '', $config['site_id'] ?? '', $config['registered_token_hash'] ?? '', $grant['grant_id'], $grant['connection_id'], get_current_user_id()]));
    }

    /** Export only the grant ID whose saved confirmation still matches; never the custody binding. */
    private static function verified_website_read(array $assistants): string
    {
        $attempt = self::state()['website_verification'] ?? [];
        if (($attempt['verified'] ?? false) !== true || !is_string($attempt['binding'] ?? null)) { return ''; }
        foreach ($assistants as $assistant) {
            $grant = \WPAICG\Mcp\Store::grant($assistant['grant_id']);
            if ($grant && self::website_verification_binding($grant) === $attempt['binding']) { return $grant['grant_id']; }
        }
        return '';
    }

    /** Local journal evidence only: polling never calls Cloud, the bridge or an AI provider. */
    private static function op_website_verification(): void
    {
        $mode = self::post('mode');
        $grant_id = self::post('grant_id');
        $state = self::state();
        $grant = \WPAICG\Mcp\Store::grant($grant_id);
        $registration = \WPAICG\Mcp\Identity::registration();
        $binding = $grant ? self::website_verification_binding($grant) : null;
        if (!in_array($mode, ['start', 'check', 'retry'], true) || $binding === null) {
            wp_send_json_error(['message' => __('This assistant connection is no longer available. Return to Connect and check it again.', 'gpt3-ai-content-generator')], 409);
        }
        $config = \WPAICG\Mcp\Store::config();
        $attempt = $state['website_verification'] ?? [];
        global $wpdb;
        // Quote the fixed schema identifier separately from prepared values; compatible with WordPress 6.0 (before %i).
        $table = '`' . str_replace('`', '``', \WPAICG\Mcp\Schema::table('operations')) . '`';
        // Use the executor's read classification, so new read tools qualify without a second allowlist.
        $reads = array_keys(array_filter(\WPAICG\Mcp\Registry::operations(), static function (array $operation): bool { return $operation['risk'] === 'read'; }));
        if ($mode === 'retry' || ($mode === 'start' && ($attempt['binding'] ?? '') !== $binding)) {
            $now = time();
            // A new setup grant may already have served the copied prompt before the owner returns to WordPress.
            // Only the current onboarding pairing can use earlier evidence. Existing connections and retries start fresh.
            $setup = $mode === 'start' && !$attempt
                ? get_transient(\WPAICG\Mcp\Store::setup_key($registration['instance_id'], get_current_user_id())) : false;
            $fresh = in_array($grant_id, $setup['ids'] ?? [], true) && $grant['created_at'] >= $now - 600;
            $started = $fresh ? $grant['created_at'] : $now;
            $baseline = [];
            if (!$fresh) {
                $baseline_params = array_merge([$grant_id], $reads, [$started]);
                // Exclude even an older request from the same second, including an unfinished request.
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed schema identifier is quoted above; the IN list contains only generated %s placeholders and prepared values. Local indexed journal snapshot.
                $baseline = $wpdb->get_col($wpdb->prepare("SELECT operation_id FROM $table WHERE grant_id = %s AND tool IN (" . implode(', ', array_fill(0, count($reads), '%s')) . ") AND created_at >= %d LIMIT 101", $baseline_params));
                if ($wpdb->last_error !== '' || count($baseline) > 100) { wp_send_json_error(['message' => __('The website read could not be checked. Try again.', 'gpt3-ai-content-generator')], 503); }
            }
            $attempt = ['id' => wp_generate_uuid4(), 'binding' => $binding, 'started' => $started, 'expires' => $now + 600, 'baseline' => $baseline, 'verified' => false];
            self::save(['website_verification' => $attempt]);
            if ((self::state()['website_verification'] ?? []) !== $attempt) { wp_send_json_error(['message' => __('The verification could not be saved. Try again.', 'gpt3-ai-content-generator')], 503); }
        }
        if (($attempt['binding'] ?? '') !== $binding || ($mode === 'check' && self::post('attempt_id') !== ($attempt['id'] ?? ''))) {
            wp_send_json_error(['message' => __('This verification changed. Start it again.', 'gpt3-ai-content-generator')], 409);
        }
        if (empty($attempt['verified'])) {
            // The deadline stops polling. A later request on the same active grant still proves it works.
            $read_params = array_merge([$grant_id, $config['account_id'] ?? '', $config['site_id'] ?? '', $registration['instance_id'], $grant['connection_id'], get_current_user_id()], $reads, [$attempt['started'], time()]);
            // A successful read must belong to this account, site, instance, assistant and WordPress user.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed schema identifier is quoted above; the IN list contains only generated %s placeholders and prepared values. Fresh local evidence, no request/response content exposed.
            $rows = $wpdb->get_col($wpdb->prepare("SELECT operation_id FROM $table WHERE grant_id = %s AND account_id = %s AND site_id = %s AND instance_id = %s AND connection_id = %s AND acting_user = %d AND tool IN (" . implode(', ', array_fill(0, count($reads), '%s')) . ") AND state = 'succeeded' AND created_at >= %d AND updated_at <= %d ORDER BY created_at DESC LIMIT 101", $read_params));
            if ($wpdb->last_error !== '') { wp_send_json_error(['message' => __('The website read could not be checked. Try again.', 'gpt3-ai-content-generator')], 503); }
            if (array_diff($rows, $attempt['baseline'])) {
                $attempt['verified'] = true;
                self::save(['website_verification' => $attempt]);
                self::record_result('website');
            }
        }
        wp_send_json_success(['attempt_id' => $attempt['id'], 'expires_at' => $attempt['expires'], 'status' => !empty($attempt['verified']) ? 'verified' : (time() >= $attempt['expires'] ? 'timeout' : 'waiting')]);
    }

    /**
     * Setup's manual and automatic checks share one bridge status read for this administrator's pending link, marking it
     * connected once approved. No usage refresh, safety-level sync, Cloud or AI calls; a failed read waits for the next one.
     */
    private static function op_assistant_status(): void
    {
        $grant = \WPAICG\Mcp\Store::grant(self::post('grant_id'));
        $failed = false;
        if ($grant && $grant['state'] === 'pending' && (int) $grant['wp_user_id'] === get_current_user_id() && \WPAICG\Mcp\Identity::active()
            && $grant['instance_id'] === (\WPAICG\Mcp\Identity::registration()['instance_id'] ?? '')) {
            try {
                $failed = is_wp_error(\WPAICG\Mcp\BridgeClient::status($grant['grant_id']));
            } catch (\RuntimeException $e) {
                // A missing callback key prevents the status request from being signed.
                $failed = true;
            }
        }
        wp_send_json_success(['assistants' => \WPAICG\Mcp\Settings::onboarding_connections(), 'checkFailed' => $failed]);
    }

    /** Save outcomes locally after successful actions; never store prompts or generated text here. */
    private static function record_result(string $goal, bool $saved = false, array $reference = []): void
    {
        $state = self::state();
        $changes = ['results' => array_values(array_unique(array_merge($state['results'] ?? [], [$goal])))];
        if ($saved) { $changes['saved'] = array_values(array_unique(array_merge($state['saved'] ?? [], [$goal]))); }
        if ($reference) {
            $changes['previews'] = (array) ($state['previews'] ?? []);
            $changes['previews'][$goal] = ['user' => get_current_user_id()] + $reference;
        }
        self::save($changes);
    }

    /** Restore only this administrator's still-editable form and draft page. */
    private static function previews(): array
    {
        $ref = self::state()['previews']['forms'] ?? [];
        if (($ref['user'] ?? 0) !== get_current_user_id() || empty($ref['id']) || empty($ref['form'])) { return []; }
        $post = get_post($ref['id']);
        if (!$post || $post->post_type !== 'page' || $post->post_status !== 'draft' || !current_user_can('edit_post', $post->ID)
            || get_post_type($ref['form']) !== 'aipkit_ai_form' || get_post_status($ref['form']) === 'trash'
            || !current_user_can('edit_post', $ref['form']) || strpos($post->post_content, '[aipkit_ai_form id=' . (int) $ref['form'] . ']') === false) {
            return [];
        }
        return ['forms' => self::form_preview($post->ID, $post->post_title)];
    }

    /** Describe only public text that made it into the chatbot's starter context. */
    private static function chat_knowledge(array $basics): string
    {
        $sources = array_values($basics['sources'] ?? []);
        if (!$sources) { return !empty($basics['has_tagline']) ? __('Uses <strong>your site’s tagline</strong>', 'gpt3-ai-content-generator') : ''; }
        if ($sources[0] === 'post') {
            $count = count($sources);
            if (empty($basics['has_excerpt'])) {
                /* translators: %d: number of blog post titles available without excerpts. */
                return sprintf(_n('Uses <strong>%d blog post title</strong>', 'Uses <strong>%d blog post titles</strong>', $count, 'gpt3-ai-content-generator'), $count);
            }
            /* translators: %d: number of public blog posts used for the chatbot preview. */
            return sprintf(_n('Uses information from <strong>%d blog post</strong>', 'Uses information from <strong>%d of your blog posts</strong>', $count, 'gpt3-ai-content-generator'), $count);
        }
        $labels = [
            'home' => __('homepage', 'gpt3-ai-content-generator'),
            'about' => __('About page', 'gpt3-ai-content-generator'),
            'services' => __('Services page', 'gpt3-ai-content-generator'),
            'faq' => __('FAQ page', 'gpt3-ai-content-generator'),
        ];
        if (in_array('page', $sources, true)) { return __('Uses <strong>public content from your site</strong>', 'gpt3-ai-content-generator'); }
        if (isset($sources[1])) {
            /* translators: 1 and 2: website pages used for the chatbot preview. */
            return sprintf(__('Uses information from <strong>your %1$s and %2$s</strong>', 'gpt3-ai-content-generator'), $labels[$sources[0]], $labels[$sources[1]]);
        }
        /* translators: %s: website page used for the chatbot preview. */
        return sprintf(__('Uses information from <strong>your %s</strong>', 'gpt3-ai-content-generator'), $labels[$sources[0]]);
    }

    /** Use the bot's current settings. The model publisher and the billing provider can differ. */
    private static function chat_details(int $bot, array $basics): array
    {
        $provider = (string) get_post_meta($bot, '_aipkit_provider', true);
        $model = (string) get_post_meta($bot, '_aipkit_model', true);
        $details = ['site' => self::chat_knowledge($basics)];
        $key = self::KEY_PROVIDERS[$provider] ?? '';
        if ($model !== '' && $provider !== '') {
            $name = AIPKit_Model_Registry::get_model_display_name($provider, $model);
            $maker = in_array($provider, ['AIPufferCloud', 'OpenRouter'], true) && strpos($model, '/') !== false
                ? AIPKit_Model_Catalog::classify_publisher_family($model, '')['label'] : $key;
            if ($maker === 'OpenAI' && strcasecmp($name, $model) === 0) {
                $name = preg_replace('~^(?:openai/)?gpt-~i', 'GPT-', $name);
                $name = preg_replace_callback('/-(mini|nano|pro|sol|luna|terra|astra)(?=$|-\d{4}-\d{2}-\d{2}$)/i', static function ($match) {
                    $variant = strtolower($match[1]);
                    return ' ' . (in_array($variant, ['mini', 'nano', 'pro'], true) ? $variant : ucfirst($variant));
                }, $name);
            }
            if ($maker && $maker !== 'OpenRouter' && stripos($name, $maker) === false) {
                /* translators: 1: model publisher, 2: model name. */
                $name = sprintf(__('%1$s’s %2$s', 'gpt3-ai-content-generator'), $maker, $name);
            }
            /* translators: %s: the chatbot's current AI model. */
            $details['model'] = sprintf(__('Powered by <strong>%s</strong>', 'gpt3-ai-content-generator'), esc_html($name));
        }
        if ($provider === 'AIPufferCloud') {
            $details['billing'] = __('Uses <strong>AI Puffer credits</strong> for replies', 'gpt3-ai-content-generator');
            $details['key'] = __('No API key needed', 'gpt3-ai-content-generator');
        } elseif ($key) {
            /* translators: %1$s: API key provider, also responsible for billing. */
            $details['billing'] = sprintf(__('Uses <strong>your %1$s API key</strong>. %1$s bills you directly for usage, including tests.', 'gpt3-ai-content-generator'), $key);
        }
        return array_map(static fn($line) => wp_kses($line, ['strong' => []]), $details);
    }

    /** Try the default chatbot as the widget that will appear on the site. */
    private static function op_chat_widget(): void
    {
        $bot = self::default_bot_id();
        if (!self::chosen() || !$bot) { wp_send_json_error(['message' => __('Connect AI first, then try your chatbot.', 'gpt3-ai-content-generator')], 400); }
        $basics = [];
        $state = self::state();
        if (!empty($state['website_basics'])) {
            require_once WPAICG_PLUGIN_DIR . 'classes/chatbot/content-context.php';
            if (!metadata_exists('post', $bot, '_aipkit_site_basics_pages')
                && (int) get_post_time('U', true, $bot) >= (int) ($state['created'] ?? PHP_INT_MAX) - 60
                && get_post_meta($bot, '_aipkit_instructions', true) === \WPAICG\Chat\Storage\BotSettingsManager::DEFAULT_INSTRUCTIONS) {
                $basics = \WPAICG\Chat\Core\AIPKit_Content_Aware::discover_website_basics();
                $ids = array_keys($basics['sources']);
                $selection = in_array('post', $basics['sources'], true) ? ['posts' => $ids] : $ids;
                if (!add_post_meta($bot, '_aipkit_site_basics_pages', $selection, true)) { $basics = []; }
            }
            if (!$basics && metadata_exists('post', $bot, '_aipkit_site_basics_pages')) {
                $basics = \WPAICG\Chat\Core\AIPKit_Content_Aware::website_basics((array) get_post_meta($bot, '_aipkit_site_basics_pages', true));
            }
        }
        $html = (new \WPAICG\Chat\Frontend\Shortcode())->render_setup_widget($bot);
        if (!is_string($html) || strpos($html, 'aipkit_popup_wrapper') === false) {
            wp_send_json_error(['message' => __('Your chatbot could not be shown. Open it in Chatbots instead.', 'gpt3-ai-content-generator')], 500);
        }
        require_once __DIR__ . '/onboarding-welcome.php';
        wp_send_json_success(['html' => $html, 'details' => self::chat_details($bot, $basics), 'publication' => self::publication($bot),
            'welcome' => OnboardingWelcome::preview($bot, $state, $basics)]);
    }

    /** Only expose Undo to the administrator who enabled this widget during setup. */
    private static function publication(int $bot): array
    {
        $enabled = self::live_popup($bot);
        $other = $enabled ? 0 : (int) (new SiteWideBotManager())->get_site_wide_bot_id(true);
        $undo = self::state()['bot_undo'] ?? [];
        return [
            'bot' => $bot, 'enabled' => $enabled, 'replace' => $other,
            'name' => $other ? get_post_field('post_title', $other, 'raw') : '',
            'undo' => $enabled && ($undo['bot'] ?? 0) === $bot && ($undo['user'] ?? 0) === get_current_user_id() ? $undo['id'] : '',
        ];
    }

    /** Apply only placement settings. Reverse partial changes if a write is rejected. */
    private static function set_placement(int $bot, array $settings, int $other, bool $undo): bool
    {
        $changes = [];
        foreach ($settings as $key => $value) { $changes[] = [$bot, '_aipkit_' . $key, $value]; }
        if ($other) { $changes[] = [$other, '_aipkit_site_wide_enabled', $undo ? '1' : '0']; }
        $written = [];
        foreach ($changes as [$id, $key, $value]) {
            $before = get_post_meta($id, $key, true);
            if ($before === $value) { continue; }
            if (!update_post_meta($id, $key, $value, $before) || get_post_meta($id, $key, true) !== $value) {
                foreach (array_reverse($written) as [$saved_id, $field, $old, $new]) {
                    update_post_meta($saved_id, $field, $old, $new);
                }
                (new SiteWideBotManager())->clear_site_wide_cache();
                return false;
            }
            $written[] = [$id, $key, $before, $value];
        }
        (new SiteWideBotManager())->clear_site_wide_cache();
        return true;
    }

    private static function op_bot_action(string $op): void
    {
        $bot = self::default_bot_id();
        $state = self::state();
        $stale = ['message' => __('Your chatbot settings changed. Reload this page to review them.', 'gpt3-ai-content-generator')];
        if (!$bot || (int) self::post('bot') !== $bot || !self::resume() || !in_array('chatbot', $state['goals'], true)) {
            wp_send_json_error($stale, 409);
        }
        $current = self::publication($bot);
        $undo = $op === 'undo_bot';
        if ($undo) {
            $previous = $state['bot_undo'] ?? [];
            if (!$current['undo'] || self::post('undo') !== $current['undo']
                || get_post_meta($bot, '_aipkit_deploy_mode', true) !== 'popup') {
                wp_send_json_error($stale, 409);
            }
            $other = $previous['replace'];
            if ($other && (get_post_type($other) !== 'aipkit_chatbot' || get_post_status($other) !== 'publish'
                || get_post_meta($other, '_aipkit_popup_enabled', true) !== '1'
                || get_post_meta($other, '_aipkit_site_wide_enabled', true) !== '0')) {
                wp_send_json_error($stale, 409);
            }
            $settings = $previous['settings'];
        } else {
            $other = $current['replace'];
            $chosen = self::chosen();
            if ($current['enabled'] || ($state['power'] ?? '') === 'later' || !$chosen || self::post('model') !== implode(':', $chosen)
                || get_post_meta($bot, '_aipkit_provider', true) !== $state['provider']
                || get_post_meta($bot, '_aipkit_model', true) !== $state['model']
                || ($op === 'publish_bot' && self::post('replace') !== (string) $other)) {
                wp_send_json_error($stale, 409);
            }
            if (self::post('welcome') !== '') {
                require_once __DIR__ . '/onboarding-welcome.php';
                if (!OnboardingWelcome::save($bot, $state, self::post('welcome'))) { wp_send_json_error($stale, 409); }
            }
            if ($op === 'defer_bot') { wp_send_json_success(); }
            $settings = ['popup_enabled' => '1', 'deploy_mode' => 'popup', 'site_wide_enabled' => '1'];
            $previous = ['user' => get_current_user_id(), 'id' => wp_generate_uuid4(), 'bot' => $bot, 'replace' => $other];
            foreach (array_keys($settings) as $key) { $previous['settings'][$key] = get_post_meta($bot, '_aipkit_' . $key, true); }
        }
        if (!self::set_placement($bot, $settings, $other, $undo)) {
            wp_send_json_error(['message' => __('Couldn’t update the chat bubble. Please try again.', 'gpt3-ai-content-generator'),
                'welcomeSaved' => !$undo && self::post('welcome') !== ''], 409);
        }
        if ($undo) {
            self::save(['saved' => array_values(array_diff($state['saved'] ?? [], ['chatbot'])), 'bot_undo' => null]);
        } else {
            self::save(['bot_undo' => $previous, 'saved' => array_values(array_unique(array_merge($state['saved'] ?? [], ['chatbot'])))]);
        }
        wp_send_json_success(self::publication($bot));
    }

    /** Ready-made AI Forms: [title, prompt template, fields]. Field IDs are the prompt's {placeholders}. */
    private static function form_templates(): array
    {
        return [
            'form_names' => [
                __('Product name generator', 'gpt3-ai-content-generator'),
                "Suggest 10 catchy, memorable names for this product. Style: {name_style}.\n\nProduct: {product}\n\nReturn a numbered list. After each name, add one short sentence explaining why it works.",
                [
                    ['type' => 'textarea', 'field_id' => 'product', 'label' => __('Describe your product', 'gpt3-ai-content-generator'), 'placeholder' => __('A reusable water bottle that keeps drinks cold for 24 hours', 'gpt3-ai-content-generator'), 'required' => true],
                    ['type' => 'select', 'field_id' => 'name_style', 'label' => __('Style', 'gpt3-ai-content-generator'), 'options' => [__('Playful', 'gpt3-ai-content-generator'), __('Professional', 'gpt3-ai-content-generator'), __('Short and punchy', 'gpt3-ai-content-generator')]],
                ],
            ],
            'form_email' => [
                __('Email writer', 'gpt3-ai-content-generator'),
                "Write a clear, well-structured email based on these notes. Tone: {tone}.\n\nNotes: {notes}\n\nInclude a subject line, then the email. Keep it concise.",
                [
                    ['type' => 'textarea', 'field_id' => 'notes', 'label' => __('What should the email say?', 'gpt3-ai-content-generator'), 'placeholder' => __('Ask my landlord to fix the heating before Friday', 'gpt3-ai-content-generator'), 'required' => true],
                    ['type' => 'select', 'field_id' => 'tone', 'label' => __('Tone', 'gpt3-ai-content-generator'), 'options' => [__('Friendly', 'gpt3-ai-content-generator'), __('Formal', 'gpt3-ai-content-generator'), __('Persuasive', 'gpt3-ai-content-generator')]],
                ],
            ],
            'form_recipe' => [
                __('Recipe from ingredients', 'gpt3-ai-content-generator'),
                "Suggest one tasty recipe that uses mainly these ingredients: {ingredients}.\nDiet: {diet}.\n\nGive the recipe a name, list the ingredients with amounts, then numbered steps. Mention the total cooking time.",
                [
                    ['type' => 'textarea', 'field_id' => 'ingredients', 'label' => __('What ingredients do you have?', 'gpt3-ai-content-generator'), 'placeholder' => __('Chicken, rice, peppers, garlic', 'gpt3-ai-content-generator'), 'required' => true],
                    ['type' => 'select', 'field_id' => 'diet', 'label' => __('Diet', 'gpt3-ai-content-generator'), 'options' => [__('No preference', 'gpt3-ai-content-generator'), __('Vegetarian', 'gpt3-ai-content-generator'), __('Vegan', 'gpt3-ai-content-generator'), __('Gluten-free', 'gpt3-ai-content-generator')]],
                ],
            ],
        ];
    }

    /** Creates a starter AI form with the provider chosen during setup. */
    private static function op_template(): void
    {
        $chosen = self::chosen();
        if (!$chosen) { wp_send_json_error(['message' => __('Connect AI first.', 'gpt3-ai-content-generator')], 400); }
        $template = sanitize_key(self::post('template'));
        if ((self::state()['previews']['forms']['template'] ?? null) === $template) {
            $existing = self::previews();
            if (isset($existing['forms'])) { wp_send_json_success($existing['forms']); }
        }
        $result = isset(self::form_templates()[$template]) ? self::create_form($template, $chosen)
            : new \WP_Error('unknown_template', __('Unknown template.', 'gpt3-ai-content-generator'));
        if (is_wp_error($result)) { wp_send_json_error(['message' => $result->get_error_message()], 400); }
        wp_send_json_success($result);
    }

    /** The form is saved like one built with the AI form generator, then placed on a draft page to preview. */
    private static function create_form(string $template, array $chosen)
    {
        if (!current_user_can('edit_pages')) { return new \WP_Error('page_permission', __('You do not have permission to create pages.', 'gpt3-ai-content-generator')); }
        if (!function_exists('\\WPAICG\\Admin\\Ajax\\AIForms\\aipkit_ai_forms_normalize_generated_blueprint')) {
            require_once WPAICG_PLUGIN_DIR . 'classes/ai-forms/blueprints.php';
        }
        if (!class_exists('\\WPAICG\\AIForms\\Storage\\AIPKit_AI_Form_Storage') || !function_exists('\\WPAICG\\Admin\\Ajax\\AIForms\\aipkit_ai_forms_normalize_generated_blueprint')) {
            return new \WP_Error('forms_unavailable', __('AI Forms is not available. Turn it on in Settings.', 'gpt3-ai-content-generator'));
        }
        [$title, $prompt, $fields] = self::form_templates()[$template];
        $blueprint = \WPAICG\Admin\Ajax\AIForms\aipkit_ai_forms_normalize_generated_blueprint(['title' => $title, 'prompt_template' => $prompt, 'fields' => $fields], $title, false);
        if (is_wp_error($blueprint)) { return $blueprint; }
        $settings = [
            'prompt_template' => $blueprint['prompt_template'],
            'form_structure' => wp_json_encode($blueprint['structure'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'ai_provider' => $chosen[0],
            'ai_model' => $chosen[1],
        ];
        $storage = new \WPAICG\AIForms\Storage\AIPKit_AI_Form_Storage();
        $retry_key = 'aipkit_setup_form_' . get_current_user_id() . '_' . $template;
        $form = (int) get_transient($retry_key);
        if (!$form || get_post_type($form) !== 'aipkit_ai_form' || !current_user_can('edit_post', $form)) {
            $form = $storage->create_form($blueprint['title'], $settings);
        } elseif (!$storage->save_form_settings($form, $settings)) {
            return new \WP_Error('form_save_failed', __('The form could not be updated. Please try again.', 'gpt3-ai-content-generator'));
        }
        if (is_wp_error($form)) { return $form; }
        $page = wp_insert_post(['post_title' => $blueprint['title'], 'post_content' => '<!-- wp:shortcode -->[aipkit_ai_form id=' . (int) $form . ']<!-- /wp:shortcode -->', 'post_status' => 'draft', 'post_type' => 'page'], true);
        if (is_wp_error($page)) {
            set_transient($retry_key, (int) $form, HOUR_IN_SECONDS);
            return new \WP_Error('preview_page_failed', __('The form was saved, but its preview page could not be created. Try again to create the page.', 'gpt3-ai-content-generator'));
        }
        delete_transient($retry_key);
        self::record_result('forms', true, ['id' => (int) $page, 'form' => (int) $form, 'template' => $template]);
        return self::form_preview($page, $blueprint['title']);
    }

    private static function form_preview(int $page, string $title): array
    {
        return [
            'title' => $title,
            /* translators: %s: form name. */
            'message' => sprintf(__('“%s” is ready. We put it on a draft page so you can try it.', 'gpt3-ai-content-generator'), $title),
            'primary' => get_preview_post_link($page),
            'primaryLabel' => __('Try the form', 'gpt3-ai-content-generator'),
            'secondary' => admin_url('admin.php?page=wpaicg&aipkit_module=ai-forms'),
            'secondaryLabel' => __('Edit in AI Forms', 'gpt3-ai-content-generator'),
        ];
    }

    private static function op_updates(): void
    {
        $status = self::post('marketing') === 'yes' ? Connection::register_for_updates() : 'unavailable';
        if (!in_array($status, ['confirmed', 'pending'], true)) {
            wp_send_json_error(['message' => __('We couldn’t confirm your email signup. Try again or uncheck the email option to continue.', 'gpt3-ai-content-generator')], 400);
        }
        wp_send_json_success(['status' => $status]);
    }

    private static function finish_action(array $state): string
    {
        return 'aipkit_finish_' . ($state['run'] ?? '');
    }

    /** Both the dashboard POST and the assistant's background save finish the same selection once. */
    private static function complete()
    {
        $state = self::state();
        if (!wp_verify_nonce(self::post('aipkit_finish'), self::finish_action($state))
            || empty($state['goals']) || !in_array($state['status'] ?? '', ['pending', 'done'], true)) {
            return new \WP_Error('setup_changed', __('Setup changed or your session expired. Reload this page and try again.', 'gpt3-ai-content-generator'));
        }
        if ($state['status'] === 'done') { return false; }
        // Keep the validated form reference for Back. Never restore publication undo after finishing.
        $state['status'] = 'done';
        $state['finished'] = time();
        $state['bot_undo'] = null;
        if (!update_option(self::OPTION, $state, false)) {
            if ((self::state()['status'] ?? '') === 'done') { return false; }
            return new \WP_Error('setup_save_failed', __('Couldn’t save setup. Try again.', 'gpt3-ai-content-generator'));
        }
        delete_option(self::WELCOME);
        return true;
    }
    // phpcs:enable WordPress.Security.NonceVerification.Missing
}
