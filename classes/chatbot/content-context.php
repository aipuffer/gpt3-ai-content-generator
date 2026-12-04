<?php
/**
 * Chatbot page eligibility and permission-aware content snippets.
 */

namespace WPAICG\Chat\Core\ContentAware;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Checks page location and the supported post-type filter.
 *
 * @param int $post_id The post ID passed from the frontend.
 * @return bool True if the context is suitable, false otherwise.
 */
function is_suitable_page(int $post_id): bool {
     if ($post_id <= 0) {
        return false;
     }

     $post = get_post($post_id);
     if (!$post) {
         return false;
     }

     $front_page_id = (int) get_option('page_on_front');
     $posts_page_id = (int) get_option('page_for_posts');

     if ($post_id === $front_page_id || $post_id === $posts_page_id) {
        return false;
     }

     $allowed_post_types = apply_filters('aipkit_content_aware_post_types', ['post', 'page', 'product']);
     if (!in_array($post->post_type, $allowed_post_types, true)) {
        return false;
     }
     return true;
}

/**
 * Logic for the get_content_snippet static method of AIPKit_Content_Aware.
 *
 * @param int $post_id The ID of the post/page.
 * @return string|null The formatted content snippet or null if not applicable/found.
 */
function get_content_snippet(int $post_id): ?string {
    if (!is_suitable_page($post_id)) {
        return null;
    }

    $post = get_post($post_id);
    if (!$post || !in_array($post->post_status, ['publish', 'private'])) {
        return null;
    }

    // A frontend-supplied post ID must not bypass WordPress read access.
    if (post_password_required($post)
        || ($post->post_status === 'private' && !current_user_can('read_post', $post_id))) {
        return null;
    }

    $content = '';
    if (has_excerpt($post)) {
        $content = trim(get_the_excerpt($post));
    }

    if (empty($content) && !empty($post->post_content)) {
         $content_raw = $post->post_content;
         // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WordPress content filter.
         $content_filtered = apply_filters('the_content', $content_raw);
         $content_stripped = wp_strip_all_tags(strip_shortcodes($content_filtered));
         $content = trim(preg_replace('/\s+/', ' ', $content_stripped));
         // MAX_EXCERPT_LENGTH is a constant in the class, access it via class name
         $content = mb_substr($content, 0, \WPAICG\Chat\Core\AIPKit_Content_Aware::MAX_EXCERPT_LENGTH);
    }

    if (empty($content)) {
        return null;
    }

    return sprintf(
        "## Current Page Content Snippet:\n%s\n##\n",
        $content
    );
}

namespace WPAICG\Chat\Core;

/**
 * Provides readable page snippets for chatbot context.
 */
class AIPKit_Content_Aware {

    const MAX_EXCERPT_LENGTH = 1500;

