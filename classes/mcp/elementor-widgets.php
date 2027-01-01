<?php
/** Single, versioned edits to classic Elementor widgets. The caller never supplies a widget tree. */
namespace WPAICG\Mcp;

if (!defined('ABSPATH')) { exit; }

trait ElementorWidgets
{
    private static function widget_definition(array $id, array $version): array
    {
        $key = ['type' => 'string', 'minLength' => 1, 'maxLength' => 100];
        return [false, 'One classic widget edit per fresh get-document version. replace_text: element_id + unique visible find + plain replace; leaves shortcodes and ads in WordPress. add: widget + fields + target_id. move/duplicate: element_id + target_id. position before/after a widget or end of a container/column. For a Shortcode widget use add with widget=shortcode or set_shortcode with element_id; supply shortcode=toc or wptb + table_id. move_ad: element_id of Text Editor, transfers a single existing AdSense block to adjacent HTML. Never send code. Read back before another edit.', [
            'post_id' => $id, 'version' => $version,
            'action' => ['type' => 'string', 'enum' => self::WIDGET_ACTIONS],
            'element_id' => $key, 'target_id' => $key,
            'position' => ['type' => 'string', 'enum' => ['before','after','end']],
            'widget' => ['type' => 'string', 'enum' => array_merge(array_keys(self::FIELDS), ['shortcode'])],
            'fields' => ['type' => 'object', 'description' => 'Heading title, Text Editor editor, Button text/link or Image image (attachment ID)/caption. Same fields as create-document.'],
            'shortcode' => ['type' => 'string', 'enum' => ['toc','wptb']], 'table_id' => $id,
            'find' => ['type' => 'string','minLength' => 1,'maxLength' => 2000],
            'replace' => ['type' => 'string','minLength' => 1,'maxLength' => 4000],
        ], ['action','post_id','version']];
    }

    /** Use Elementor's own revision hooks so protected values stay inside WordPress. */
    private static function widget_revision(array $state): int
    {
        if (!wp_revisions_enabled($state['post'])) { return 0; }
        $id = $state['id'];
        $layout = get_post_meta($id, '_elementor_data', true);
        if (json_decode((string) $layout, true) !== $state['elements']) {
            self::deny('Read the current document before editing.', 'version_changed');
        }
        $latest = wp_get_post_revisions($id, ['numberposts' => 1, 'check_enabled' => false]);
        $last = reset($latest);
        if ($last && $last->post_title === $state['post']->post_title && !wp_is_post_autosave($last) && get_post_meta($last->ID, '_elementor_data', true) === $layout
            && get_post_meta($last->ID, '_elementor_page_settings', true) === get_post_meta($id, '_elementor_page_settings', true)) {
            return $last->ID;
        }
        // Core compares post fields, but a widget-only change may only affect metadata.
        $check = static function ($compare, $revision, $post) use ($id) { return $post->ID === $id ? false : $compare; };
        add_filter('wp_save_post_revision_check_for_changes', $check, 10, 3);
        try {
            $revision = wp_save_post_revision($id);
        } finally {
            remove_filter('wp_save_post_revision_check_for_changes', $check);
        }
        if (!$revision || is_wp_error($revision) || get_post_meta($revision, '_elementor_data', true) !== $layout) {
            self::deny('The original Elementor layout could not be saved as a revision. No widget was changed.');
        }
        return (int) $revision;
    }

    private static function protected_text($value): bool
    {
        return is_string($value) && (preg_match('/\[[^\s\]]|<!--|<(?:script|ins|iframe|style)\b/i', $value) || wp_kses_post($value) !== $value);
    }

