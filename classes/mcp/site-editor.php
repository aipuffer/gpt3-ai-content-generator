<?php

/** Native block theme customizations. Only the managed MCP dispatcher may save them. */

namespace WPAICG\Mcp;

if (!defined('ABSPATH')) {
    exit;
}

final class SiteEditor
{
    private const PREFIX = 'ai-puffer/site-editor-';
    private const TYPES = ['template' => 'wp_template', 'part' => 'wp_template_part'];
    private const STYLE_PATHS = [
        'font_size' => 'typography.fontSize', 'line_height' => 'typography.lineHeight',
        'font_family' => 'typography.fontFamily', 'text_color' => 'color.text', 'background' => 'color.background',
        'heading_color' => 'elements.heading.color.text', 'link_color' => 'elements.link.color.text',
        'button_color' => 'elements.button.color.text', 'button_background' => 'elements.button.color.background',
        'button_radius' => 'elements.button.border.radius', 'block_gap' => 'spacing.blockGap',
        'content_width' => 'layout.contentSize', 'wide_width' => 'layout.wideSize',
    ];
    private const WRITES = ['update-template', 'update-styles', 'restore'];

    public static function register(): void
    {
        if (!function_exists('wp_register_ability') || !wp_is_block_theme()) {
            return;
        }
        $version = ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'description' => 'Fresh version from the corresponding read.'];
        $resource = ['type' => 'string', 'description' => 'Existing template:single or part:header from overview. Use styles only for restore.'];
        $text = ['type' => 'string', 'minLength' => 1, 'maxLength' => 500];
        $edits = ['type' => 'array', 'minItems' => 1, 'maxItems' => 20, 'items' => ['type' => 'object', 'required' => ['op'],
            'additionalProperties' => false, 'properties' => [
                'op' => ['type' => 'string', 'enum' => ['replace_text', 'remove', 'prepend', 'append', 'before', 'after', 'logo_width']],
                'path' => ['type' => 'string', 'description' => 'Exact block path from get-template. Omit only for top-level prepend/append.'],
                'find' => $text, 'text' => $text, 'width' => ['type' => 'integer', 'minimum' => 24, 'maximum' => 400],
                'kind' => ['type' => 'string', 'enum' => ['paragraph', 'heading', 'button', 'link', 'author_bio']],
                'url' => ['type' => 'string', 'maxLength' => 1024, 'description' => 'Existing page slug, site-relative path or HTTPS URL.'],
            ]]];
        $style = array_fill_keys(array_keys(self::STYLE_PATHS), ['type' => 'string', 'maxLength' => 80]);
        $defs = [
            'overview' => ['List Site Editor resources', 'Discover active block theme templates, shared header/footer parts and global styles. Search ai-puffer/site-editor- once for all six operations. Use search_content for local page links. Saved changes include a readback. Inspect the public page separately when available.', []],
            'get-template' => ['Inspect a template or shared part', 'Returns version, source, block paths and local links. Shared edits affect every use. Keep menus and dynamic regions intact. Add links next to a menu or in a group, never inside navigation.', ['resource' => $resource]],
            'get-styles' => ['Inspect global styles', 'Read current site typography, colors, button styles, spacing, widths and available font slugs. Themes can scale text responsively.', []],
            'update-template' => ['Edit a template or shared part', 'Live block theme change. Send edits together against original paths. replace_text needs path, find and text. remove only a static text leaf. logo_width needs path and width. Insert with before/after a path or prepend/append at root or inside a group. Supply kind and text, plus url for button/link. author_bio needs no text. Never send markup. Use get-template first.', ['resource' => $resource, 'version' => $version, 'edits' => $edits]],
            'update-styles' => ['Change site-wide styles', 'Live global style patch. Get styles first. Choose only requested fields. Hex colors, px/rem sizes, numeric line_height, installed font_family slug. Use content_width and wide_width for layout. Existing local styles can override these defaults.', ['version' => $version, 'changes' => ['type' => 'object', 'properties' => $style, 'additionalProperties' => false]]],
            'restore' => ['Undo the latest Site Editor change', 'Restore your last AI Puffer edit of one resource if unchanged. Read its current version first. Use resource styles for global styles.', ['resource' => $resource, 'version' => $version]],
        ];
        foreach ($defs as $action => [$label,$description,$props]) {
            $read = !in_array($action, self::WRITES, true);
            $schema = ['type' => 'object', 'properties' => $props, 'additionalProperties' => false];
            if ($props) {
                $schema['required'] = array_keys($props);
            } else {
                unset($schema['properties']);
                $schema['default'] = [];
            }
            wp_register_ability(self::PREFIX . $action, [
                'label' => $label, 'description' => $description, 'category' => Abilities::CATEGORY, 'input_schema' => $schema,
                'meta' => ['public' => true, 'annotations' => ['readonly' => $read, 'destructive' => !$read]],
                'permission_callback' => [self::class, 'allowed'],
                'execute_callback' => static function ($input = []) use ($read, $action) {
                    if (!$read) {
                        return new \WP_Error('managed_execution_required', 'Use the managed change workflow.');
                    }
                    try {
                        return self::inspect($action, (array)$input);
                    } catch (\InvalidArgumentException $e) {
                        return new \WP_Error('invalid_input', $e->getMessage());
                    }
                },
            ]);
        }
    }

    public static function allowed(): bool
    {
        return wp_is_block_theme() && current_user_can('edit_theme_options');
    }

    private static function inspect(string $action, array $input): array
    {
        if ($action === 'overview') {
            $items = [];
            foreach (self::TYPES as $kind => $type) {
                foreach (get_block_templates([], $type) as $template) {
                    if ($template->theme === get_stylesheet() && $template->status === 'publish') {
                        $items[] = ['resource' => $kind . ':' . $template->slug, 'source' => $template->source, 'area' => $template->area ?? ''];
                    }
                }
            }
            return ['theme' => get_stylesheet(), 'resources' => $items, 'styles' => array_keys(self::STYLE_PATHS), 'home' => home_url('/')];
        }
        $key = $action === 'get-styles' ? 'styles' : $input['resource'];
        if ($action === 'get-template' && $key === 'styles') {
            throw new \InvalidArgumentException('Use get-styles.');
        }
        $state = self::state($key);
        $result = ['resource' => $key, 'version' => $state['version'], 'source' => $state['source'],
            'can_restore' => self::previous($key, $state) !== null];
        if ($key === 'styles') {
            $result['fonts'] = array_keys(self::fonts());
            foreach (self::STYLE_PATHS as $field => $path) {
                $value = strpos($path, 'layout.') === 0 ? wp_get_global_settings(explode('.', $path)) : wp_get_global_styles(explode('.', $path));
                $result['values'][$field] = is_scalar($value) ? $value : null;
            }
        } else {
            $result['blocks'] = [];
            foreach (Content::block_ranges($state['content']) as $path => $range) {
                $block = $range['block'];
                $row = ['path' => (string)$path, 'block' => $block['blockName']];
                if (in_array($row['block'], ['core/paragraph', 'core/heading', 'core/button'], true)) {
                    $html = new \WP_HTML_Tag_Processor($block['innerHTML']);
                    while ($html->next_tag('a')) {
                        $url = $html->get_attribute('href');
                        if (is_string($url) && strpos($url, home_url('/')) === 0) {
                            // Keep plain WordPress page permalinks, without exposing unrelated query parameters.
                            $row['local_links'][] = preg_match('/^\?page_id=[1-9][0-9]*$/D', substr($url, strlen(home_url('/'))))
                                ? $url : preg_split('/[?#]/', $url, 2)[0];
                        }
                    }
                    $row['text'] = mb_substr(html_entity_decode(wp_strip_all_tags($block['innerHTML']), ENT_QUOTES, 'UTF-8'), 0, 240);
                }
                if ($row['block'] === 'core/site-logo') {
                    $row['width'] = $block['attrs']['width'] ?? null;
                }
                if ($row['block'] === 'core/template-part') {
                    $row['part'] = $block['attrs']['slug'] ?? '';
                }
                $result['blocks'][] = $row;
            }
        }
        return $result;
    }

    /** Reading global settings must not create the empty customization post. */
    private static function state(string $key): array
    {
        if ($key === 'styles') {
            $row = \WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles(wp_get_theme(), false);
            $id = (int)($row['ID'] ?? 0);
            $content = $row['post_content'] ?? '{}';
            $source = $id ? 'custom' : 'theme';
        } else {
            if (!preg_match('/^(part|template):([a-zA-Z0-9_-]+)$/D', $key, $m)) {
                throw new \InvalidArgumentException('Use a resource from Site Editor overview.');
            }
            $template = get_block_template(get_stylesheet() . '//' . $m[2], self::TYPES[$m[1]]);
            if (!$template || $template->theme !== get_stylesheet() || $template->status !== 'publish') {
                throw new \InvalidArgumentException('Choose an existing published template of the active theme.');
            }
            $source = $template->source;
            $id = (int)($template->wp_id ?? 0);
            $content = $template->content;
        }
        if (strlen($content) > 200000) {
            throw new \InvalidArgumentException('This resource is too large for a safe edit.');
        }
        $raw = $content;
        if ($key !== 'styles' && strpos($content, '<!-- wp:pattern ') !== false) {
            if (!function_exists('resolve_pattern_blocks')) {
                throw new \InvalidArgumentException('This WordPress version cannot resolve template patterns.');
            }
            $content = serialize_blocks(resolve_pattern_blocks(parse_blocks($content)));
        }
        if (strlen($content) > 200000) {
            throw new \InvalidArgumentException('The expanded template is too large.');
        }
        $version = hash('sha256', serialize([get_current_blog_id(), get_stylesheet(), $key, $id, $source, $raw, $content, $id ? get_post_modified_time('U', true, $id) : 0]));
        return compact('content', 'source', 'version', 'id', 'raw');
    }

    private static function fonts(): array
    {
        $fonts = [];
        foreach ((array)wp_get_global_settings(['typography', 'fontFamilies']) as $group) {
            foreach ((array)$group as $family) {
                if (isset($family['slug'])) {
                    $fonts[$family['slug']] = true;
                }
            }
        }
        return $fonts;
    }

    private static function design(string $raw): array
    {
        $data = json_decode($raw, true);
        if (!is_array($data) || array_diff_key($data, array_flip(['version', 'isGlobalStylesUserThemeJSON', 'styles', 'settings']))) {
            throw new \InvalidArgumentException('This global styles document cannot be safely merged.');
        }
        return ['styles' => $data['styles'] ?? [], 'settings' => $data['settings'] ?? []];
    }

    private static function styles(array $data, array $changes): array
    {
        if (!$changes || array_diff_key($changes, self::STYLE_PATHS)) {
            throw new \InvalidArgumentException('Choose supported styles.');
        }
        foreach ($changes as $field => $value) {
            if (!is_string($value)) {
                throw new \InvalidArgumentException('Supply style values as strings.');
            }
            if ($field === 'font_family') {
                if (!isset(self::fonts()[$value]) || sanitize_title($value) !== $value) {
                    throw new \InvalidArgumentException('Choose an installed font slug.');
                }
                $value = 'var:preset|font-family|' . $value;
            } elseif ($field === 'line_height') {
                if (!preg_match('/^[1-2](?:\.\d{1,2})?$/D', $value)) {
                    throw new \InvalidArgumentException('Use a line height from 1 to 2.99.');
                }
            } elseif (strpos($field, 'color') !== false || strpos($field, 'background') !== false) {
                if (!sanitize_hex_color($value)) {
                    throw new \InvalidArgumentException('Use a hex color.');
                }
            } else {
                if (!preg_match('/^(\d{1,4}(?:\.\d{1,2})?)(px|rem)$/D', $value, $m)) {
                    throw new \InvalidArgumentException('Use a px or rem size.');
                }
                $px = (float)$m[1] * ($m[2] === 'rem' ? 16 : 1);
                [$min,$max] = strpos($field, 'width') !== false ? [240, 2400] : ($field === 'font_size' ? [12, 80] : [0, 256]);
                if ($px < $min || $px > $max) {
                    throw new \InvalidArgumentException('Size outside the supported range.');
                }
            }
            $path = self::STYLE_PATHS[$field];
            $section = strpos($path, 'layout.') === 0 ? 'settings' : 'styles';
            _wp_array_set($data[$section], explode('.', $path), $value);
        }
        return $data;
    }

    private static function link(string $url): string
    {
        $home = home_url('/');
        if ($url === '/' || $url === $home) {
            return esc_url($home);
        }
        if (preg_match('~^https://~i', $url)) {
            if (!filter_var($url, FILTER_VALIDATE_URL) || wp_parse_url($url, PHP_URL_USER) !== null) {
                throw new \InvalidArgumentException('Invalid HTTPS link.');
            }
            if (strtolower(wp_parse_url($url, PHP_URL_HOST)) !== strtolower(wp_parse_url($home, PHP_URL_HOST))) {
                return esc_url($url, ['https']);
            }
        }
        if (strpos($url, $home) === 0) {
            $url = substr($url, strlen($home));
        }
        if ($url === '' || strpos($url, '//') === 0) {
            throw new \InvalidArgumentException('Supply a valid page link.');
        }
        $path = trim($url, '/');
        $base = trim((string)wp_parse_url($home, PHP_URL_PATH), '/');
        if ($base !== '' && strpos($path, $base . '/') === 0) {
            $path = substr($path, strlen($base) + 1);
        }
        $page = preg_match('/^\?page_id=([1-9][0-9]*)$/D', $path, $match)
            ? get_post((int) $match[1]) : get_page_by_path($path, OBJECT, ['page']);
        if (!$page || $page->post_type !== 'page' || !is_post_publicly_viewable($page) || $page->post_password) {
            throw new \InvalidArgumentException('Choose an existing public page slug on this site or an external HTTPS URL.');
        }
        return esc_url(get_permalink($page));
    }

    private static function markup(array $edit): string
    {
        $kind = $edit['kind'] ?? 'paragraph';
        if ($kind === 'author_bio') {
            return '<!-- wp:post-author-biography /-->';
        }
        $text = esc_html(trim($edit['text'] ?? ''));
        if ($text === '') {
            throw new \InvalidArgumentException('Provide the text to insert.');
        }
        if ($kind === 'heading') {
            return '<!-- wp:heading --><h2 class="wp-block-heading">' . $text . '</h2><!-- /wp:heading -->';
        }
        if (in_array($kind, ['button', 'link'], true)) {
            $url = self::link($edit['url'] ?? '');
            if ($kind === 'button') {
                return '<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="' . $url . '">' . $text . '</a></div><!-- /wp:button --></div><!-- /wp:buttons -->';
            }
            $text = '<a href="' . $url . '">' . $text . '</a>';
        }
        return '<!-- wp:paragraph --><p>' . $text . '</p><!-- /wp:paragraph -->';
    }

    /** Work from original block offsets so an earlier edit cannot retarget a later one. */
    private static function patch(string $content, array $edits): string
    {
        $ranges = Content::block_ranges($content);
        $patches = [];
        foreach ($edits as $edit) {
            $op = $edit['op'];
            $fields = ['op', 'path'];
            if ($op === 'replace_text') {
                $fields = array_merge($fields, ['find', 'text']);
            } elseif ($op === 'logo_width') {
                $fields[] = 'width';
            } elseif ($op !== 'remove') {
                $fields[] = 'kind';
                if (($edit['kind'] ?? '') !== 'author_bio') {
                    $fields[] = 'text';
                }
                if (in_array($edit['kind'] ?? '', ['link', 'button'], true)) {
                    $fields[] = 'url';
                }
            }
            if (array_diff_key($edit, array_flip($fields))) {
                throw new \InvalidArgumentException('Only use fields relevant to this operation.');
            }
            $path = $edit['path'] ?? '';
            $range = $ranges[$path] ?? null;
            $block = $range['block'] ?? [];
            $name = $block['blockName'] ?? '';
            $inside = in_array($op, ['prepend', 'append'], true);
            if (!$range && (!$inside || $path !== '')) {
                throw new \InvalidArgumentException('Use a current block path.');
            }
            $ancestors = explode('.', $path);
            while ($ancestors && $path !== '') {
                $parent = $ranges[implode('.', $ancestors)]['block'];
                // A sibling insertion leaves its anchor intact, including a removal-locked Post Content block.
                $anchor = count($ancestors) === count($range['path']) && in_array($op, ['before', 'after'], true);
                if (!$anchor && (!empty($parent['attrs']['lock']) || !empty($parent['attrs']['templateLock']) || !empty($parent['attrs']['metadata']['bindings']))) {
                    throw new \InvalidArgumentException('Locked or bound content cannot be changed.');
                }
                if (count($ancestors) < count($range['path']) && !in_array($parent['blockName'], ['core/group', 'core/columns', 'core/column', 'core/buttons'], true)) {
                    throw new \InvalidArgumentException('Choose a static target outside dynamic or synced content.');
                }
                array_pop($ancestors);
            }
            if ($range) {
                $start = $range['markup_start'];
                $end = $range['markup_end'];
                $parentName = count($range['path']) > 1 ? $ranges[implode('.', array_slice($range['path'], 0, -1))]['block']['blockName'] : '';
            }
            if ($op === 'remove' || $op === 'replace_text') {
                if (!in_array($name, ['core/paragraph', 'core/heading', 'core/button'], true) || $block['innerBlocks'] || ($op === 'remove' && $name === 'core/button')) {
                    throw new \InvalidArgumentException('Choose a static paragraph or heading, or replace a button label.');
                }
                $new = '';
                if ($op === 'replace_text') {
                    $find = esc_html($edit['find'] ?? '');
                    $replace = esc_html($edit['text'] ?? '');
                    if ($find === '' || $replace === '') {
                        throw new \InvalidArgumentException('Supply exact find and text values.');
                    }
                    $start = $range['start'];
                    $end = $range['end'];
                    $tokens = wp_html_split(substr($content, $start, $end - $start));
                    $matches = 0;
                    foreach ($tokens as $i => $token) {
                        if ($token === '' || $token[0] === '<') {
                            continue;
                        }
                        $tokens[$i] = str_replace($find, $replace, $token, $count);
                        $matches += $count;
                    }
                    if ($matches !== 1) {
                        throw new \InvalidArgumentException('Text must match exactly once inside the selected block.');
                    }
                    $new = implode('', $tokens);
                }
            } elseif ($op === 'logo_width') {
                if ($name !== 'core/site-logo' || !isset($edit['width'])) {
                    throw new \InvalidArgumentException('Choose a site logo and a width.');
                }
                $block['attrs']['width'] = $edit['width'];
                $new = serialize_block($block);
            } else {
                if ($inside) {
                    if (!$range) {
                        $start = $op === 'prepend' ? 0 : strlen($content);
                    } else {
                        if (!in_array($name, ['core/group', 'core/column'], true)) {
                            throw new \InvalidArgumentException('Insert inside a group or column.');
                        }
                        $start = Content::insertion_point($range, $ranges, $op === 'prepend');
                    }
                } else {
                    if (!in_array($parentName, ['', 'core/group', 'core/column'], true)) {
                        throw new \InvalidArgumentException('Choose a sibling in a group or column.');
                    }
                    if ($op === 'after') {
                        $start = $end;
                    }
                }
                $end = $start;
                $new = "\n" . self::markup($edit) . "\n";
            }
            $patches[] = [$start, $end, $new];
        }
        usort($patches, static function ($a, $b) {
            return $b[0] <=> $a[0];
        });
        $limit = strlen($content) + 1;
        foreach ($patches as [$start,$end,$new]) {
            if ($end > $limit || $start === $limit) {
                throw new \InvalidArgumentException('Use non-overlapping block edits.');
            }
            $content = substr_replace($content, $new, $start, $end - $start);
            $limit = $start;
        }
        if (strlen($content) > 200000 || !trim($content)) {
            throw new \InvalidArgumentException('Keep a nonempty template under 200 KB.');
        }
        Content::block_ranges($content);
        return $content;
    }

    private static function option(string $key): string
    {
        return 'aipkit_mcp_design_' . hash('sha256', get_stylesheet() . ':' . $key);
    }

    private static function previous(string $key, array $state): ?array
    {
        $record = get_option(self::option($key));
        if (!is_array($record) || ($record['after'] ?? '') !== $state['version'] || ($record['user'] ?? 0) !== get_current_user_id()) {
            return null;
        }
        $signature = $record['signature'] ?? '';
        unset($record['signature']);
        return is_string($signature) && hash_equals(hash_hmac('sha256', serialize($record), wp_salt('auth')), $signature) ? $record : null;
    }

    /** Capture only one resource, privately, and never expose its markup to the assistant. */
    private static function remember(string $key, array $before, array $after): void
    {
        $record = ['user' => get_current_user_id(), 'before' => $before['raw'], 'source' => $before['source'], 'after' => $after['version']];
        $record['signature'] = hash_hmac('sha256', serialize($record), wp_salt('auth'));
        if (!update_option(self::option($key), $record, false)) {
            throw new \RuntimeException('Snapshot save failed.');
        }
    }

    private static function save(string $key, array $state, $next, bool $inherit): void
    {
        if ($key === 'styles') {
            $id = $state['id'] ?: \WP_Theme_JSON_Resolver::get_user_global_styles_post_id();
            if (!$id) {
                throw new \RuntimeException('Style creation failed.');
            }
            $request = new \WP_REST_Request('POST', '/wp/v2/global-styles/' . $id);
            $request->set_body_params($next);
        } else {
            [$type,$slug] = explode(':', $key);
            if ($inherit) {
                if (!wp_trash_post($state['id'])) {
                    throw new \RuntimeException('Theme inheritance could not be restored.');
                }
                return;
            }
            $route = $type === 'part' ? 'template-parts' : 'templates';
            $request = new \WP_REST_Request('POST', '/wp/v2/' . $route . '/' . get_stylesheet() . '//' . $slug);
            $request->set_body_params(['content' => $next]);
        }
        $response = rest_do_request($request);
        if ($response->is_error()) {
            throw new \RuntimeException('Native save failed.');
        }
        if ($key === 'styles') {
            \WP_Theme_JSON_Resolver::clean_cached_data();
        }
    }

    public static function dispatch($result, string $name, $input, bool $preview)
    {
        $action = substr($name, strlen(self::PREFIX));
        if (strpos($name, self::PREFIX) !== 0 || !in_array($action, self::WRITES, true)) {
            return $result;
        }
        if (!self::allowed()) {
            return Operations::error('permission_denied');
        }
        $input = (array)$input;
        $key = $action === 'update-styles' ? 'styles' : $input['resource'];
        if ($key === 'styles' && $action === 'update-template') {
            return Operations::error('invalid_input');
        }
        global $wpdb;
        $transaction = false;
        $started = false;
        try {
            $state = self::state($key);
            // Reverting a first template override requires moving only that customization to Trash.
            if ($key !== 'styles' && $state['source'] !== 'custom' && !EMPTY_TRASH_DAYS) {
                return Operations::error('invalid_input', 'Enable WordPress Trash before customizing an inherited template so the change can be undone.');
            }
            if (!$preview) {
                foreach ([$wpdb->posts, $wpdb->options, $wpdb->term_relationships, $wpdb->postmeta] as $table) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify transaction support for native saves and undo.
                    $engine = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS WHERE Name = %s', $table), ARRAY_A);
                    if (strcasecmp($engine['Engine'] ?? '', 'InnoDB') !== 0) {
                        return Operations::error('transactional_tables_required');
                    }
                }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Native change and its undo record must commit together.
                if ($wpdb->query('START TRANSACTION') === false) {
                    return Operations::error('storage_unavailable');
                }
                $transaction = true;
                if ($state['id']) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock the existing customization and compare uncached bytes.
                    $raw = $wpdb->get_var($wpdb->prepare("SELECT post_content FROM {$wpdb->posts} WHERE ID=%d AND post_status='publish' FOR UPDATE", $state['id']));
                    if ($wpdb->last_error || $raw !== $state['raw']) {
                        return Operations::error('content_changed', 'The customization changed. Read it again.');
                    }
                    if (!current_user_can('edit_post', $state['id'])) {
                        return Operations::error('permission_denied');
                    }
                }
            }
            if ($input['version'] !== $state['version'] || ($state['id'] && self::busy($state['id']))) {
                return ['state' => 'conflict', 'actions_used' => 0, 'error' => ['code' => 'content_changed', 'message' => 'The design changed or has an active editor or newer autosave. Check it before editing.']];
            }
            $undo = $action === 'restore';
            $inherit = false;
            $styles = $key === 'styles';
            $original = $styles ? self::design($state['raw']) : $state['content'];
            if ($undo) {
                $record = self::previous($key, $state);
                if (!$record) {
                    return Operations::error('content_changed', 'No unchanged edit by this user is available to undo.');
                }
                $inherit = !$styles && $record['source'] !== 'custom';
                if ($inherit && (!EMPTY_TRASH_DAYS || !$state['id'] || !current_user_can('delete_post', $state['id']))) {
                    return Operations::error('permission_denied', 'Restoring this design requires moving its customization to Trash.');
                }
                $next = $styles ? self::design($record['before']) : $record['before'];
            } else {
                $next = $styles ? self::styles($original, $input['changes']) : self::patch($state['content'], $input['edits']);
            }
            // Bind approval to the resolved edit as well as the request (e.g. a page permalink can change).
            $approval = wp_json_encode($input + ['resolved_hash' => hash('sha256', serialize($next))]);
            if (!$preview && !Registry::matches_approval_input($approval)) {
                return Operations::error('content_changed');
            }
            if ($preview) {
                return ['state' => 'pending_approval', 'actions_used' => 0, 'preview' => ['kind' => 'ability', 'risk' => 'destructive', 'name' => $name,
                    'title' => ($undo ? 'Restore ' : 'Change ') . $key, 'input' => $approval,
                    'description' => 'Live design change on ' . get_stylesheet() . '. Affects every page using this resource.']];
            }
            if (!$inherit && $original === $next) {
                return self::success($key, $state, 0);
            }
            if (self::state($key)['version'] !== $state['version']) {
                return Operations::error('content_changed');
            }
            $started = true;
            Operations::$mutation_started = true;
            self::save($key, $state, $next, $inherit);
            $after = self::state($key);
            if (!$inherit && (!$after['id'] || ($state['id'] && $state['id'] !== $after['id']))) {
                throw new \RuntimeException('Unexpected saved resource.');
            }
            if ($styles) {
                if (self::design($after['raw']) != $next) {
                    throw new \RuntimeException('Style verification failed.');
                }
            } elseif ($after['raw'] !== $next || ($inherit && $after['source'] !== $record['source'])) {
                throw new \RuntimeException('Template verification failed.');
            }
            if ($undo) {
                if (!delete_option(self::option($key))) {
                    throw new \RuntimeException('Could not retire undo.');
                }
            } else {
                self::remember($key, $state, $after);
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Commit only after native readback.
            if ($wpdb->query('COMMIT') === false) {
                throw new \RuntimeException('Unconfirmed commit.');
            }
            $transaction = false;
            return self::success($key, $after, 1);
        } catch (\Throwable $e) {
            if ($started) {
                return ['state' => 'unknown', 'actions_used' => 0, 'error' => ['code' => 'outcome_unknown', 'message' => 'The design save could not be confirmed. Check the original operation and the resource before retrying.']];
            }
            return Operations::error('invalid_input', $e instanceof \InvalidArgumentException ? $e->getMessage() : 'Check the selected design resource.');
        } finally {
            if ($transaction) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Discard incomplete native writes.
                $wpdb->query('ROLLBACK');
                if ($started) {
                    wp_cache_delete(self::option($key), 'options');
                    foreach (array_unique([$state['id'], $after['id'] ?? 0]) as $id) {
                        if ($id) {
                            clean_post_cache($id);
                        }
                    }
                    \WP_Theme_JSON_Resolver::clean_cached_data();
                }
            }
        }
    }

    private static function busy(int $id): bool
    {
        require_once ABSPATH . 'wp-admin/includes/post.php';
        if (wp_check_post_lock($id)) {
            return true;
        }
        $saved = get_post_modified_time('U', true, $id);
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check all editors without loading entire revision histories.
        $latest = $wpdb->get_var($wpdb->prepare("SELECT MAX(post_modified_gmt) FROM {$wpdb->posts} WHERE post_parent=%d AND post_type='revision' AND post_name LIKE %s", $id, $wpdb->esc_like($id . '-autosave') . '%'));
        return $wpdb->last_error || ($latest && strtotime($latest . ' UTC') > $saved);
    }

    private static function success(string $key, array $state, int $used): array
    {
        return ['state' => 'succeeded', 'actions_used' => $used, 'result' => ['data_json' => wp_json_encode([
            'resource' => $key, 'version' => $state['version'], 'changed' => (bool)$used, 'can_restore' => self::previous($key, $state) !== null,
            'verified' => 'Saved resource only. Check an affected public page for visual overrides.',
        ])]];
    }
}
