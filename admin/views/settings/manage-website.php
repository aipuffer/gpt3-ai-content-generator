<?php
if (!defined('ABSPATH')) { exit; }
use WPAICG\Mcp\{Identity,Store,Schema,Levels,Registry,Settings,Screens};
use WPAICG\Cloud\Connection;
if (!class_exists(Connection::class) || !class_exists(Identity::class) || !Connection::allowed()) { return; }
$aipkit_mcp_part = $aipkit_mcp_part ?? 'both';
$aipkit_mcp_active = Identity::active();
$aipkit_mcp_registration = Identity::registration();
$aipkit_mcp_paused = !empty(get_option('aipkit_mcp_settings', [])['paused']);
$aipkit_mcp_cloud = Connection::display();
$aipkit_mcp_unavailable = !empty($aipkit_mcp_cloud['connected']) && ($aipkit_mcp_cloud['status'] ?? '') === 'unavailable';
// Retained registration is manageable locally during an outage; it does not authorize assistant execution.
$aipkit_mcp_manageable = $aipkit_mcp_active || ($aipkit_mcp_unavailable && !empty($aipkit_mcp_registration['enabled'])
    && ($aipkit_mcp_registration['consent_version'] ?? '') === Store::CONSENT_VERSION
    && (Store::config()['instance_id'] ?? '') === ($aipkit_mcp_registration['instance_id'] ?? null));