    /** Current public facts for products already learned by the selected knowledge stores.
     * No external requests, writes, catalog-wide content load or additional AI call.
     */
    public static function product_context(string $query, array $settings): string {
        if (($settings['enable_vector_store'] ?? '0') !== '1' || !function_exists('wc_get_product')) return '';
        $providers = [
            'openai' => ['OpenAI', 'openai_vector_store_ids'],
            'local' => ['Local', 'local_store_ids'],
            'pinecone' => ['Pinecone', 'pinecone_index_name'],
            'qdrant' => ['Qdrant', 'qdrant_collection_names'],
            'chroma' => ['Chroma', 'chroma_collection_names'],
        ];
        $provider = $providers[$settings['vector_store_provider'] ?? ''] ?? null;
        if (!$provider) return '';
        $stores = array_slice(array_values(array_filter(array_map('strval', (array) ($settings[$provider[1]] ?? [])))), 0, 20);
        if (!$stores) return '';
        // Ignore conversational words; candidates are title matches, never inferred products.
        $stopwords = array_merge(explode(',', (string) __('about,after,again,also,before,being,between,both,could,does,each,from,have,here,into,just,more,most,much,only,other,over,same,some,such,than,that,their,them,then,there,these,they,this,those,through,under,very,want,were,what,when,where,which,while,with,would,your', 'gpt3-ai-content-generator')), ['price','prices','cost','product','products','please','tell','show','information','details','buy','purchase','stock','shipping','image','images','photo','photos','link','links']);
        preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}-]{3,}/u', mb_strtolower(mb_substr($query, 0, 1000)), $words);
        $terms = array_slice(array_values(array_diff(array_unique($words[0]), $stopwords)), 0, 8);
        if (!$terms) return '';
        global $wpdb;
        $table = $wpdb->prefix . 'aipkit_vector_data_source';
        $matches = []; $values = [];
        foreach ($terms as $term) {
            $matches[] = '(p.post_title LIKE %s)';
            $values[] = '%' . $wpdb->esc_like($term) . '%';
        }
        $score = implode(' + ', $matches);
        $placeholders = implode(',', array_fill(0, count($stores), '%s'));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Only fixed identifiers/expressions; all search/store values are prepared.
        $ids = $wpdb->get_col($wpdb->prepare("SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type = 'product' AND p.post_status = 'publish' AND p.post_password = '' AND ({$score}) > 0 AND EXISTS (SELECT 1 FROM {$table} k WHERE k.post_id = p.ID AND k.provider = %s AND k.vector_store_id IN ({$placeholders}) AND k.status IN ('indexed','success','skipped_already_indexed')) ORDER BY ({$score}) DESC, CHAR_LENGTH(p.post_title), p.ID LIMIT 6", ...array_merge($values, [$provider[0]], $stores, $values)));
        $facts = [];
        foreach ($ids as $id) {
            $product = wc_get_product($id);
            $fact = self::public_product_facts($product);
            if (!$fact) continue;
            // A substring alone (e.g. eagle/sea-eagle is OK, acorn/acornish is not)
            // is not sufficient evidence of a requested product name.
            $name = mb_strtolower($fact['name']);
            $matched = false;
            foreach ($terms as $term) {
                if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($term, '/') . '(?![\p{L}\p{N}])/u', $name)) $matched = true;
            }
            if (!$matched) continue;
            if ($product->is_type('grouped')) {
                $children = $product->get_children();
                $fact['listed_items_total'] = count($children);
                foreach (array_slice($children, 0, 8) as $child_id) {
                    $child = self::public_product_facts(wc_get_product($child_id), true);
                    if ($child) $fact['listed_items'][] = $child;
                }
            }
            // Keep extra context small even for grouped catalogs with long attributes.
            while (strlen(wp_json_encode($fact)) > 8000 && !empty($fact['listed_items'])) {
                array_pop($fact['listed_items']);
            }
            if (strlen(wp_json_encode(array_merge($facts, [$fact]))) > 10000) break;
            $facts[] = $fact;
            if (count($facts) === 3) break;
        }
        return $facts ? "\nCurrent WooCommerce product records (" . gmdate('Y-m-d H:i:s') . " UTC):\n" . wp_json_encode($facts, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '';
    }

    /** Public storefront values; no private metadata or guessed quantity discounts. */
    private static function public_product_facts($product, bool $brief = false): array {
        if (!$product || $product->get_status() !== 'publish' || !$product->is_visible()) return [];
        $post = get_post($product->get_id());
        if (!$post || $post->post_password !== '') return [];
        $plain = static function ($text, $limit) {
            return mb_substr(trim(preg_replace('/\s+/u', ' ', html_entity_decode(wp_strip_all_tags(strip_shortcodes((string) $text)), ENT_QUOTES | ENT_HTML5, 'UTF-8'))), 0, $limit);
        };
        $facts = [
            'id' => $product->get_id(), 'name' => $plain($product->get_name(), 250),
            'url' => $product->get_permalink(), 'type' => $product->get_type(),
            'sku' => $plain($product->get_sku(), 100), 'currency' => get_woocommerce_currency(),
            'availability' => $product->get_stock_status(),
            'price_display' => $plain(preg_replace('/<\/?(?:del|ins)\b[^>]*>/i', ' ', $product->get_price_html()), 500),
            'description' => $plain($product->get_short_description() ?: $product->get_description(), $brief ? 400 : 1800),
        ];
        if ($product->is_type('simple') && $product->get_price() !== '') {
            $facts['current_display_price'] = wc_get_price_to_display($product);
        }
        $image = wp_get_attachment_image_url($product->get_image_id(), 'full');
        if ($image) $facts['image_url'] = $image;
        foreach (array_slice($product->get_attributes(), 0, $brief ? 4 : 8) as $attribute) {
            $name = $attribute->get_name();
            $facts['attributes'][$plain(wc_attribute_label($name), 100)] = $plain($product->get_attribute($name), $brief ? 150 : 300);
        }
        return $facts;
    }

    /** Small public-only starter context; no rendering, shortcode execution, crawl or AI request. */
    public static function website_basics(array $page_ids): array {
        $plain = static function (string $text, int $limit): string {
            return mb_substr(trim((string) preg_replace('/\s+/u', ' ', wp_strip_all_tags(strip_shortcodes($text)))), 0, $limit);
        };
        $name = $plain((string) get_option('blogname', ''), 150);
        $description = $plain((string) get_option('blogdescription', ''), 300);
        $facts = ['name' => $name, 'description' => $description];
        $questions = $name !== '' ? [__('What is this website called?', 'gpt3-ai-content-generator')] : [];
        $has_content = $description !== '';
        // Do not expose raw children of membership/custom/dynamic blocks. Only plain static
        // core text and its layout containers belong in this small automatic starter context.
        $static_text = static function (array $blocks) use (&$static_text): string {
            $text = '';
            foreach ($blocks as $block) {
                $type = $block['blockName'] ?? null;
                if ($type !== null && !in_array($type, ['core/paragraph', 'core/heading', 'core/list', 'core/list-item', 'core/quote', 'core/table', 'core/preformatted', 'core/verse', 'core/group', 'core/columns', 'core/column'], true)) { continue; }
                if (!empty($block['attrs']['metadata']['bindings'])) { continue; }
                $text .= ' ' . (!empty($block['innerBlocks']) ? $static_text($block['innerBlocks']) : (string) ($block['innerHTML'] ?? ''));
            }
            return $text;
        };
        foreach (array_slice(array_unique(array_map('absint', $page_ids)), 0, 2) as $id) {
            $page = get_post($id);
            if (!$page || $page->post_type !== 'page' || $page->post_status !== 'publish' || $page->post_password !== '' || !is_post_type_viewable('page')) { continue; }
            $text = $plain($static_text(parse_blocks((string) $page->post_content)), 1100);
            if ($text === '') { continue; }
            $facts['pages'][] = ['title' => $plain($page->post_title, 100), 'text' => $text];
            $has_content = true;
            if (count($questions) < 2) {
                /* translators: %s: public page title. */
                $questions[] = sprintf(__('What does the “%s” page say?', 'gpt3-ai-content-generator'), $plain($page->post_title, 100));
            }
        }
        if ($has_content) { array_unshift($questions, __('What is this website about?', 'gpt3-ai-content-generator')); }
        return ['context' => $name !== '' || $has_content ? wp_json_encode($facts, JSON_UNESCAPED_UNICODE) : '', 'questions' => array_slice($questions, 0, 3)];
    }


    public static function get_content_snippet(int $post_id): ?string {
        return ContentAware\get_content_snippet($post_id);
    }

}
