<?php
/**
 * First-run setup screen. Steps are toggled client-side (admin/js/onboarding/onboarding.js);
 * setup actions use aipkit_onboarding; account email changes use the Freemius handler.
 */
if (!defined('ABSPATH')) {
    exit;
}

$aipkit_setup = \WPAICG\Admin\Onboarding::view_data();
// Match renderPower's initial state so resumed setup does not flash other paths.
$aipkit_setup_state = \WPAICG\Admin\Onboarding::state();
$aipkit_setup_saved_goals = (array) ($aipkit_setup_state['goals'] ?? []);
$aipkit_setup_clients = \WPAICG\Mcp\Registry::DIRECTORY_CLIENTS;
$aipkit_setup_website = in_array('website', $aipkit_setup_saved_goals, true);
$aipkit_setup_address_blocked = \WPAICG\Mcp\Settings::connection_issue() !== '';
$aipkit_setup_connection_blocked = \WPAICG\Mcp\Settings::connection_blocked();
// Website first: with other tools picked too, a site that can't be reached goes straight to them.
$aipkit_setup_website_flow = $aipkit_setup_website && (count($aipkit_setup_saved_goals) === 1 || (!$aipkit_setup_address_blocked && !$aipkit_setup_connection_blocked && empty($aipkit_setup_state['website_later'])));
$aipkit_setup_power = !$aipkit_setup_website_flow && in_array($aipkit_setup_state['power'] ?? '', ['key', 'later'], true) ? $aipkit_setup_state['power'] : 'cloud';
$aipkit_setup_key_provider = isset($aipkit_setup['providers'][$aipkit_setup['key_provider']]) ? $aipkit_setup['key_provider'] : array_key_first($aipkit_setup['providers']);
$aipkit_setup_key_saved = $aipkit_setup['has_provider_key'][$aipkit_setup_key_provider];
$aipkit_setup_site_host = (string) wp_parse_url(home_url('/'), PHP_URL_HOST);
$aipkit_setup_website_ready = $aipkit_setup['cloud']['connected'] && $aipkit_setup['cloud']['websiteReady'];
$aipkit_setup_card = $aipkit_setup['cloud']['allowanceOffer'];
$aipkit_setup_combined = $aipkit_setup_website && isset($aipkit_setup_card['combinedLabel']);
// Show the chooser as soon as the account is ready, including on a pending return.
$aipkit_setup_show_choices = $aipkit_setup_website_flow && $aipkit_setup_website_ready && !$aipkit_setup_address_blocked && !$aipkit_setup_connection_blocked && !in_array('active', array_column($assistants ?? [], 'state'), true);
$aipkit_setup_wait_for_address = $aipkit_setup_website_flow && $aipkit_setup_address_blocked && !$aipkit_setup['cloud']['connected'] && !$aipkit_setup['cloud']['pendingEmail'];
$aipkit_setup_icons = [
    'website' => 'M3 4h18v16H3zM3 8h18M7 6h.01M10 6h.01M8 12l-2 2 2 2M16 12l2 2-2 2M13 11l-2 6',
    'chatbot' => 'M21 12a8 8 0 0 1-11.6 7.1L4 20l1-4.6A8 8 0 1 1 21 12z',
    'forms' => 'M4 5h16v14H4zM8 9h8M8 13h5',
    'ai' => 'M12 3l2.5 6.5L21 12l-6.5 2.5L12 21l-2.5-6.5L3 12l6.5-2.5z',
];
$aipkit_setup_titles = [
    'chatbot' => __('Set up your chatbot', 'gpt3-ai-content-generator'),
    'forms' => __('Set up AI Forms', 'gpt3-ai-content-generator'),
];
$aipkit_setup_tools = array_values(array_diff($aipkit_setup_saved_goals, ['website']));
$aipkit_setup_title = count($aipkit_setup_tools) === 1 ? $aipkit_setup_titles[$aipkit_setup_tools[0]] : __('Choose how to run your AI tools', 'gpt3-ai-content-generator');
$aipkit_setup_icon = static function (string $path, int $size = 22, string $stroke = 'currentColor', string $width = '1.8'): void {
    printf(
        '<svg width="%1$d" height="%1$d" viewBox="0 0 24 24" fill="none" stroke="%2$s" stroke-width="%3$s" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="%4$s"></path></svg>',
        (int) $size, esc_attr($stroke), esc_attr($width), esc_attr($path)
    );
};
$aipkit_setup_external = static function () use ($aipkit_setup_icon): void {
    $aipkit_setup_icon('M14 4h6v6m0-6L10 14M10 5H6a2 2 0 0 0-2 2v11a2 2 0 0 0 2 2h11a2 2 0 0 0 2-2v-4', 16);
    echo '<span class="aipkit-setup__sr">' . esc_html__('(opens in a new tab)', 'gpt3-ai-content-generator') . '</span>';
};
$aipkit_setup_check = 'M5 12l5 5 9-10';
$aipkit_setup_tool_nav = static function (): void {
    $later = __('Do this later', 'gpt3-ai-content-generator');
    ?>
            <div class="aipkit-setup__nav">
                <button type="button" class="aipkit-setup__link" data-action="back"><?php esc_html_e('Back', 'gpt3-ai-content-generator'); ?></button>
                <button type="button" class="aipkit-setup__link" data-action="done" data-next-tool="<?php echo esc_attr($later); ?>"><?php echo esc_html($later); ?></button>
            </div>
<?php };
?>
<div class="aipkit-setup" id="aipkit-setup" data-site-host="<?php echo esc_attr($aipkit_setup_site_host); ?>" data-website-address-blocked="<?php echo $aipkit_setup_address_blocked ? 'true' : 'false'; ?>" data-website-connection-blocked="<?php echo $aipkit_setup_connection_blocked ? 'true' : 'false'; ?>" data-step="<?php echo $aipkit_setup['resume'] ? 'connect' : 'goals'; ?>" data-website="<?php echo $aipkit_setup_website_flow ? 'true' : 'false'; ?>" data-power="<?php echo esc_attr($aipkit_setup_power); ?>" data-cloud-ready="<?php echo $aipkit_setup['cloud']['ready'] ? 'true' : 'false'; ?>" data-website-ready="<?php echo $aipkit_setup['cloud']['websiteReady'] ? 'true' : 'false'; ?>" data-cloud-pending="<?php echo $aipkit_setup['cloud']['pendingEmail'] ? 'true' : 'false'; ?>" data-cloud="<?php echo $aipkit_setup['cloud']['connected'] ? 'connected' : 'none'; ?>">
    <?php
    // A URL fragment isn't sent to PHP. Pick the goal screen before the saved step can paint.
    wp_print_inline_script_tag("if (location.hash === '#start') document.getElementById('aipkit-setup').dataset.step = 'goals';");
    ?>
    <header class="aipkit-setup__brand">
        <img class="aipkit-setup__logo" src="<?php echo esc_url(WPAICG_LOGO_URL); ?>" width="29" height="29" alt="">
        <span><?php esc_html_e('AI Puffer', 'gpt3-ai-content-generator'); ?></span>
    </header>
    <main class="aipkit-setup__main">
        <div class="aipkit-setup__error" role="alert" hidden></div>

        <section class="aipkit-setup__step" data-step="goals">
            <div class="aipkit-setup__head">
                <h1 id="aipkit-setup-question"><?php esc_html_e('What would you like to do?', 'gpt3-ai-content-generator'); ?></h1>
                <span id="aipkit-setup-hint" hidden><?php esc_html_e('Choose one or more.', 'gpt3-ai-content-generator'); ?></span>
            </div>
            <div class="aipkit-setup__goals" role="group" aria-labelledby="aipkit-setup-question" aria-describedby="aipkit-setup-hint">
                <button type="button" data-goal="website" aria-pressed="<?php echo in_array('website', $aipkit_setup_saved_goals, true) ? 'true' : 'false'; ?>">
                    <span class="aipkit-setup__art" aria-hidden="true">
                        <svg viewBox="0 0 200 146" fill="white">
                            <g transform="rotate(-5 98 75)">
                                <rect x="20" y="21" width="156" height="108" rx="12"/>
                                <path fill="#f0f7ff" d="M20 41v-8q0-12 12-12h132q12 0 12 12v8z"/>
                                <path stroke="#dcecff" d="M20 41h156"/>
                                <circle cx="33" cy="31" r="2.5" fill="#438bff"/><circle cx="42" cy="31" r="2.5" fill="#78bcff"/><circle cx="51" cy="31" r="2.5" fill="#a0daff"/>
                                <g stroke-linecap="round" stroke-width="7">
                                    <path stroke="#bbdaff" d="M39 69h44"/><path stroke="#e3efff" d="M39 80h35"/>
                                    <path stroke="#387afa" stroke-width="10" d="M41 101h24"/>
                                </g>
                                <rect x="100" y="57" width="60" height="51" rx="7" fill="#e5f4ff"/>
                                <circle cx="142" cy="71" r="6" fill="#76caff"/>
                                <path fill="#91caff" d="M100 90l16-15q3-3 6 0l31 33h-46q-7 0-7-7z"/>
                                <path fill="#498aff" d="M118 108l23-23q3-3 6 0l13 13v3q0 7-7 7z"/>
                            </g>
                            <path fill="#245de5" stroke="white" stroke-width="3.5" stroke-linejoin="round" d="M153 109q-1-4 3-2l27 13q3 2-1 4l-10 2-5 12q-1 3-3 0z"/>
                        </svg>
                    </span>
                    <span class="aipkit-setup__tile-body">
                        <strong><?php esc_html_e('Connect my AI to WordPress (MCP)', 'gpt3-ai-content-generator'); ?></strong>
                        <span><?php esc_html_e('Manage your website through conversation. Edit pages, publish posts, manage plugins and troubleshoot issues simply by asking.', 'gpt3-ai-content-generator'); ?></span>
                        <span class="aipkit-setup__clients">
                            <?php foreach ($aipkit_setup_clients as $aipkit_client => $aipkit_name) : ?>
                                <span data-client="<?php echo esc_attr($aipkit_client); ?>">
                                    <span class="aipkit-setup__app"></span><?php echo esc_html($aipkit_name); ?>
                                </span>
                            <?php endforeach; ?>
                        </span>
                    </span>
                </button>
                <button type="button" data-goal="chatbot" data-setup-title="<?php echo esc_attr($aipkit_setup_titles['chatbot']); ?>" aria-pressed="<?php echo in_array('chatbot', $aipkit_setup_saved_goals, true) ? 'true' : 'false'; ?>">
                    <span class="aipkit-setup__art" aria-hidden="true">
                        <svg viewBox="0 0 200 146" fill="white">
                            <g transform="rotate(-5 83 51)">
                                <path d="M49 17h68q24 0 24 24v20q0 24-24 24H61L45 95q-4 2-4-3v-8Q25 80 25 61V41q0-24 24-24"/>
                                <path d="M49 40h62" stroke="#bbdaff" stroke-linecap="round" stroke-width="7"/>
                                <path d="M49 54h40" stroke="#d7eaff" stroke-linecap="round" stroke-width="7"/>
                            </g>
                            <linearGradient id="aipkit-setup-bubble" x2="1" y2="1"><stop stop-color="#4e9aff"/><stop offset="1" stop-color="#1d55e6"/></linearGradient>
                            <g transform="rotate(7 127 90)">
                                <path fill="url(#aipkit-setup-bubble)" d="M102 59h51q24 0 24 24v14q0 19-16 23v8q0 5-4 3l-16-10h-39q-24 0-24-24V83q0-24 24-24"/>
                                <circle cx="110" cy="90" r="5"/><circle cx="127" cy="90" r="5"/><circle cx="144" cy="90" r="5"/>
                            </g>
                        </svg>
                    </span>
                    <span class="aipkit-setup__tile-body">
                        <strong><?php esc_html_e('Add an AI chatbot', 'gpt3-ai-content-generator'); ?></strong>
                        <span><?php esc_html_e('Teach your chatbot about your website so it can answer visitors’ questions and provide 24/7 customer support.', 'gpt3-ai-content-generator'); ?></span>
                    </span>
                </button>
                <button type="button" data-goal="forms" data-setup-title="<?php echo esc_attr($aipkit_setup_titles['forms']); ?>" aria-pressed="<?php echo in_array('forms', $aipkit_setup_saved_goals, true) ? 'true' : 'false'; ?>">
                    <span class="aipkit-setup__art" aria-hidden="true">
                        <svg viewBox="0 0 200 146" fill="white">
                            <g transform="rotate(-7 96 73)">
                                <rect x="44" y="11" width="105" height="124" rx="12"/>
                                <rect x="59" y="28" width="46" height="7" rx="3.5" fill="#3891f2"/>
                                <g fill="#eef8ff" stroke="#bfddf5"><rect x="59" y="46" width="75" height="16" rx="4"/><rect x="59" y="70" width="75" height="16" rx="4"/></g>
                                <rect x="59" y="99" width="49" height="17" rx="5" fill="#418afd"/>
                            </g>
                            <circle cx="149" cy="102" r="21" fill="#097fae" stroke="white" stroke-width="3"/>
                            <path d="M142 102l5 5 10-9" fill="none" stroke="white" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                    </span>
                    <span class="aipkit-setup__tile-body">
                        <strong><?php esc_html_e('Create AI forms', 'gpt3-ai-content-generator'); ?></strong>
                        <span><?php esc_html_e('Let visitors enter a few details and get personalized recommendations, estimates, emails or other AI-generated results.', 'gpt3-ai-content-generator'); ?></span>
                    </span>
                </button>
            </div>
            <div class="aipkit-setup__nav">
                <button type="button" class="aipkit-setup__link" data-action="skip" aria-keyshortcuts="Escape" title="<?php esc_attr_e('Esc', 'gpt3-ai-content-generator'); ?>"><?php esc_html_e('Skip setup', 'gpt3-ai-content-generator'); ?></button>
                <button type="button" class="aipkit-setup__btn" data-action="save-goals" <?php echo $aipkit_setup_saved_goals ? '' : 'disabled'; ?>><?php esc_html_e('Continue', 'gpt3-ai-content-generator'); ?></button>
            </div>
        </section>

        <section class="aipkit-setup__step" data-step="connect" <?php echo $aipkit_setup['resume'] ? '' : 'hidden'; ?>>
            <div class="aipkit-setup__head">
                <h1 data-connect-title><?php echo esc_html($aipkit_setup_website_flow ? __('Connect your assistant', 'gpt3-ai-content-generator') : $aipkit_setup_title); ?></h1>
            </div>
            <div class="aipkit-setup__flow" data-connection-flow>
                <div class="aipkit-setup__flow-step" data-flow-step="site" data-state="<?php echo $aipkit_setup_address_blocked ? 'blocked' : 'complete'; ?>" <?php echo $aipkit_setup_website_flow ? '' : 'hidden'; ?>>
                    <span class="aipkit-setup__flow-num" data-site-num aria-hidden="true"><?php echo $aipkit_setup_address_blocked ? '!' : '✓'; ?></span>
                    <div class="aipkit-setup__flow-body">
                        <p class="aipkit-setup__flow-title" data-site-title><?php echo esc_html($aipkit_setup_address_blocked ? __('Public HTTPS address needed', 'gpt3-ai-content-generator') : __('Website address', 'gpt3-ai-content-generator')); ?></p>
                        <span class="aipkit-setup__muted"><?php echo esc_html($aipkit_setup_site_host); ?></span>
                        <?php if ($aipkit_setup_address_blocked) : ?>
                            <p class="aipkit-setup__muted" data-address-note><?php echo esc_html(\WPAICG\Mcp\Settings::connection_issue()); ?></p>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="aipkit-setup__flow-step" data-flow-step="email" data-state="<?php echo $aipkit_setup_website_ready ? 'complete' : ($aipkit_setup_wait_for_address ? 'locked' : 'current'); ?>">
                    <span class="aipkit-setup__flow-num" data-email-num aria-hidden="true"><?php echo $aipkit_setup_website_ready ? '✓' : '2'; ?></span>
                    <div class="aipkit-setup__flow-body">
                        <p class="aipkit-setup__flow-title" data-flow-email-title><?php echo esc_html($aipkit_setup_website_ready ? __('Account ready', 'gpt3-ai-content-generator') : ($aipkit_setup['cloud']['pendingEmail'] ? __('Confirm your email', 'gpt3-ai-content-generator') : __('Verify your email', 'gpt3-ai-content-generator'))); ?></p>
                        <p class="aipkit-setup__muted" data-flow-email-summary <?php echo $aipkit_setup_website_ready ? '' : 'hidden'; ?>><?php echo esc_html($aipkit_setup['cloud']['email']); ?></p>
                        <div data-flow-email-content <?php echo ($aipkit_setup_website_flow && $aipkit_setup_website_ready) || $aipkit_setup_wait_for_address ? 'hidden' : ''; ?>>
                            <div class="aipkit-setup__options" data-ai-options <?php echo $aipkit_setup_website_flow && $aipkit_setup_website_ready ? 'hidden' : ''; ?>>
                                <div class="aipkit-setup__option<?php echo $aipkit_setup_power === 'cloud' ? ' is-on' : ''; ?>" data-power-option="cloud">
                                    <button type="button" class="aipkit-setup__option-head" data-action="power" data-power="cloud">
                                        <span class="aipkit-setup__radio"></span>
                                        <span class="aipkit-setup__option-text" data-cloud-offer <?php echo $aipkit_setup_website_flow ? 'hidden' : ''; ?>>
                                            <span class="aipkit-setup__offer-label"><?php echo esc_html($aipkit_setup_combined ? $aipkit_setup_card['combinedLabel'] : $aipkit_setup_card['label']); ?></span>
                                            <span class="aipkit-setup__offer-amount"><?php echo esc_html($aipkit_setup_combined ? $aipkit_setup_card['combinedAmount'] : $aipkit_setup_card['amount']); ?></span>
                                            <span class="aipkit-setup__muted" data-offer-description><?php echo esc_html($aipkit_setup_card['description']); ?></span>
                                        </span>
                                    </button>
                                    <div class="aipkit-setup__option-body">
                                        <?php // One confirmation card for pending signup and connected accounts awaiting verification; buttons reuse existing account controls. ?>
                                        <div class="aipkit-setup__inbox" data-inbox role="status" aria-live="polite">
                                            <span class="aipkit-setup__inbox-icon" aria-hidden="true"><?php $aipkit_setup_icon('M3 6h18v12H3zM3 7l9 6 9-6', 24, 'currentColor', '1.8'); ?></span>
                                            <strong class="aipkit-setup__inbox-title"><?php esc_html_e('Check your inbox', 'gpt3-ai-content-generator'); ?></strong>
                                            <p class="aipkit-setup__muted"><?php printf(
                                                /* translators: %s: email address awaiting confirmation. */
                                                esc_html__('Confirm %s', 'gpt3-ai-content-generator'),
                                                '<strong data-inbox-email>' . esc_html($aipkit_setup['cloud']['email']) . '</strong>'
                                            ); ?><button type="button" class="aipkit-setup__link" data-action="inbox-change" aria-label="<?php esc_attr_e('Use a different email', 'gpt3-ai-content-generator'); ?>"><?php esc_html_e('Change', 'gpt3-ai-content-generator'); ?></button></p>
                                            <div class="aipkit_verify_actions">
                                                <button type="button" class="aipkit-setup__btn" data-action="inbox-confirm"><?php esc_html_e('I’ve verified my email', 'gpt3-ai-content-generator'); ?></button>
                                                <button type="button" class="aipkit-setup__link" data-action="inbox-resend" data-security="<?php echo esc_attr($aipkit_setup['cloud']['resendNonce']); ?>" <?php echo $aipkit_setup['cloud']['connected'] && !$aipkit_setup['cloud']['resendNonce'] ? 'hidden' : ''; ?>><?php esc_html_e('Resend email', 'gpt3-ai-content-generator'); ?></button>
                                            </div>
                                            <p class="aipkit-setup__inbox-fine">
                                                <span role="status"><span data-inbox-note hidden></span><span><?php esc_html_e('Open the link in your email. We’ll check when you return.', 'gpt3-ai-content-generator'); ?></span></span>
                                            </p>
                                        </div>
                                        <button type="button" class="aipkit-setup__link aipkit-setup__inbox-back" data-action="inbox-back"><?php esc_html_e('← Back to inbox', 'gpt3-ai-content-generator'); ?></button>
                                        <p class="aipkit-setup__cloud-message" data-cloud-message role="status" <?php echo $aipkit_setup['cloud']['message'] === '' || $aipkit_setup['cloud']['pendingEmail'] ? 'hidden' : ''; ?>><?php echo esc_html($aipkit_setup['cloud']['message']); ?></p>
                                        <?php echo \WPAICG\Cloud\Connection::account_email_html(true, true); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Shared renderer escapes every value. ?>
                                        <div data-cloud-show="none">
                                            <label class="aipkit-setup__field" data-cloud-email-field <?php echo $aipkit_setup['registered'] ? 'hidden' : ''; ?>><?php esc_html_e('Email', 'gpt3-ai-content-generator'); ?>
                                                <input class="aipkit-setup__input" type="email" data-field="cloud_email" autocomplete="email" value="<?php echo esc_attr($aipkit_setup['cloud']['email']); ?>" required>
                                            </label>
                                            <div data-cloud-consent>
                                                <input type="checkbox" class="aipkit-setup__consent-explicit" id="aipkit-setup-consent" data-field="consent">
                                                <div>
                                                    <label class="aipkit-setup__consent-explicit" for="aipkit-setup-consent"><?php printf(
                                                        /* translators: 1: AI Puffer terms link. 2: AI Puffer privacy policy link. */
                                                        esc_html__('I agree to connect this site to AI Puffer Cloud under the %1$s and %2$s.', 'gpt3-ai-content-generator'),
                                                        '<a href="' . esc_url(\WPAICG\Cloud\Connection::TERMS_URL) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('terms', 'gpt3-ai-content-generator') . '</a>',
                                                        '<a href="' . esc_url(\WPAICG\Cloud\Connection::PRIVACY_URL) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('privacy policy', 'gpt3-ai-content-generator') . '</a>'
                                                    ); ?></label>
                                                    <span class="aipkit-setup__consent-implied" data-website-terms="<?php echo esc_attr(\WPAICG\Mcp\Store::CONSENT_VERSION); ?>"><?php printf(
                                                        /* translators: 1: AI Puffer terms link. 2: AI Puffer privacy policy link. */
                                                        esc_html__('By continuing, you agree to our Cloud and MCP %1$s and %2$s.', 'gpt3-ai-content-generator'),
                                                        '<a href="' . esc_url(\WPAICG\Cloud\Connection::TERMS_URL) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('terms', 'gpt3-ai-content-generator') . '</a>',
                                                        '<a href="' . esc_url(\WPAICG\Cloud\Connection::PRIVACY_URL) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('privacy policy', 'gpt3-ai-content-generator') . '</a>'
                                                    ); ?></span>
                                                    <?php echo \WPAICG\Cloud\Connection::privacy_details_html(true, true); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Renderer escapes all values. ?>
                                                </div>
                                            </div>
                                            <label class="aipkit-setup__consent aipkit-setup__consent--minor" data-cloud-marketing <?php echo $aipkit_setup['registered'] ? 'hidden' : ''; ?>><input type="checkbox" data-field="marketing"> <?php esc_html_e('Email me product updates, tips and occasional offers.', 'gpt3-ai-content-generator'); ?></label>
                                            <div class="aipkit-setup__cloud-actions">
                                                <button type="button" class="aipkit-setup__btn" data-action="cloud" disabled><?php echo esc_html($aipkit_setup_website_flow || $aipkit_setup['cloud']['pendingEmail'] ? __('Send verification link', 'gpt3-ai-content-generator') : __('Connect for free', 'gpt3-ai-content-generator')); ?></button>
                                            </div>
                                        </div>
                                        <button type="button" class="aipkit-setup__btn aipkit-setup__btn--ghost" data-action="retry-cloud" <?php echo !$aipkit_setup['cloud']['retry'] ? 'hidden' : ''; ?>><?php esc_html_e('Retry', 'gpt3-ai-content-generator'); ?></button>
                                    </div>
                                </div>

                                <div class="aipkit-setup__option<?php echo $aipkit_setup_power === 'key' ? ' is-on' : ''; ?>" data-power-option="key" <?php echo $aipkit_setup_website_flow ? 'hidden' : ''; ?>>
                                    <button type="button" class="aipkit-setup__option-head" data-action="power" data-power="key">
                                        <span class="aipkit-setup__radio"></span>
                                        <span class="aipkit-setup__option-text">
                                            <span class="aipkit-setup__option-title"><?php esc_html_e('I have my own API key', 'gpt3-ai-content-generator'); ?></span>
                                            <span class="aipkit-setup__muted"><?php esc_html_e('OpenAI, Anthropic, Google, OpenRouter, DeepSeek or xAI. You pay the provider directly.', 'gpt3-ai-content-generator'); ?></span>
                                        </span>
                                    </button>
                                    <div class="aipkit-setup__option-body">
                                        <div class="aipkit-setup__key">
                                            <label><?php esc_html_e('Provider', 'gpt3-ai-content-generator'); ?>
                                                <select class="aipkit-setup__input" data-field="provider">
                                                    <?php foreach ($aipkit_setup['providers'] as $aipkit_provider => $aipkit_provider_label) : ?>
                                                        <option value="<?php echo esc_attr($aipkit_provider); ?>" data-has-key="<?php echo $aipkit_setup['has_provider_key'][$aipkit_provider] ? 'true' : 'false'; ?>" <?php selected($aipkit_setup_key_provider, $aipkit_provider); ?>><?php echo esc_html($aipkit_provider_label); ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </label>
                                            <div class="aipkit-setup__key-field">
                                                <label for="aipkit-setup-key"><?php esc_html_e('API key', 'gpt3-ai-content-generator'); ?></label>
                                                <span id="aipkit-setup-key-status" data-key-message role="status"><?php echo $aipkit_setup_key_saved ? '(' . esc_html__('Saved', 'gpt3-ai-content-generator') . ')' : ''; ?></span>
                                                <input id="aipkit-setup-key" class="aipkit-setup__input" type="password" autocomplete="off" data-field="api_key" aria-describedby="aipkit-setup-key-status" placeholder="<?php echo $aipkit_setup_key_saved ? '••••••••••••••••' : esc_attr__('Paste your key', 'gpt3-ai-content-generator'); ?>">
                                            </div>
                                            <button type="button" class="aipkit-setup__btn" data-action="key" <?php disabled(!$aipkit_setup_key_saved); ?>><?php esc_html_e('Check key', 'gpt3-ai-content-generator'); ?></button>
                                        </div>
                                    </div>
                                </div>

                                <button type="button" class="aipkit-setup__option aipkit-setup__option-head<?php echo $aipkit_setup_power === 'later' ? ' is-on' : ''; ?>" data-power-option="later" data-action="power" data-power="later" <?php echo $aipkit_setup_website_flow ? 'hidden' : ''; ?>>
                                    <span class="aipkit-setup__radio"></span>
                                    <span class="aipkit-setup__option-text">
                                        <span class="aipkit-setup__option-title aipkit-setup__option-title--sm"><?php esc_html_e('Set this up later', 'gpt3-ai-content-generator'); ?></span>
                                        <span class="aipkit-setup__muted"><?php esc_html_e('You can connect AI later in Settings.', 'gpt3-ai-content-generator'); ?></span>
                                    </span>
                                </button>
                            </div>
                            <?php if (!$aipkit_setup['registered'] && !$aipkit_setup['cloud']['pendingEmail']) : ?>
                                <div class="aipkit-setup__updates" data-updates-optin <?php echo $aipkit_setup_website_flow ? 'hidden' : ''; ?>>
                                    <label class="aipkit-setup__consent"><input type="checkbox" data-field="updates"> <?php esc_html_e('Email me product updates, tips and occasional offers.', 'gpt3-ai-content-generator'); ?></label>
                                    <?php echo \WPAICG\Cloud\Connection::privacy_details_html(false, true); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Renderer escapes all values. ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <div class="aipkit-setup__flow-step" data-flow-step="connect" data-state="<?php echo $aipkit_setup_website_ready ? 'current' : 'locked'; ?>" <?php echo $aipkit_setup_website_flow ? '' : 'hidden'; ?>>
                    <span class="aipkit-setup__flow-num" data-connect-num aria-hidden="true">3</span>
                    <div class="aipkit-setup__flow-body">
                        <p class="aipkit-setup__flow-title" data-flow-connect-title role="status" aria-atomic="true"><?php esc_html_e('Connect an assistant', 'gpt3-ai-content-generator'); ?></p>
                        <div data-assistant-setup <?php echo $aipkit_setup_show_choices ? '' : 'hidden'; ?>>
                            <div data-onboarding-assistant>
                                <span id="aipkit-setup-new-tab" hidden><?php esc_html_e('Opens in a new tab', 'gpt3-ai-content-generator'); ?></span>
                                <div class="aipkit-setup__picks">
                                    <?php foreach ($aipkit_setup_clients as $aipkit_client => $aipkit_name) : ?>
                                        <button type="button" class="aipkit-setup__pick" data-action="assistant-add" data-assistant="<?php echo esc_attr($aipkit_client); ?>" aria-describedby="aipkit-setup-new-tab" aria-controls="aipkit-assistant-panel" aria-expanded="false">
                                            <span class="aipkit-setup__app" aria-hidden="true"></span>
                                            <strong><?php
                                                /* translators: %s: assistant name. */
                                                printf(esc_html__('Add to %s', 'gpt3-ai-content-generator'), esc_html($aipkit_name));
                                            ?></strong>
                                        </button>
                                    <?php endforeach; ?>
                                    <button type="button" class="aipkit-setup__pick" data-action="assistant-add" data-assistant="other" aria-describedby="aipkit-setup-new-tab" aria-expanded="false" aria-controls="aipkit-assistant-panel">
                                        <strong><?php esc_html_e('More apps', 'gpt3-ai-content-generator'); ?></strong>
                                    </button>
                                </div>
                            </div>
                            <?php \WPAICG\Mcp\Settings::render_assistant_instructions(); ?>
                            <div data-assistant-terms <?php echo $aipkit_setup['cloud']['websiteTermsAccepted'] ? 'hidden' : ''; ?>>
                                <?php \WPAICG\Mcp\Settings::render_connection_terms('aipkit-setup__muted'); ?>
                            </div>
                        </div>
                        <div data-onboarding-connection-check hidden>
                            <p class="aipkit-setup__muted" data-check-message role="status"></p>
                            <div class="aipkit-setup__row">
                                <button type="button" class="aipkit-setup__btn aipkit-setup__btn--ghost" data-action="check-connection"><?php esc_html_e('Check again', 'gpt3-ai-content-generator'); ?></button>
                                <a class="aipkit-setup__link" href="https://aipower.org/docs/start/install/#if-it-doesnt-connect" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Get help', 'gpt3-ai-content-generator'); ?></a>
                            </div>
                            <div data-check-results></div>
                        </div>
                        <div data-website-first-request <?php echo $aipkit_setup_show_choices ? '' : 'hidden'; ?>>
                            <p data-website-hint hidden></p>
                            <strong id="aipkit-first-prompt"><?php esc_html_e('Your first prompt', 'gpt3-ai-content-generator'); ?></strong>
                            <div class="aipkit-setup__prompt">
                                <p data-website-prompt><?php echo esc_html(sprintf(
                                    /* translators: %s: the current website address, including any installation path. */
                                    __('Use AI Puffer to get the WordPress site overview for %s. Tell me the site name, active theme, WordPress version and installed plugins. If you can’t read it through AI Puffer, say so. Don’t make any changes.', 'gpt3-ai-content-generator'), home_url('/')
                                )); ?></p>
                                <button type="button" class="aipkit-setup__btn aipkit-setup__btn--ghost" data-action="copy-website-prompt" aria-describedby="aipkit-first-prompt" aria-live="polite"><?php esc_html_e('Copy', 'gpt3-ai-content-generator'); ?></button>
                            </div>
                            <p data-website-verification role="status" hidden>
                                <?php esc_html_e('We couldn’t check your request.', 'gpt3-ai-content-generator'); ?>
                                <button type="button" class="aipkit-setup__link" data-action="retry-website-verification"><?php esc_html_e('Try again', 'gpt3-ai-content-generator'); ?></button>
                            </p>
                        </div>
                    </div>
                </div>
            </div>
            <div class="aipkit-setup__nav">
                <button type="button" class="aipkit-setup__link" data-action="back"><?php esc_html_e('Back', 'gpt3-ai-content-generator'); ?></button>
                <button type="button" class="aipkit-setup__btn" data-action="after-connect" <?php echo $aipkit_setup_website_flow ? 'hidden' : ''; ?> disabled><?php esc_html_e('Continue', 'gpt3-ai-content-generator'); ?></button>
                <button type="button" class="aipkit-setup__link" data-action="website-later" <?php echo $aipkit_setup_website_flow ? '' : 'hidden'; ?>><?php esc_html_e('Do this later', 'gpt3-ai-content-generator'); ?></button>
            </div>
        </section>

        <div class="aipkit-setup__preparing" tabindex="-1" role="status" aria-atomic="true">
            <div class="aipkit-setup__typing" aria-hidden="true">
                <svg data-prep-chat width="42" height="42" viewBox="0 0 42 42" fill="currentColor">
                    <path d="M4 15a10 10 0 0 1 10-10h14a10 10 0 0 1 10 10v7a10 10 0 0 1-10 10H18L9 38v-7.3A10 10 0 0 1 4 22Z"/>
                    <g fill="white">
                        <circle cx="13" cy="19" r="2.3"/><circle cx="21" cy="19" r="2.3"/><circle cx="29" cy="19" r="2.3"/>
                    </g>
                </svg>
                <span data-prep-form><?php $aipkit_setup_icon($aipkit_setup_icons['forms'], 42); ?></span>
            </div>
            <h1 data-prep-chat><?php esc_html_e('Getting your chatbot ready', 'gpt3-ai-content-generator'); ?></h1>
            <h1 data-prep-form><?php esc_html_e('Getting your form ready', 'gpt3-ai-content-generator'); ?></h1>
            <span data-prep-form data-form-name></span>
            <span data-connecting><?php esc_html_e('Checking your connection…', 'gpt3-ai-content-generator'); ?></span>
            <span data-reading><?php esc_html_e('Reading your website…', 'gpt3-ai-content-generator'); ?></span>
            <span data-writing><?php esc_html_e('Writing your greeting and questions…', 'gpt3-ai-content-generator'); ?></span>
        </div>

        <section class="aipkit-setup__step aipkit-setup__chat-step" data-step="try-chat" hidden>
            <div class="aipkit-setup__chat-copy">
                <h1 data-chat-title>
                    <span><?php esc_html_e('Try your chatbot', 'gpt3-ai-content-generator'); ?></span>
                    <span><?php esc_html_e('Meet your new chatbot', 'gpt3-ai-content-generator'); ?></span>
                    <span data-chat-success><?php esc_html_e('Your chatbot is live!', 'gpt3-ai-content-generator'); ?><svg aria-hidden="true" width="33" height="32" viewBox="0 0 36 36" fill="none">
                        <path d="M9 12 12 4M18 17l8-6M19 25l8 1" stroke="#3f5fe8" stroke-width="3.5" stroke-linecap="round"/>
                        <path d="M23 3l.7 2.3L26 6l-2.3.7L23 9l-.7-2.3L20 6l2.3-.7L23 3Z" fill="#f66530"/>
                        <circle cx="32" cy="18" r="2" fill="#ef5724"/>
                    </svg></span>
                </h1>
                <p data-chat-intro><?php esc_html_e('Ask a question your visitors might have.', 'gpt3-ai-content-generator'); ?></p>
                <p><?php esc_html_e('You can teach it more, change the model and customize its appearance anytime.', 'gpt3-ai-content-generator'); ?></p>
            </div>
            <?php // The real chatbot, loaded when this step opens so it uses the connection chosen above. ?>
            <div class="aipkit-setup__chat">
                <div class="aipkit-setup__chat-status" data-chat-status>
                    <p data-chat-message role="status"><?php esc_html_e('Loading your chatbot…', 'gpt3-ai-content-generator'); ?></p>
                    <button type="button" class="aipkit-setup__btn aipkit-setup__btn--ghost" data-action="load-chat" hidden><?php esc_html_e('Try again', 'gpt3-ai-content-generator'); ?></button>
                </div>
                <div class="aipkit-setup__chat-widget" data-chat-widget></div>
            </div>
            <div class="aipkit-setup__chat-details" hidden>
                <h2 id="aipkit-chat-details-title"><?php esc_html_e('Current setup', 'gpt3-ai-content-generator'); ?></h2>
                <ul class="aipkit-setup__ticks" aria-labelledby="aipkit-chat-details-title">
                    <?php foreach (['site', 'model', 'billing', 'key'] as $aipkit_setup_detail) : ?>
                        <li data-chat-detail="<?php echo esc_attr($aipkit_setup_detail); ?>" hidden>
                            <?php $aipkit_setup_icon($aipkit_setup_check, 18, '#1d7a45', '2.4'); ?>
                            <span></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <div class="aipkit-setup__publish">
                <p id="aipkit-setup-replacement" hidden></p>
                <button type="button" class="aipkit-setup__btn" data-action="publish-bot" disabled><?php esc_html_e('Add to my site', 'gpt3-ai-content-generator'); ?></button>
                <div class="aipkit-setup__published" hidden>
                    <a class="aipkit-setup__btn aipkit-setup__btn--ghost" href="<?php echo esc_url(home_url('/')); ?>" target="_blank" rel="noopener">
                        <?php esc_html_e('Try the chatbot on my site', 'gpt3-ai-content-generator'); ?>
                        <?php $aipkit_setup_icon('M14 4h6v6m0-6L10 14M10 5H6a2 2 0 0 0-2 2v11a2 2 0 0 0 2 2h11a2 2 0 0 0 2-2v-4', 18, 'currentColor', '1.9'); ?>
                        <span class="aipkit-setup__sr"><?php esc_html_e('(opens in a new tab)', 'gpt3-ai-content-generator'); ?></span>
                    </a>
                    <button type="button" class="aipkit-setup__link" data-action="undo-bot" hidden><?php esc_html_e('Undo', 'gpt3-ai-content-generator'); ?></button>
                </div>
                <p class="aipkit-setup__sr" data-bot-status role="status"></p>
                <p data-bot-error role="alert" hidden></p>
            </div>
            <?php $aipkit_setup_tool_nav(); ?>
        </section>

        <section class="aipkit-setup__step" data-step="try-forms" hidden>
            <div class="aipkit-setup__head">
                <h1><?php esc_html_e('Pick a form to start with', 'gpt3-ai-content-generator'); ?></h1>
            </div>
            <div class="aipkit-setup__templates" data-templates>
                <?php foreach ([
                    'form_names' => [__('Product name generator', 'gpt3-ai-content-generator'), __('Visitors describe a product and get name ideas.', 'gpt3-ai-content-generator'), 'M12 3l2.6 5.6L20 11l-5.4 2.4L12 19l-2.6-5.6L4 11l5.4-2.4z'],
                    'form_email' => [__('Email writer', 'gpt3-ai-content-generator'), __('Turns a few notes into a polished email.', 'gpt3-ai-content-generator'), 'M4 6h16v12H4zM4 7l8 6 8-6'],
                    'form_recipe' => [__('Recipe from ingredients', 'gpt3-ai-content-generator'), __('Suggests a recipe from what visitors have at home.', 'gpt3-ai-content-generator'), 'M6 13h12l-1 7H7zM8 13a4 4 0 1 1 8 0M12 3v2'],
                ] as $aipkit_template => $aipkit_template_text) : ?>
                    <button type="button" class="aipkit-setup__card" data-template="<?php echo esc_attr($aipkit_template); ?>">
                        <span class="aipkit-setup__card-icon"><?php $aipkit_setup_icon($aipkit_template_text[2], 22, '#3f5fe8'); ?></span>
                        <strong><?php echo esc_html($aipkit_template_text[0]); ?></strong>
                        <span class="aipkit-setup__muted"><?php echo esc_html($aipkit_template_text[1]); ?></span>
                        <span class="aipkit-setup__card-cta"><?php esc_html_e('Use this template', 'gpt3-ai-content-generator'); ?></span>
                    </button>
                <?php endforeach; ?>
            </div>
            <div class="aipkit-setup__result" data-template-result hidden>
                <p class="aipkit-setup__result-text" data-result-message role="status"></p>
                <div class="aipkit-setup__row">
                    <a class="aipkit-setup__btn aipkit-setup__btn--ghost" data-result-primary href="#" target="_blank" rel="noopener"></a>
                    <a class="aipkit-setup__btn aipkit-setup__btn--ghost" data-result-secondary href="#" target="_blank" rel="noopener"></a>
                </div>
            </div>
            <?php $aipkit_setup_tool_nav(); ?>
        </section>

        <section class="aipkit-setup__step" data-step="done" hidden>
            <div class="aipkit-setup__head">
                <h1><span data-done-heading></span><span data-done-spark hidden><svg aria-hidden="true" width="33" height="32" viewBox="0 0 36 36" fill="none"><path d="M9 12 12 4M18 17l8-6M19 25l8 1" stroke="currentColor" stroke-width="3.5" stroke-linecap="round"/><path d="M23 3l.7 2.3L26 6l-2.3.7L23 9l-.7-2.3L20 6l2.3-.7L23 3Z" fill="#f66530"/><circle cx="32" cy="18" r="2" fill="#ef5724"/></svg></span></h1>
                <p class="aipkit-setup__muted" data-done-note hidden></p>
            </div>
            <ul class="aipkit-setup__done-rows" role="list">
                <?php foreach ($aipkit_setup_icons as $aipkit_goal => $aipkit_path) : ?>
                    <li class="aipkit-setup__done-row" data-done-row="<?php echo esc_attr($aipkit_goal); ?>" hidden>
                        <span class="aipkit-setup__done-tile"><?php $aipkit_setup_icon($aipkit_path); ?></span>
                        <div class="aipkit-setup__done-text"><strong data-done-title></strong><span data-done-status></span></div>
                        <div class="aipkit-setup__row">
                            <?php if ($aipkit_goal === 'website') : ?>
                                <a class="aipkit-setup__btn aipkit-setup__btn--ghost" data-action="done-open" data-done-activity href="<?php echo esc_url(admin_url('admin.php?page=wpaicg&aipkit_module=stats&aipkit_stats_tab=website')); ?>" hidden></a>
                                <button type="button" class="aipkit-setup__btn aipkit-setup__btn--ghost" data-action="finish" hidden><span data-finish-label></span><?php $aipkit_setup_external(); ?></button>
                                <a class="aipkit-setup__btn" data-action="website-connect" data-done-connect href="<?php echo esc_url(admin_url('admin.php?page=wpaicg&aipkit_module=settings&aipkit_settings_page=connections')); ?>" hidden></a>
                            <?php elseif ($aipkit_goal === 'chatbot') : ?>
                                <a class="aipkit-setup__btn aipkit-setup__btn--ghost" data-done-site href="<?php echo esc_url(home_url('/')); ?>" target="_blank" rel="noopener noreferrer"><span><?php esc_html_e('Try on my site', 'gpt3-ai-content-generator'); ?></span><?php $aipkit_setup_external(); ?></a>
                                <a class="aipkit-setup__btn aipkit-setup__btn--ghost" data-action="done-open" data-done-chatbot href="<?php echo esc_url(admin_url('admin.php?page=wpaicg&aipkit_module=chatbot')); ?>"></a>
                            <?php elseif ($aipkit_goal === 'forms') : ?>
                                <a class="aipkit-setup__btn aipkit-setup__btn--ghost" data-action="done-open" data-done-forms href="<?php echo esc_url(admin_url('admin.php?page=wpaicg&aipkit_module=ai-forms')); ?>"></a>
                                <a class="aipkit-setup__btn aipkit-setup__btn--ghost" data-done-preview target="_blank" rel="noopener noreferrer" hidden><?php esc_html_e('Preview draft', 'gpt3-ai-content-generator'); ?><?php $aipkit_setup_external(); ?></a>
                            <?php else : ?>
                                <a class="aipkit-setup__btn" data-action="done-open" data-done-ai href="<?php echo esc_url(admin_url('admin.php?page=wpaicg&aipkit_module=settings&aipkit_settings_page=ai')); ?>"><?php esc_html_e('Connect AI', 'gpt3-ai-content-generator'); ?></a>
                            <?php endif; ?>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
            <div class="aipkit-setup__next" data-done-next hidden>
                <div class="aipkit-setup__row">
                    <strong id="aipkit-next-prompt" data-done-next-title></strong>
                    <a class="aipkit-setup__link" href="https://aipower.org/docs/cookbook/" target="_blank" rel="noopener noreferrer"><span><?php esc_html_e('All recipes', 'gpt3-ai-content-generator'); ?></span><?php $aipkit_setup_external(); ?></a>
                </div>
                <div class="aipkit-setup__prompt">
                    <p data-next-prompt></p>
                    <button type="button" class="aipkit-setup__btn aipkit-setup__btn--ghost" data-action="next-prompt" aria-describedby="aipkit-next-prompt" aria-live="polite"><?php esc_html_e('Copy', 'gpt3-ai-content-generator'); ?></button>
                </div>
            </div>
            <p class="aipkit-setup__muted" data-done-key hidden></p>
            <p class="aipkit-setup__muted" data-updates-pending hidden><?php esc_html_e('Check your inbox to confirm your request for product emails.', 'gpt3-ai-content-generator'); ?></p>
            <div class="aipkit-setup__nav aipkit-setup__finish">
                <button type="button" class="aipkit-setup__link" data-action="add-tool" hidden><?php $aipkit_setup_icon('M12 5v14M5 12h14', 16); ?><span><?php esc_html_e('Set up another tool', 'gpt3-ai-content-generator'); ?></span></button>
                <form method="post" data-finish-form hidden><input type="hidden" name="aipkit_finish"></form>
                <button type="button" class="aipkit-setup__btn" data-action="dashboard"><?php esc_html_e('Go to dashboard', 'gpt3-ai-content-generator'); ?></button>
            </div>
        </section>
    </main>
</div>