global $wpdb;
$aipkit_mcp_grants_table = Schema::table('grants');
$aipkit_mcp_operations_table = Schema::table('operations');
// The grant timestamp is not maintained on every installation. Use the indexed operation history for this exact connection.
$aipkit_mcp_last_used = "(SELECT op.created_at FROM $aipkit_mcp_operations_table op WHERE op.grant_id = g.grant_id AND op.instance_id = g.instance_id ORDER BY op.created_at DESC LIMIT 1) AS last_used_at";
$aipkit_mcp_connected = false;
$aipkit_mcp_cloud_ready = $aipkit_mcp_cloud['connected'] && empty($aipkit_mcp_cloud['revoked']) && $aipkit_mcp_cloud['email_verified'] === true;
// The card's one-line summary, like the other connection cards. The most urgent state wins.
$aipkit_mcp_card_summary = '';
$aipkit_mcp_card_attention = false;
if ($aipkit_mcp_part !== 'pane' && $aipkit_mcp_manageable && Schema::ready()) {
    $aipkit_mcp_card_instance = $aipkit_mcp_registration['instance_id'] ?? '';
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Display current assistant/approval state; Schema allowlists tables and IDs are prepared; caching would hide new approvals or revocations.
    $aipkit_mcp_card_grants = (array) $wpdb->get_results($wpdb->prepare("SELECT grant_id, client_name, client_hint, access_level, state, $aipkit_mcp_last_used FROM $aipkit_mcp_grants_table g WHERE instance_id = %s AND (state IN ('active','paused') OR (state = 'pending' AND created_at > %d)) ORDER BY created_at DESC LIMIT 20", $aipkit_mcp_card_instance, time() - 600), ARRAY_A);
    foreach ($aipkit_mcp_card_grants as &$aipkit_mcp_card_grant) {
        $aipkit_mcp_card_grant['unattended'] = \WPAICG\Mcp\Levels::unattended($aipkit_mcp_card_grant['grant_id']);
    }
    unset($aipkit_mcp_card_grant);
    $aipkit_mcp_card_name = static function (array $aipkit_mcp_row): string {
        $aipkit_mcp_hints = \WPAICG\Mcp\Registry::DIRECTORY_CLIENTS;
        return $aipkit_mcp_row['client_name'] ?: ($aipkit_mcp_hints[$aipkit_mcp_row['client_hint']] ?? __('Your assistant', 'gpt3-ai-content-generator'));
    };
    $aipkit_mcp_card_live = array_values(array_filter($aipkit_mcp_card_grants, static function (array $aipkit_mcp_row): bool { return $aipkit_mcp_row['state'] !== 'pending'; }));
    $aipkit_mcp_connected = (bool) $aipkit_mcp_card_live;
    $aipkit_mcp_card_names = array_values(array_unique(array_map($aipkit_mcp_card_name, $aipkit_mcp_card_live)));
    $aipkit_mcp_card_approvals = count(\WPAICG\Mcp\Screens::pending_approvals());
    if ($aipkit_mcp_card_approvals > 0) {
        $aipkit_mcp_card_attention = true;
        /* translators: %s: number of publications waiting for approval. */
        $aipkit_mcp_card_summary = sprintf(_n('%s publication waiting for your approval', '%s publications waiting for your approval', $aipkit_mcp_card_approvals, 'gpt3-ai-content-generator'), number_format_i18n($aipkit_mcp_card_approvals));
    } elseif ($aipkit_mcp_card_review = count(\WPAICG\Mcp\Screens::needs_review())) {
        $aipkit_mcp_card_attention = true;
        /* translators: %s: number of interrupted website changes. */
        $aipkit_mcp_card_summary = sprintf(_n('%s change needs your review', '%s changes need your review', $aipkit_mcp_card_review, 'gpt3-ai-content-generator'), number_format_i18n($aipkit_mcp_card_review));
    } elseif ($aipkit_mcp_connected && $aipkit_mcp_paused) {
        $aipkit_mcp_card_attention = true;
        /* translators: %s: assistant names, such as "ChatGPT and Claude". */
        $aipkit_mcp_card_summary = sprintf(__('Changes paused · %s can still read posts', 'gpt3-ai-content-generator'), wp_sprintf_l('%l', $aipkit_mcp_card_names));
    } elseif (!$aipkit_mcp_connected) {
        $aipkit_mcp_card_attention = true;
        $aipkit_mcp_card_pending = array_values(array_filter($aipkit_mcp_card_grants, static function (array $aipkit_mcp_row): bool { return $aipkit_mcp_row['state'] === 'pending'; }));
        $aipkit_mcp_card_summary = $aipkit_mcp_card_pending
            /* translators: %s: assistant name, such as "ChatGPT". */
            ? sprintf(__('Finish setting up %s', 'gpt3-ai-content-generator'), $aipkit_mcp_card_name($aipkit_mcp_card_pending[0]))
            : __('Connect an assistant', 'gpt3-ai-content-generator');
    } else {
        $aipkit_mcp_card_access = [
            'read_only' => __('can read posts', 'gpt3-ai-content-generator'),
            'standard' => __('asks before publishing', 'gpt3-ai-content-generator'),
            'trusted' => __('publishes without asking', 'gpt3-ai-content-generator'),
            'content_editor' => __('can create drafts', 'gpt3-ai-content-generator'),
            'publisher' => __('asks before publishing', 'gpt3-ai-content-generator'),
        ];
        if (count($aipkit_mcp_card_live) === 1 && !empty($aipkit_mcp_card_live[0]['unattended'])) {
            $aipkit_mcp_card_access['trusted'] = __('runs supported changes without asking', 'gpt3-ai-content-generator');
        }
        $aipkit_mcp_card_parts = [wp_sprintf_l('%l', $aipkit_mcp_card_names)];
        if (count($aipkit_mcp_card_live) === 1 && isset($aipkit_mcp_card_access[$aipkit_mcp_card_live[0]['access_level']])) {
            $aipkit_mcp_card_parts[] = $aipkit_mcp_card_access[$aipkit_mcp_card_live[0]['access_level']];
        }
        $aipkit_mcp_card_last_used = max(array_map('intval', array_column($aipkit_mcp_card_live, 'last_used_at')) ?: [0]);
        if ($aipkit_mcp_card_last_used > 0) {
            /* translators: %s: time since an assistant last used the site, such as "2 hours". */
            $aipkit_mcp_card_parts[] = sprintf(__('used %s ago', 'gpt3-ai-content-generator'), human_time_diff($aipkit_mcp_card_last_used));
        }
        $aipkit_mcp_card_summary = implode(' · ', $aipkit_mcp_card_parts);
    }
}
if ($aipkit_mcp_unavailable) {
    $aipkit_mcp_card_summary = __('Temporarily unavailable', 'gpt3-ai-content-generator');
    $aipkit_mcp_card_attention = true;
}
// Settings renders the card in Connections and the pane in the AI Puffer Cloud panel's Website tab; a refresh
// renders both, and the script takes each from the same response.
$aipkit_mcp_pane_approvals = $aipkit_mcp_part !== 'card' ? \WPAICG\Mcp\Screens::pending_approvals() : [];
$aipkit_mcp_pane_review = $aipkit_mcp_part !== 'card' ? count(\WPAICG\Mcp\Screens::needs_review()) : 0;
?>
<?php if ($aipkit_mcp_part !== 'pane') : ?>
<div id="aipkit_manage_website" class="aipkit_settings_part aipkit_settings_integration_group" data-aipkit-settings-autosave-exclude="true">
<header class="aipkit_settings_integration_group_header"><h4 class="aipkit_settings_group_title"><?php esc_html_e('Website management', 'gpt3-ai-content-generator'); ?></h4></header>
<div class="aipkit_settings_provider_cards aipkit_settings_integration_cards">
<article class="aipkit_settings_provider_card" data-mcp-card data-aipkit-provider-connected="<?php echo $aipkit_mcp_connected ? 'true' : 'false'; ?>">
    <div class="aipkit_settings_provider_card_main">
        <span class="aipkit_settings_provider_logo<?php echo $aipkit_mcp_card_attention ? ' is-attention' : ''; ?>" aria-hidden="true"><span class="dashicons dashicons-admin-site-alt3"></span></span>
        <div class="aipkit_settings_provider_card_text">
            <div class="aipkit_settings_provider_card_title"><h4 class="aipkit_settings_provider_name"><?php esc_html_e('Manage my website', 'gpt3-ai-content-generator'); ?></h4></div>
            <p class="aipkit_settings_provider_card_status"><?php if ($aipkit_mcp_card_summary !== '') : ?><span class="aipkit_settings_provider_summary<?php echo $aipkit_mcp_card_attention ? ' is-attention' : ''; ?>"><?php echo esc_html($aipkit_mcp_card_summary); ?></span><?php else : ?><span class="aipkit_settings_provider_status aipkit_settings_provider_status--disconnected"><?php esc_html_e('Off', 'gpt3-ai-content-generator'); ?></span><span class="aipkit_settings_provider_tagline"><?php esc_html_e('Let your assistant read and publish posts.', 'gpt3-ai-content-generator'); ?></span><?php endif; ?></p>
        </div>
        <?php if (!$aipkit_mcp_manageable && !$aipkit_mcp_unavailable) : ?>
            <?php // Off: each button opens the website sheet and starts that assistant's Set up, as on the Dashboard. ?>
            <span class="aipkit_mcp_card_start">
                <?php foreach (\WPAICG\Mcp\Registry::WEB_ASSISTANTS as $aipkit_mcp_start => $aipkit_mcp_start_name) : ?>
                    <button type="button" class="aipkit_settings_provider_card_connect" data-aipkit-provider-settings-open="cloud" data-aipkit-cloud-open="website" data-aipkit-website-start="<?php echo esc_attr($aipkit_mcp_start); ?>" aria-haspopup="dialog" aria-controls="aipkit_cloud_panel"><?php
                        /* translators: %s: assistant name, such as "ChatGPT". */
                        echo esc_html(sprintf(__('Connect %s', 'gpt3-ai-content-generator'), $aipkit_mcp_start_name));
                    ?></button>
                <?php endforeach; ?>
            </span>
        <?php endif; ?>
        <?php // The same AI Puffer Cloud panel as the AI provider card, opened on its Website tab. ?>
        <button type="button" class="aipkit_settings_provider_card_action" data-aipkit-provider-settings-open="cloud" data-aipkit-cloud-open="website" aria-haspopup="dialog" aria-controls="aipkit_cloud_panel"><span class="screen-reader-text"><?php esc_html_e('Manage my website', 'gpt3-ai-content-generator'); ?></span><span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span></button>
    </div>
