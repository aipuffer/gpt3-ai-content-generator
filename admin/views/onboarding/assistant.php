<?php
/**
 * First connection, rendered by Settings::render_assistant_instructions().
 */
if (!defined('ABSPATH')) {
    exit;
}
$aipkit_help = static function (string $href): void {
    ?> <a href="<?php echo esc_url($href); ?>" target="_blank" rel="noopener noreferrer" aria-describedby="aipkit-setup-new-tab"><?php esc_html_e('Need help?', 'gpt3-ai-content-generator'); ?></a><?php
};
?>
<div class="aipkit-setup__assist" id="aipkit-assistant-panel" data-assistant-panel hidden
    data-invalid="<?php esc_attr_e('Invalid connection link. Try connecting again.', 'gpt3-ai-content-generator'); ?>"
    data-expired="<?php esc_attr_e('Start again for a new 10-minute link.', 'gpt3-ai-content-generator'); ?>"
    data-popup="<?php esc_attr_e('Allow pop-ups for this site, then select the assistant again.', 'gpt3-ai-content-generator'); ?>">
    <div data-assistant-recovery></div>
    <ol class="aipkit-setup__app-steps" role="list" data-assistant-directions>
        <li>
            <div class="aipkit-setup__client-guides" aria-live="polite">
                <p data-client-guide="chatgpt" inert><?php
                    /* translators: 1: Install plugin button, 2: Connect button. */
                    $say(__('In ChatGPT, select %1$s if prompted, then %2$s.', 'gpt3-ai-content-generator'), __('Install plugin', 'gpt3-ai-content-generator'), __('Connect', 'gpt3-ai-content-generator'));
                ?></p>
                <p data-client-guide="claude" inert><?php
                    /* translators: %s: Connect button. */
                    $say(__('In Claude, select %s and continue to sign in.', 'gpt3-ai-content-generator'), __('Connect', 'gpt3-ai-content-generator'));
                ?></p>
                <p data-client-guide="gemini" inert><?php
                    /* translators: 1: Next button, 2: Connect button. */
                    $say(__('In Gemini, select %1$s, review the sharing notice, then select %2$s.', 'gpt3-ai-content-generator'), __('Next', 'gpt3-ai-content-generator'), __('Connect', 'gpt3-ai-content-generator'));
                ?></p>
            </div>
        </li>
        <li><p><?php
            /* translators: %s: Allow button. */
            $say(__('Choose %s when AI Puffer asks for access to your website.', 'gpt3-ai-content-generator'), __('Allow', 'gpt3-ai-content-generator'));
        ?></p></li>
        <li data-primary-check>
            <div class="aipkit-setup__client-guides" data-primary-next>
                <?php foreach (['chatgpt', 'claude'] as $aipkit_client) : ?>
                    <p data-client-guide="<?php echo esc_attr($aipkit_client); ?>" inert><?php
                        esc_html_e('After approval, select AI Puffer in your chat and send the prompt below.', 'gpt3-ai-content-generator');
                        $aipkit_help('https://aipower.org/docs/start/connect-' . $aipkit_client . '/');
                    ?></p>
                <?php endforeach; ?>
                <p data-client-guide="gemini" inert><?php
                    /* translators: %s: Connect button. */
                    $say(__('In Gemini, select %s again to save. In Chat, choose Auto, type @, select AI Puffer and send the prompt below.', 'gpt3-ai-content-generator'), __('Connect', 'gpt3-ai-content-generator'));
                    $aipkit_help('https://support.google.com/gemini/answer/17209137');
                ?></p>
                <div data-assistant-notice hidden>
                    <p class="aipkit-setup__flow-title" data-assistant-title role="status" hidden></p>
                    <p data-assistant-text aria-live="polite" hidden></p>
                </div>
            </div>
            <div class="aipkit-setup__row aipkit-setup__assist-actions" data-assistant-handoff>
                <button type="button" class="aipkit-setup__btn" data-action="assistant-again" hidden></button>
                <span role="status" data-assistant-waiting hidden></span>
                <button type="button" class="aipkit-setup__btn aipkit-setup__btn--ghost" data-action="check-assistant" aria-describedby="aipkit-approval-result" hidden><?php esc_html_e('Check connection', 'gpt3-ai-content-generator'); ?></button>
                <span id="aipkit-approval-result" role="status" aria-atomic="true" data-assistant-result></span>
            </div>
        </li>
    </ol>
</div>
