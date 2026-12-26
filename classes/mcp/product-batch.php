<?php
/** One approved, journaled set of WooCommerce item updates. Never forward a generic batch. */
namespace WPAICG\Mcp;

if (!defined('ABSPATH')) { exit; }

final class ProductBatch
{
    private const ROUTE = '~^/wc/v3/products/(?:([1-9][0-9]*)/variations/)?batch$~D';

    public static function matches(string $route): bool
    {
        return (bool) preg_match(self::ROUTE, $route);
    }

    /** Require the signed reservation before creating even a pending approval on an older Bridge. */
    public static function funded(object $args, $maximum): bool
    {
        if (!is_string($args->route ?? null) || !self::matches('/' . trim($args->route, '/'))) { return true; }
        $body = is_string($args->body_json ?? null) ? json_decode($args->body_json) : null;
        return !is_array($body->update ?? null) || count($body->update) <= 1 ||
            (is_int($maximum) && $maximum === count($body->update));
    }

    private static function valid_field(string $key, $value): bool
    {
        switch ($key) {
            case 'regular_price':
            case 'sale_price':
                return ($key === 'sale_price' && $value === '') ||
                    (is_string($value) && preg_match('/^[0-9]{1,12}(?:\.[0-9]{1,6})?$/D', $value));
            case 'manage_stock': return is_bool($value);
            case 'stock_quantity': return is_int($value) && abs($value) <= 2147483647;
            case 'stock_status': return in_array($value, ['instock', 'outofstock', 'onbackorder'], true);
            case 'date_on_sale_from':
            case 'date_on_sale_to':
                if ($value === null) { return true; }
                return is_string($value) && preg_match('/^(\d{4})-(\d\d)-(\d\d)(?:T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d)?$/D', $value, $m)
                    && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
            default: return false;
        }
    }

    public static function valid(object $args, array $query): bool
    {
        if (array_diff(array_keys($query), ['_fields']) || !is_string($args->body_json ?? null)) { return false; }
        $body = json_decode($args->body_json);
        if (!is_object($body) || array_keys((array) $body) !== ['update'] || !is_array($body->update)
            || !$body->update || count($body->update) > 50) { return false; }
        $seen = [];
        foreach ($body->update as $item) {
            if (!is_object($item) || !is_int($item->id ?? null) || $item->id < 1 || isset($seen[$item->id]) || count((array) $item) < 2) { return false; }
            $seen[$item->id] = true;
            foreach ($item as $key => $value) {
                if ($key !== 'id' && !self::valid_field($key, $value)) { return false; }
            }
        }
        return true;
    }

    /** Check the stored values, including prices normalized by WooCommerce. */
    private static function matches_fields($product, array $fields): bool
    {
        if (!$product) { return false; }
        foreach ($fields as $key => $value) {
            $actual = $product->{'get_' . $key}('edit');
            if ($actual instanceof \WC_DateTime) { $actual = $actual->date('Y-m-d\TH:i:s'); }
            if (is_string($value) && strpos($key, 'date_on_sale_') === 0 && strlen($value) === 10) { $value .= 'T00:00:00'; }
            if ($actual === $value) { continue; }
            if (is_numeric($actual) && is_numeric($value) && (float) $actual === (float) $value) { continue; }
            return false;
        }
        return true;
    }