</article>
</div>
</div>
<?php endif; ?>
<?php if ($aipkit_mcp_part !== 'card') : ?>
<div id="aipkit_cloud_website" class="aipkit_cloud_website" data-aipkit-settings-autosave-exclude="true">
    <input type="hidden" data-mcp-nonce value="<?php echo esc_attr(wp_create_nonce('aipkit_mcp_settings')); ?>">
    <p class="aipkit_cloud_notice aipkit_cloud_notice--info" data-mcp-feedback role="status" aria-live="polite" tabindex="-1" hidden></p>
    <?php
    // One model per sheet. Never expose another administrator’s setup link or a grant secret.
    $aipkit_mcp_rows = [];
    $aipkit_mcp_previous = [];
    $aipkit_mcp_instance = $aipkit_mcp_registration['instance_id'] ?? '';
    $aipkit_mcp_now = time();
    if ($aipkit_mcp_instance && Schema::ready()) {
        $aipkit_mcp_retry = (array) get_option('aipkit_mcp_revoke_retry', []);
        $aipkit_mcp_ids = array_keys($aipkit_mcp_retry);
        $aipkit_mcp_where = $aipkit_mcp_ids ? ' OR grant_id IN (' . implode(',', array_fill(0, count($aipkit_mcp_ids), '%s')) . ')' : '';
        // Only recent unfinished links need a final status check. Never let old attempts displace active assistants.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema allowlists the table. The generated IN list contains only placeholders.
        $aipkit_mcp_rows = (array) $wpdb->get_results($wpdb->prepare("SELECT grant_id, client_name, client_hint, access_level, state, wp_user_id, wp_user_login, $aipkit_mcp_last_used, created_at FROM $aipkit_mcp_grants_table g WHERE instance_id = %s AND (state IN ('active','paused') OR (state = 'pending' AND created_at > %d) $aipkit_mcp_where) ORDER BY created_at, grant_id", array_merge([$aipkit_mcp_instance, $aipkit_mcp_now - HOUR_IN_SECONDS], $aipkit_mcp_ids)), ARRAY_A);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only previously authorized apps show Reconnect.
        $aipkit_mcp_previous = (array) $wpdb->get_col($wpdb->prepare("SELECT DISTINCT client_hint FROM $aipkit_mcp_grants_table WHERE instance_id = %s AND state = 'revoked' AND connection_id <> ''", $aipkit_mcp_instance));
    }
    $aipkit_mcp_user = wp_get_current_user();
    $aipkit_mcp_users = [$aipkit_mcp_user->ID => $aipkit_mcp_user->display_name];
    if (current_user_can('manage_options') && $aipkit_mcp_cloud_ready) {
        foreach (get_users(['capability' => 'edit_posts', 'fields' => ['ID', 'user_login', 'display_name'], 'number' => 200, 'orderby' => 'login']) as $aipkit_mcp_actor) {
            $aipkit_mcp_users[$aipkit_mcp_actor->ID] = $aipkit_mcp_actor->display_name === $aipkit_mcp_actor->user_login
                ? $aipkit_mcp_actor->user_login : $aipkit_mcp_actor->display_name . ' (' . $aipkit_mcp_actor->user_login . ')';
        }
    }
    $aipkit_mcp_records = [];
    $aipkit_mcp_grouped = get_transient(Store::setup_key($aipkit_mcp_instance, get_current_user_id()))['ids'] ?? [];
    $aipkit_mcp_expired = [];
    foreach ($aipkit_mcp_rows as $aipkit_mcp_row) {
        $aipkit_mcp_id = $aipkit_mcp_row['grant_id'];
        $aipkit_mcp_hint = $aipkit_mcp_row['client_hint'];
        $aipkit_mcp_actor = (int) $aipkit_mcp_row['wp_user_id'];
        $aipkit_mcp_level = $aipkit_mcp_row['access_level'];
        // Rows arrive oldest first. A later attempt for the same setup supersedes an expired one.
        $aipkit_mcp_slot = $aipkit_mcp_actor . ':' . $aipkit_mcp_hint . ':' . $aipkit_mcp_level;
        if (isset($aipkit_mcp_expired[$aipkit_mcp_slot])) {
            unset($aipkit_mcp_records[$aipkit_mcp_expired[$aipkit_mcp_slot]], $aipkit_mcp_expired[$aipkit_mcp_slot]);
        }
        $aipkit_mcp_record = [
            'id' => $aipkit_mcp_id, 'state' => $aipkit_mcp_row['state'], 'app' => $aipkit_mcp_hint,
            'name' => Registry::DIRECTORY_CLIENTS[$aipkit_mcp_hint] ?? ($aipkit_mcp_row['client_name'] ?: __('More apps', 'gpt3-ai-content-generator')),
            'actor' => $aipkit_mcp_actor, 'user' => $aipkit_mcp_row['wp_user_login'],
            'level' => $aipkit_mcp_level, 'label' => Registry::level_label($aipkit_mcp_level),
        ];
        if ($aipkit_mcp_row['state'] === 'pending') {
            $aipkit_mcp_record['own'] = Settings::setup_owner($aipkit_mcp_id, $aipkit_mcp_actor) === get_current_user_id();
            $aipkit_mcp_record['until'] = (int) $aipkit_mcp_row['created_at'] + 600;
            if (in_array($aipkit_mcp_id, $aipkit_mcp_grouped, true)) { $aipkit_mcp_record['grouped'] = true; }
            if ($aipkit_mcp_record['until'] <= $aipkit_mcp_now) {
                if (!$aipkit_mcp_record['own']) { continue; }
                $aipkit_mcp_expired[$aipkit_mcp_slot] = $aipkit_mcp_id;
            }
            if ($aipkit_mcp_record['own'] && $aipkit_mcp_record['until'] > $aipkit_mcp_now) {
                $aipkit_mcp_record['link'] = (string) get_transient('aipkit_mcp_connect_' . $aipkit_mcp_id);
            }
        } elseif ($aipkit_mcp_row['state'] !== 'revoked') {
            $aipkit_mcp_record['target'] = Levels::pending($aipkit_mcp_id)['target'] ?? '';
            $aipkit_mcp_record['previous'] = $aipkit_mcp_level === 'trusted' && !Levels::unattended($aipkit_mcp_id);
            /* translators: %s: elapsed time since the assistant last used this website. */
            $aipkit_mcp_record['used'] = $aipkit_mcp_row['last_used_at'] ? sprintf(__('Last request %s ago', 'gpt3-ai-content-generator'), human_time_diff((int) $aipkit_mcp_row['last_used_at'])) : '';
        }
        $aipkit_mcp_records[$aipkit_mcp_id] = $aipkit_mcp_record;
    }
    $aipkit_mcp_model = [
        'rows' => array_values($aipkit_mcp_records), 'previous' => $aipkit_mcp_previous, 'now' => $aipkit_mcp_now,
        'enabled' => $aipkit_mcp_manageable, 'paused' => $aipkit_mcp_manageable && $aipkit_mcp_paused,
        'unavailable' => $aipkit_mcp_unavailable, 'verified' => $aipkit_mcp_cloud_ready,
        'address' => Settings::connection_issue(), 'defaultLevel' => Registry::DEFAULT_LEVEL,
        'apps' => Registry::WEB_ASSISTANTS, 'levels' => array_combine(Registry::LEVELS, array_map([Registry::class, 'level_label'], Registry::LEVELS)),
        'actor' => get_current_user_id(), 'users' => $aipkit_mcp_users,
        'server' => Store::config()['mcp_url'] ?? 'https://mcp.aipuffer.org/mcp',
        'usage' => admin_url('admin.php?page=wpaicg&aipkit_module=stats&aipkit_stats_tab=website'),
        'approvals' => count($aipkit_mcp_pane_approvals), 'review' => $aipkit_mcp_pane_review,
        'requestUrl' => $aipkit_mcp_pane_approvals ? Screens::request_url($aipkit_mcp_pane_approvals[0]['operation_id']) : '',
        'reviewUrl' => $aipkit_mcp_pane_review ? Screens::review_url() : '',
        /* translators: %s: WordPress website address. */
        'prompt' => sprintf(__('Use AI Puffer to show the website name and address for %s. Do not change anything.', 'gpt3-ai-content-generator'), untrailingslashit(home_url())),
    ];
    ?>
    <div class="aipkit_mcp_focus" data-mcp-model="<?php echo esc_attr(wp_json_encode($aipkit_mcp_model)); ?>"></div>
    <template data-mcp-terms><?php Settings::render_connection_terms('aipkit_mcp_legal'); ?></template>
    <template data-mcp-report><?php Settings::render_connection_check(); ?></template>
    <?php if ($aipkit_mcp_model['address']) : ?><template data-mcp-address><?php Settings::render_connection_notice(); ?></template><?php endif; ?>
</div>
<?php endif; ?>