    /** Require a single match wholly in text, never a tag, attribute, shortcode or raw code body. */
    private static function replace_text(string $html, string $find, string $replace): string
    {
        if (!method_exists('WP_HTML_Tag_Processor', 'get_modifiable_text')) {
            self::deny('Update WordPress to use protected text editing.', 'protected_widget');
        }
        if (trim($find) === '' || trim($replace) === '' || $replace === $find || strpbrk($find . $replace, '<>[]') !== false
            || ($offset = strpos($html, $find)) === false || strpos($html, $find, $offset + 1) !== false) {
            self::deny('Choose one unique visible text fragment and supply a different plain-text replacement.', 'edit_match');
        }
        // Probe a copy so the HTML API can distinguish text from attributes, comments and script bodies.
        // Splice only the original bytes below, never reserialize HTML or shortcode content.
        $marker = 'aipuffer' . bin2hex(random_bytes(12));
        $probe = new \WP_HTML_Tag_Processor(substr_replace($html, $marker, $offset, strlen($find)));
        $masked = 0;
        $matched = false;
        while ($probe->next_token()) {
            if ($probe->get_token_type() === '#tag' && in_array($probe->get_tag(), ['INS','NOSCRIPT','TEMPLATE','SVG','CODE','PRE'], true)) {
                $masked = max(0, $masked + ($probe->is_tag_closer() ? -1 : 1));
            }
            if (!$masked && $probe->get_token_type() === '#text' && strpos($probe->get_modifiable_text(), $marker) !== false) {
                $matched = true;
                break;
            }
        }
        // Include inactive shortcode names too. Refuse uncertain boundaries instead of editing attributes.
        if (!$matched || preg_match('/&(?:#x?[0-9a-f]*|[a-z0-9]*)$/iD', substr($html, 0, $offset))
            || preg_match_all('@\[([^<>&/\[\]\x00-\x20=]++)@', $html, $tags) === false) {
            self::deny('Choose visible text outside embedded content.', 'protected_widget');
        }
        if ($tags[1]) {
            $names = array_unique($tags[1]);
            if (strlen(implode('', $names)) > 4096) { self::deny('Too many shortcode names to verify.', 'protected_widget'); }
            $pattern = '/' . get_shortcode_regex($names) . '/';
            if (preg_match_all($pattern, $html, $matches, PREG_OFFSET_CAPTURE) === false) {
                self::deny('Could not verify the shortcode boundaries.', 'protected_widget');
            }
            foreach ($matches[0] as [$token, $start]) {
                if ($start < $offset + strlen($find) && $start + strlen($token) > $offset) {
                    self::deny('Choose text outside the shortcode.', 'protected_widget');
                }
            }
        }
        $updated = substr_replace($html, esc_html($replace), $offset, strlen($find));
        if ($updated === $html) { self::deny('The replacement would leave the text unchanged.', 'edit_match'); }
        return $updated;
    }

    private static function shortcode_value(array $input): string
    {
        $tag = $input['shortcode'] ?? '';
        if ($tag === 'toc' && !isset($input['table_id']) && shortcode_exists('toc')) {
            return '[toc]';
        }
        if ($tag === 'wptb' && shortcode_exists('wptb') && isset($input['table_id'])) {
            $table = get_post($input['table_id']);
            if ($table && $table->post_type === 'wptb-tables' && $table->post_status === 'publish' && !$table->post_password
                && current_user_can('read_post', $table->ID) && get_post_meta($table->ID, '_wptb_content_', true)) {
                return '[wptb id="' . $table->ID . '"]';
            }
        }
        self::deny('Choose an installed TOC or a readable published WP Table Builder table. No raw shortcode input.', 'shortcode_selection');
    }

    /** Only move a complete existing display unit. Never accept, rewrite or fabricate a script. */
    private static function extract_ad(string &$html): array
    {
        if (!current_user_can('unfiltered_html')) {
            self::deny('This WordPress user cannot move embedded ads.', 'permission');
        }
        $loader = '<script(?=\s)(?=[^>]*\ssrc=["\x27]https://pagead2\.googlesyndication\.com/pagead/js/adsbygoogle\.js(?:\?client=ca-pub-\d+)?["\x27])[^>]*>\s*</script>';
        $slot = '<ins(?=\s)(?=[^>]*\sclass=["\x27]adsbygoogle["\x27])(?=[^>]*\sdata-ad-slot=["\x27]\d+["\x27])[^>]*>\s*</ins>';
        $push = '<script\s*>\s*\(\s*adsbygoogle\s*=\s*window\.adsbygoogle\s*\|\|\s*\[\s*\]\s*\)\s*\.push\(\s*\{\s*\}\s*\)\s*;?\s*</script>';
        // AdSense snippets can include the display unit's name between the loader and slot.
        $label = '(?:<!--[^<>\[\]]{1,250}-->\s*)?';
        if (preg_match_all('~(?:' . $loader . '\s*)?' . $label . $slot . '\s*' . $push . '~i', $html, $blocks, PREG_OFFSET_CAPTURE) !== 1) {
            self::deny('Choose a Text Editor with one complete standalone AdSense display unit.', 'ad_placement');
        }
        [$ad, $offset] = $blocks[0][0];
        $left = substr($html, 0, $offset);
        $right = substr($html, $offset + strlen($ad));
        if ((trim($left) !== '' && trim($right) !== '') || preg_match('/<script\b|adsbygoogle/i', $left . $right)
            || preg_match('/\son\w+\s*=|\[\w|javascript:/i', $ad) || preg_match_all('/\ssrc\s*=/i', $ad) > 1) {
            self::deny('Only a single ad at the start or end can move without splitting the widget. Use Elementor for this layout.', 'ad_placement');
        }
        $html = $left . $right;
        return [$ad, trim($left) === '' ? 'before' : 'after'];
    }

    /** Find the actual sibling list, including nested containers and legacy columns. */
    private static function &siblings(array &$tree, string $id, int &$index, string $parent = ''): array
    {
        foreach ($tree as $i => &$node) {
            if ($node['id'] === $id) {
                if (!in_array($parent, ['column','container'], true) || $node['elType'] !== 'widget' || !empty($node['elements'])) {
                    self::deny('Select a classic leaf widget in a column or container.', 'edit_target');
                }
                $index = $i;
                return $tree;
            }
            if (!empty($node['elements'])) {
                $found = &self::siblings($node['elements'], $id, $index, $node['elType']);
                if ($index >= 0) { return $found; }
            }
        }
        if ($parent === '') { self::deny('Read the document again and select a current widget.', 'widget_missing'); }
        return $tree;
    }