    private static function update(string $prefix, int $parent, array $fields): array
    {
        $id = $fields['id'];
        unset($fields['id']);
        if (!current_user_can('edit_post', $id) || !wc_rest_check_post_permissions('product', 'edit', $id)) {
            return ['state' => 'skipped', 'reason' => 'permission_denied'];
        }
        $product = wc_get_product($id);
        if (!$product || !$product->is_type($parent ? 'variation' : 'simple') || ($parent && $product->get_parent_id() !== $parent)
            || !in_array($product->get_status(), ['publish', 'private', 'draft', 'pending', 'future'], true)) {
            return ['state' => 'skipped', 'reason' => 'invalid_target'];
        }
        if (self::matches_fields($product, $fields)) { return ['state' => 'unchanged']; }
        $request = new \WP_REST_Request('PUT', $prefix . $id);
        $request->set_header('Content-Type', 'application/json');
        $request->set_body(wp_json_encode($fields));
        $request->set_query_params(['_fields' => 'id']);
        Operations::$mutation_started = true;
        $response = rest_do_request($request);
        $fresh = wc_get_product($id);
        $status = $response->get_status();
        if ($status >= 200 && $status < 300 && self::matches_fields($fresh, $fields) && (int) ($response->get_data()['id'] ?? 0) === $id) {
            return ['state' => 'updated'];
        }
        // Only a clear client refusal with the original stored fields intact is a confirmed rejection.
        $unchanged = $fresh && $status >= 400 && $status < 500;
        foreach (array_keys($fields) as $key) {
            $getter = 'get_' . $key;
            if (!$unchanged || $product->$getter('edit') != $fresh->$getter('edit')) {
                return ['state' => 'unconfirmed', 'status' => $status];
            }
        }
        return ['state' => 'failed', 'status' => $status,
            'reason' => $status === 409 ? 'conflict' : 'request_refused'];
    }

    public static function run(\WP_REST_Request $request): array
    {
        preg_match(self::ROUTE, $request->get_route(), $match);
        $parent = (int) ($match[1] ?? 0);
        if (!function_exists('wc_get_product') || !function_exists('wc_rest_check_post_permissions')) { return Operations::error('rest_no_route'); }
        if (!current_user_can('edit_products') || ($parent && !current_user_can('edit_post', $parent))) { return Operations::error('permission_denied'); }
        $handler = Guard::route_handler('POST', $request->get_route());
        $callback = $handler['callback'] ?? null;
        $controller = $parent ? 'WC_REST_Product_Variations_Controller' : 'WC_REST_Products_Controller';
        if (!is_array($callback) || !($callback[0] instanceof $controller) || $callback[1] !== 'batch_items'
            || !is_callable($handler['permission_callback'] ?? null)) { return Operations::error('blocked_route'); }
        if ($parent) { $request->set_url_params(['product_id' => $parent]); }
        if (call_user_func($handler['permission_callback'], $request) !== true) { return Operations::error('permission_denied'); }
        $prefix = substr($request->get_route(), 0, -5);
        $items = [];
        $used = 0;
        $uncertain = false;
        foreach ($request->get_json_params()['update'] as $fields) {
            $items[] = ['id' => $fields['id'], 'state' => 'started'];
            $last = count($items) - 1;
            if (Operations::$operation_id !== '' && !Journal::checkpoint(Operations::$operation_id, $items)) {
                $uncertain = true;
                $items[$last]['state'] = 'not_started';
                break;
            }
            try { $outcome = self::update($prefix, $parent, $fields); }
            catch (\Throwable $error) { $outcome = ['state' => 'unconfirmed']; }
            $items[$last] = ['id' => $fields['id']] + $outcome;
            if ($outcome['state'] === 'updated') { ++$used; }
            if ($outcome['state'] === 'unconfirmed') { $uncertain = true; }
        }
        $data = ['items' => $items, 'updated' => $used, 'complete' => !$uncertain];
        if ($uncertain || array_intersect(array_column($items, 'state'), ['failed', 'skipped'])) {
            $data['guidance'] = 'Report each exception by product. Check the saved values. Do not repeat the batch or retry a refused item without resolving the cause.';
        }
        $result = ['state' => $uncertain ? 'unknown' : 'succeeded', 'actions_used' => $used,
            'result' => ['data_json' => wp_json_encode($data)]];
        if ($uncertain) { $result['error'] = ['code' => 'outcome_unknown', 'message' => 'Check individual products. Do not repeat this batch.']; }
        return $result;
    }
}
