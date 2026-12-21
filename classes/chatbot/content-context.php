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

    // WordPress stores these paths as slugs. Keep aliases in selection order.
    private const STARTER_PAGES = [
        'about' => ['about', 'about-us', 'who-we-are', 'hakkimizda', 'uber-uns', 'ueber-uns', 'a-propos', 'sobre-nosotros', 'sobre-nos', 'chi-siamo', 'over-ons'],
        'services' => ['services', 'our-services', 'hizmetler', 'hizmetlerimiz', 'leistungen', 'dienstleistungen', 'nos-services', 'servicios', 'servicos', 'servizi', 'diensten'],
        'faq' => ['faq', 'faqs', 'frequently-asked-questions', 'sss', 'sikca-sorulan-sorular', 'haufig-gestellte-fragen', 'questions-frequentes', 'preguntas-frecuentes', 'perguntas-frequentes', 'domande-frequenti', 'veelgestelde-vragen'],
    ];

    /** Discover once for a new bot. Later requests only read the saved IDs. */
    public static function discover_website_basics(): array {
        $query = [
            'post_status' => 'publish', 'has_password' => false, 'suppress_filters' => false,
            'update_post_meta_cache' => false, 'update_post_term_cache' => false,
        ];
        $pages = get_posts([
            'post_type' => 'page', 'post_name__in' => array_merge(...array_values(self::STARTER_PAGES)),
            'orderby' => 'post_name__in', 'numberposts' => 6, 'fields' => 'ids',
        ] + $query);
        if (get_option('show_on_front') === 'page') { array_unshift($pages, (int) get_option('page_on_front')); }
        if ($pages) {
            $basics = self::website_basics($pages);
            if ($basics['sources']) { return $basics; }
        }

        // No usable pages. Read only titles and author-written excerpts, never generate excerpts.
        $posts = get_posts(['post_type' => 'post', 'numberposts' => 3, 'orderby' => ['date' => 'DESC', 'ID' => 'DESC']] + $query);
        return self::website_basics(['posts' => wp_list_pluck($posts, 'ID')]);
    }

    /** Small public-only starter context; no rendering, shortcode execution, crawl or AI request. */
    public static function website_basics(array $page_ids): array {
        $plain = static function (string $text, int $limit): string {
            return mb_substr(trim((string) preg_replace('/\s+/u', ' ', wp_strip_all_tags(strip_shortcodes($text)))), 0, $limit);
        };
        $name = $plain((string) get_option('blogname', ''), 150);
        $description = $plain((string) get_option('blogdescription', ''), 300);
        $facts = ['name' => $name, 'description' => $description];
        $questions = [];
        $sources = [];
        // Existing lists contain only page IDs. Keep posts explicitly separate so a
        // change of post type can never turn a saved excerpt into full page text.
        $posts = isset($page_ids['posts']);
        $ids = $posts ? (array) $page_ids['posts'] : $page_ids;
        $front = $posts ? 0 : (int) get_option('page_on_front');
        // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- Match wp_install_defaults() in the WordPress core domain, including translated sample slugs.
        $sample = $posts ? sanitize_title(_x('hello-world', 'Default post slug')) : '';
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
        foreach (array_unique(array_map('absint', array_slice($ids, 0, $posts ? 3 : 7))) as $id) {
            if (!$id) { continue; }
            $page = get_post($id);
            if (!$page || $page->post_type !== ($posts ? 'post' : 'page') || $page->post_status !== 'publish'
                || $page->post_password !== '' || !is_post_publicly_viewable($page)) { continue; }
            if ($posts) {
                if ($page->post_name === 'hello-world' || $page->post_name === $sample) { continue; }
                if (strpos($page->post_title, '<!--') !== false || strpos($page->post_title, '[') !== false) { continue; }
                $title = $plain($page->post_title, 100);
                if ($title === '') { continue; }
                $post = ['title' => $title];
                $excerpt = $page->post_excerpt;
                if ($excerpt !== '' && strpos($excerpt, '[') === false && strpos($excerpt, '<!--') === false) {
                    $excerpt = $plain($excerpt, 180);
                    if ($excerpt !== '') { $post['excerpt'] = $excerpt; }
                }
                $facts['posts'][] = $post;
                $sources[$id] = 'post';
                continue;
            }
            $kind = $front === $id ? 'home' : 'page';
            if ($kind !== 'home') {
                foreach (self::STARTER_PAGES as $type => $slugs) {
                    if (in_array($page->post_name, $slugs, true)) { $kind = $type; break; }
                }
            }
            // Never parse a partial block tree. Skip oversized builder documents entirely.
            if (strlen($page->post_content) > 256 * KB_IN_BYTES || ($kind !== 'page' && in_array($kind, $sources, true))) { continue; }
            $text = $plain($static_text(parse_blocks((string) $page->post_content)), 1100);
            if ($text === '') { continue; }
            $facts['pages'][] = ['title' => $plain($page->post_title, 100), 'text' => $text];
            $sources[$id] = $kind;
            if (count($sources) === 2) { break; }
        }
        $has_content = $description !== '' || $sources;
        if ($posts && $sources) {
            if (count($sources) > 1) { $questions[] = __('What topics does this blog cover?', 'gpt3-ai-content-generator'); }
            $questions[] = __('Which posts can I read?', 'gpt3-ai-content-generator');
        } else {
            foreach ($sources as $kind) {
                switch ($kind) {
                    case 'home': $questions[] = __('What does this website offer?', 'gpt3-ai-content-generator'); break;
                    case 'about': $questions[] = __('Who is behind this website?', 'gpt3-ai-content-generator'); break;
                    case 'services': $questions[] = __('What services do you offer?', 'gpt3-ai-content-generator'); break;
                    case 'faq': $questions[] = __('What are the most common questions?', 'gpt3-ai-content-generator'); break;
                }
            }
            if ($has_content && count($questions) < 2) { $questions[] = __('What is this website about?', 'gpt3-ai-content-generator'); }
            if (!$questions && $name !== '') { $questions[] = __('What is this website called?', 'gpt3-ai-content-generator'); }
        }
        return [
            'context' => $name !== '' || $has_content ? wp_json_encode($facts, JSON_UNESCAPED_UNICODE) : '',
            'questions' => $questions,
            'sources' => $sources,
            'has_excerpt' => !empty(array_column($facts['posts'] ?? [], 'excerpt')),
            'has_tagline' => $description !== '',
        ];
    }


    public static function get_content_snippet(int $post_id): ?string {
        return ContentAware\get_content_snippet($post_id);
    }

}
