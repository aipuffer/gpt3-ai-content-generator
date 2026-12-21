<?php


namespace WPAICG\PublicFrontend;

use WPAICG\Chat\Frontend\Assets as ChatAssetsOrchestrator;
use WPAICG\Includes\AIPKit_Shared_Assets_Manager;
use WPAICG\AIForms\Frontend\AIPKit_AI_Form_Shortcode;
use WPAICG\aipkit_dashboard;

if (! defined('ABSPATH')) {
    exit;
}

/**
* The public-facing functionality of the plugin.
* Loads the public bundles needed by forms and chatbots.
*/
class WP_AI_Content_Generator_Public
{
    private $version;
    private $is_public_main_js_enqueued = false;


    /**
    * Register public-specific hooks.
    */
    public function init_hooks()
    {
        $this->version = defined('WPAICG_VERSION') ? WPAICG_VERSION : '1.9.15';

        add_action('wp_enqueue_scripts', [$this, 'enqueue_assets']); // Combined for styles & scripts
        $this->initialize_chat_assets();
    }

    /**
    * Initialize Chat Frontend Assets handler if chat module is enabled.
    */
    private function initialize_chat_assets()
    {
        $dashboard_path = WPAICG_PLUGIN_DIR . 'classes/admin/dashboard.php';
        if (file_exists($dashboard_path)) {
            if (!class_exists('\\WPAICG\\aipkit_dashboard')) {
                require_once $dashboard_path;
            }
            if (class_exists('\\WPAICG\\aipkit_dashboard')) {
                $modules = aipkit_dashboard::get_module_settings();
                $is_chat_enabled = !empty($modules['chat_bot']);

                if ($is_chat_enabled) {
                    $chat_assets_orchestrator_path = WPAICG_PLUGIN_DIR . 'classes/chatbot/assets.php';
                    if (file_exists($chat_assets_orchestrator_path)) {
                        if (!class_exists(ChatAssetsOrchestrator::class)) {
                            require_once $chat_assets_orchestrator_path;
                        }
                        if (class_exists(ChatAssetsOrchestrator::class)) {
                            $chat_assets = new ChatAssetsOrchestrator();
                            $chat_assets->register_hooks();
                        }
                    }
                }
            }
        }
    }

    /**
    * Register and enqueue stylesheets and scripts for the public-facing side.
    */
    public function enqueue_assets()
    {
        AIPKit_AI_Form_Shortcode::register_public_assets();
        global $post;
        $content = $post instanceof \WP_Post ? $post->post_content : '';
        $force_forms = apply_filters('aipkit_enqueue_public_ai_forms_assets', false);
        if ($force_forms || has_shortcode($content, 'aipkit_ai_form') || has_block('aipkit/ai-form', $content)) {
            AIPKit_AI_Form_Shortcode::enqueue_public_assets();
        }

        $public_main_js_handle = 'aipkit-public-main';
        if (!wp_script_is($public_main_js_handle, 'registered')) {
            wp_register_script($public_main_js_handle, WPAICG_PLUGIN_URL . 'dist/js/public-main.bundle.js', [], $this->version, true);
        }

        $chat_assets_needed = class_exists(ChatAssetsOrchestrator::class) && (ChatAssetsOrchestrator::$shortcode_rendered || ChatAssetsOrchestrator::$site_wide_injection_needed);

        if ($chat_assets_needed && !$this->is_public_main_js_enqueued) {
            if (!wp_script_is($public_main_js_handle, 'enqueued')) {
                wp_enqueue_script($public_main_js_handle);
            }
            if (class_exists(AIPKit_Shared_Assets_Manager::class)) {
                AIPKit_Shared_Assets_Manager::attach_public_asset_urls($public_main_js_handle);
            }
            $this->is_public_main_js_enqueued = true;
        }
    }
}