    private static function edit_widget(array &$tree, array $input): string
    {
        $action = $input['action'] ?? '';
        if (!in_array($action, self::WIDGET_ACTIONS, true)) { self::deny('Choose one supported widget action.'); }
        $allowed = ['post_id','version','action'];
        $add = $action === 'add';
        $type = $input['widget'] ?? '';
        if (!$add) {
            $allowed[] = 'element_id';
            $i = -1;
            $source = &self::siblings($tree, $input['element_id'] ?? '', $i);
            $node = $source[$i];
            $type = $node['widgetType'] ?? '';
            if (!isset(self::FIELDS[$type]) && $type !== 'shortcode') {
                self::deny('Only supported classic widgets can be changed.', 'edit_target');
            }
        } else {
            $allowed[] = 'widget';
            $node = ['id' => '', 'elType' => 'widget','widgetType' => $type,'settings' => [],'elements' => []];
        }
        $settings = &$node['settings'];
        if ($action === 'replace_text' || $action === 'move_ad') {
            if ($type !== 'text-editor' || !is_string($settings['editor'] ?? null) || !empty($settings['__dynamic__']['editor'])) {
                self::deny('Choose a static Text Editor widget.', 'edit_target');
            }
            if ($action === 'replace_text') {
                $allowed = array_merge($allowed, ['find','replace']);
                $settings['editor'] = self::replace_text($settings['editor'], $input['find'] ?? '', $input['replace'] ?? '');
            } else {
                [$ad, $side] = self::extract_ad($settings['editor']);
            }
        } elseif ($action === 'set_shortcode' || ($add && $type === 'shortcode')) {
            $allowed = array_merge($allowed, ['shortcode','table_id']);
            if ($type !== 'shortcode' || !empty($settings['__dynamic__']['shortcode'])
                || (!$add && !preg_match('/^\s*\[(?:toc|wptb id="\d+")\]\s*$/D', $settings['shortcode'] ?? ''))) {
                self::deny('Only simple TOC and WP Table Builder widgets can be changed.', 'shortcode_selection');
            }
            $settings['shortcode'] = self::shortcode_value($input);
        } elseif ($add) {
            $allowed[] = 'fields';
            $primary = self::FIELDS[$type][0] ?? '';
            if (!$primary || !is_array($input['fields'] ?? null) || !isset($input['fields'][$primary])) { self::deny('Include the main content field for the new widget.', 'unsupported_field'); }
            foreach ($input['fields'] as $field => $value) { self::apply_field($settings, $type, $field, $value); }
        } elseif ($action === 'duplicate') {
            if ($type === 'shortcode' || !empty($settings['__dynamic__']) || !empty($settings['_element_id'])
                || Engines::unsafe_content(self::encode($settings)) || self::protected_text($settings['editor'] ?? '')) {
                self::deny('Do not duplicate embedded code, dynamic content or custom IDs.', 'protected_widget');
            }
        }
        if (in_array($action, ['add','move','duplicate'], true)) {
            $allowed = array_merge($allowed, ['target_id','position']);
        }
        if (array_diff(array_keys($input), $allowed)) {
            self::deny('Unexpected fields for this widget action.', 'unsupported_field');
        }
        if (!$add && $action !== 'duplicate' && $action !== 'move') {
            $source[$i] = $node;
            if ($action !== 'move_ad') { return $node['id']; }
            $node = ['id' => self::new_id(), 'elType' => 'widget','widgetType' => 'html','settings' => ['html' => $ad],'elements' => []];
            array_splice($source, $i + ($side === 'after' ? 1 : 0), 0, [$node]);
            return $node['id'];
        }
        if ($action === 'move') { array_splice($source, $i, 1); }
        else { $node['id'] = self::new_id(); }
        $target = $input['target_id'] ?? '';
        $position = $input['position'] ?? 'after';
        if (!in_array($position, ['before','after','end'], true)) { self::deny('Choose a supported position.', 'edit_target'); }
        if ($position === 'end') {
            $found = false;
            self::nodes($tree, static function (&$parent) use ($target, $node, &$found) {
                if ($parent['id'] === $target && in_array($parent['elType'], ['container','column'], true)) {
                    $parent['elements'][] = $node;
                    $found = true;
                }
            });
            if (!$found) { self::deny('Select a container or column as the destination.', 'edit_target'); }
        } else {
            $at = -1;
            $destination = &self::siblings($tree, $target, $at);
            array_splice($destination, $at + ($position === 'after' ? 1 : 0), 0, [$node]);
        }
        return $node['id'];
    }

    private static function new_id(): string
    {
        return substr(bin2hex(random_bytes(8)), 0, 7);
    }
}
