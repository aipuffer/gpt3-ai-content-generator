<?php
/** WP-CLI syntax adapter. One command uses WordPress APIs and the shared MCP lifecycle, never a shell or binary. */
namespace WPAICG\Mcp;

if (!defined('ABSPATH')) { exit; }

/** A fixed diagnostic reason is independent of the assistant-facing exception message. */
final class CliRefusal extends \InvalidArgumentException
{
    public string $reason;
    public ?string $sql_function;

    public function __construct(string $reason, string $message, ?string $sql_function = null)
    {
        $this->reason = $reason;
        $this->sql_function = $sql_function;
        parent::__construct($message);
    }
}

final class Cli
{
    /** Encoding for one relational read, including its bounded source-window retries. */
    private static ?array $sql_text_encoding = null;

    /** Fixed driver categories only: never return/log SQL, identifiers or the raw database error. */
    private static function database_error_reason(int $code): string
    {
        $reasons = [1044 => 'permission_denied', 1045 => 'permission_denied', 1142 => 'permission_denied', 1143 => 'permission_denied',
            1049 => 'missing_database', 1146 => 'missing_table', 1054 => 'missing_column', 1064 => 'syntax',
            1205 => 'lock_timeout', 1213 => 'deadlock', 2002 => 'connection', 2003 => 'connection', 2006 => 'connection', 2013 => 'connection', 3024 => 'timeout'];
        return $reasons[$code] ?? 'unknown';
    }

    private static function database_failure(string $stage, string $code = 'database_query_failed'): array
    {
        global $wpdb;
        $errno = 0;
        try { if (isset($wpdb->dbh) && $wpdb->dbh instanceof \mysqli) { $errno = (int) $wpdb->dbh->errno; } }
        catch (\Throwable $error) { /* A custom or closed driver must not hide the original failure. */ }
        $reason = self::database_error_reason($errno);
        $out = Operations::error($code, 'WordPress database query failed (driver category: ' . $reason . '). This is the website database, not AI Puffer Cloud. Ask the site administrator to check the database error logs. Do not repeat a failed query unchanged or expose SQL and database records.');
        $out['operation_diagnostics'] = ['database_reason' => $reason, 'database_stage' => $stage];
        return $out;
    }

    private static function refusal(string $code, string $reason, ?string $message = null): array
    {
        $out = $message === null ? Operations::error($code) : Operations::error($code, $message);
        $out['operation_diagnostics'] = ['cli_reason' => $reason];
        return $out;
    }

    private static function count_changed(string $code, int $expected, int $found): array
    {
        $unit = $code === 'replacement_count_changed' ? 'replacements' : 'matching rows';
        $out = Operations::error($code, sprintf('Expected %d %s; found %d. Nothing changed. Read a fresh dry run with the same scope and paging before applying; do not remove the count guard.', $expected, $unit, $found));
        $out['operation_diagnostics'] = ['count_kind' => $code === 'replacement_count_changed' ? 'replacements' : 'matching_rows', 'expected_count' => $expected, 'found_count' => $found];
        return $out;
    }

    private const READ = 'ai-puffer/wp-cli-read';
    private const WRITE = 'ai-puffer/wp-cli-write';
    // Project only fields the authorized handler already returned. Never fetch raw objects here.
    private const FIELD_READS = ['post get', 'term get', 'plugin get', 'theme get', 'user get',
        'theme mod get', 'core check-update', 'plugin auto-updates status'];
    private const FIELD_ALIASES = [
        'post' => ['ID' => 'id', 'post_title' => 'title', 'post_type' => 'type', 'post_content' => 'content',
            'post_name' => 'slug', 'post_excerpt' => 'excerpt', 'post_status' => 'status', 'post_date_gmt' => 'publication_date_gmt'],
        'term' => ['term_id' => 'id'],
        'core' => ['version' => 'available_version'],
        'plugin search' => ['slug' => 'name'],
        'theme mod' => ['key' => 'name'],
        'comment' => ['comment_ID' => 'id', 'comment_post_ID' => 'post_id', 'comment_author' => 'author', 'comment_content' => 'content'],
        'option' => ['option_name' => 'name', 'option_value' => 'value'],
        'role' => ['display_name' => 'label'],
        // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Output field aliases only. No metadata query is built here.
        'user meta' => ['meta_key' => 'name', 'meta_value' => 'values'],
        'user' => ['ID' => 'id', 'user_login' => 'login', 'user_email' => 'email', 'user_registered' => 'registered'],
    ];

    // Bounds also form the exhaustive function allowlist for the SQL emitter.
    private const SQL_FUNCTIONS = [
        'COUNT' => 1, 'SUM' => 1, 'AVG' => 1, 'MIN' => 1, 'MAX' => 1, 'LOWER' => 1, 'UPPER' => 1,
        'LENGTH' => 1, 'CHAR_LENGTH' => 1, 'COALESCE' => [1, 20], 'IFNULL' => 2, 'ABS' => 1,
        'ROUND' => [1, 2], 'CONCAT' => [1, 20], 'DATE' => 1, 'YEAR' => 1, 'MONTH' => 1,
        'LEFT' => 2, 'RIGHT' => 2, 'SUBSTRING' => [2, 3], 'SUBSTR' => [2, 3],
        'TRIM' => 1, 'LTRIM' => 1, 'RTRIM' => 1, 'DAY' => 1, 'DAYOFMONTH' => 1, 'HOUR' => 1,
        'MINUTE' => 1, 'SECOND' => 1, 'QUARTER' => 1, 'FLOOR' => 1, 'CEIL' => 1, 'CEILING' => 1,
        'NULLIF' => 2, 'DATEDIFF' => 2,
    ];

    private const SIZE_FLAGS = ['tables', 'human-readable', 'network', 'all-tables-with-prefix', 'all-tables'];
    private const SEARCH_SWITCHES = ['network', 'all-tables-with-prefix', 'all-tables', 'regex', 'table_column_once', 'one_line', 'matches_only', 'stats'];
    private const IMPORT_FIELDS = ['title' => 'title', 'alt' => 'alt_text', 'caption' => 'caption', 'desc' => 'description',
        'post_name' => 'slug', 'file_name' => 'filename', 'skip-duplicates' => 'skip_duplicates', 'featured_image' => 'featured'];

    /** Command => [read, capability, minimum/maximum positional arguments, accepted flags]. */
    private const NATIVE = [
        'plugin status' => [true, 'activate_plugins', 0, 1, []],
        'plugin get' => [true, 'activate_plugins', 1, 1, []],
        'theme status' => [true, 'switch_themes', 0, 1, []],
        'theme get' => [true, 'switch_themes', 1, 1, []],
        'post-type list' => [true, 'edit_posts', 0, 0, []],
        'post type list' => [true, 'edit_posts', 0, 0, []],
        'taxonomy list' => [true, 'edit_posts', 0, 0, ['object_type']],
        'post delete' => [false, 'delete_posts', 1, 1, ['force', 'defer-term-counting']],
        'post meta get' => [true, 'read', 2, 2, ['single']],
        'post meta list' => [true, 'read', 1, 1, ['keys', 'unserialize']],
        'post meta add' => [false, 'edit_posts', 3, 3, ['force']],
        'post meta update' => [false, 'edit_posts', 3, 3, ['force']],
        'post meta delete' => [false, 'edit_posts', 2, 3, ['force']],
        'post term list' => [true, 'read', 2, 2, []],
        'term meta get' => [true, 'read', 2, 2, ['single']],
        'term meta list' => [true, 'read', 1, 1, ['keys', 'unserialize']],
        'term meta add' => [false, 'read', 3, 3, []],
        'term meta update' => [false, 'read', 3, 3, []],
        'term meta set' => [false, 'read', 3, 3, []],
        'term meta delete' => [false, 'read', 2, 2, []],
        'post term set' => [false, 'edit_posts', 2, 20, ['by']],
        'post term add' => [false, 'edit_posts', 3, 20, ['by']],
        'post term remove' => [false, 'edit_posts', 3, 20, ['by']],
        'comment list' => [true, 'moderate_comments', 0, 0, ['post_id', 'status', 'number', 'offset', 'search']],
        'comment count' => [true, 'moderate_comments', 0, 0, ['post_id']],
        'comment create' => [false, 'moderate_comments', 0, 0, ['comment_post_ID', 'comment_content', 'comment_author', 'comment_author_email', 'comment_approved', 'comment_parent', 'comment_author_url', 'comment_date', 'comment_date_gmt', 'comment_type', 'comment_meta']],
        'comment approve' => [false, 'moderate_comments', 1, 1, []],
        'comment unapprove' => [false, 'moderate_comments', 1, 1, []],
        'comment spam' => [false, 'moderate_comments', 1, 1, []],
        'comment unspam' => [false, 'moderate_comments', 1, 1, []],
        'comment trash' => [false, 'moderate_comments', 1, 1, []],
        'comment untrash' => [false, 'moderate_comments', 1, 1, []],
        'comment delete' => [false, 'moderate_comments', 1, 1, ['force']],
        'cli version' => [true, 'read', 0, 0, []],
        'cli info' => [true, 'read', 0, 0, []],
        'media image-size' => [true, 'upload_files', 0, 0, []],
        'db query' => [false, 'manage_options', 1, 1, ['expected-count']],
        'db tables' => [true, 'manage_options', 0, 0, []],
        'db size' => [true, 'manage_options', 0, 0, self::SIZE_FLAGS],
        'db search' => [true, 'manage_options', 1, 7, [...self::SEARCH_SWITCHES, 'limit', 'after-id']],
        'db prefix' => [true, 'manage_options', 0, 0, []],
        'db columns' => [true, 'manage_options', 1, 1, []],
        'config get' => [true, 'manage_options', 1, 1, []],
        'search-replace' => [false, 'manage_options', 2, 20, ['dry-run', 'include-columns', 'skip-columns', 'limit', 'after-id', 'expected-count', 'skip-tables', 'precise', 'verbose', 'report', 'report-changed-only']],
        'plugin search' => [true, 'install_plugins', 1, 1, ['per-page', 'page']],
        'plugin install' => [false, 'install_plugins', 1, 1, ['version', 'activate']],
        'plugin activate' => [false, 'activate_plugins', 1, 1, ['exclude']],
        'plugin deactivate' => [false, 'activate_plugins', 1, 1, ['exclude']],
        'plugin update' => [false, 'update_plugins', 1, 1, []],
        'plugin uninstall' => [false, 'delete_plugins', 1, 1, ['deactivate', 'skip-delete', 'exclude']],
        'plugin verify-checksums' => [true, 'update_plugins', 1, 1, []],
        'plugin auto-updates status' => [true, 'update_plugins', 1, 1, ['enabled-only', 'disabled-only']],
        'plugin auto-updates enable' => [false, 'update_plugins', 1, 1, ['disabled-only']],
        'plugin auto-updates disable' => [false, 'update_plugins', 1, 1, ['enabled-only']],
        'theme install' => [false, 'install_themes', 1, 1, ['version', 'activate']],
        'theme activate' => [false, 'switch_themes', 1, 1, []],
        'theme update' => [false, 'update_themes', 1, 1, []],
        'theme delete' => [false, 'delete_themes', 1, 1, []],
        'core check-update' => [true, 'update_core', 0, 0, []],
        'core update' => [false, 'update_core', 0, 0, []],
        'core update-db' => [false, 'update_core', 0, 0, []],
        'core verify-checksums' => [true, 'update_core', 0, 0, []],
        'maintenance-mode status' => [true, 'manage_options', 0, 0, []],
        'cache type' => [true, 'manage_options', 0, 0, []],
        'cache flush' => [false, 'manage_options', 0, 0, []],
        'cache purge' => [false, 'manage_options', 0, 0, []],
        'litespeed-purge' => [false, 'manage_options', 0, 2, []],
        'elementor flush-css' => [false, 'manage_options', 0, 0, []],
        'elementor flush_css' => [false, 'manage_options', 0, 0, []],
        'rocket clean' => [false, 'manage_options', 0, 0, []],
        'sg purge' => [false, 'manage_options', 0, 0, []],
        'super-cache flush' => [false, 'manage_options', 0, 0, []],
        'w3-total-cache flush' => [false, 'manage_options', 0, 0, []],
        'breeze purge' => [false, 'manage_options', 0, 0, []],
        'rewrite list' => [true, 'manage_options', 0, 0, ['match']],
        'rewrite flush' => [false, 'manage_options', 0, 0, []],
        'rewrite structure' => [false, 'manage_options', 1, 1, ['category-base', 'tag-base']],
        'cron event list' => [true, 'manage_options', 0, 0, ['hook']],
        'cron event run' => [false, 'manage_options', 1, 1, ['due-now', 'exclude']],
        'cron event delete' => [false, 'manage_options', 1, 1, ['due-now', 'exclude']],
        'cron test' => [true, 'manage_options', 0, 0, []],
        'user list' => [true, 'list_users', 0, 0, ['role', 'search', 'number', 'offset']],
        'user get' => [true, 'list_users', 1, 1, []],
        'user create' => [false, 'create_users', 2, 2, ['role', 'display_name', 'first_name', 'last_name', 'user_url', 'send-email', 'nickname', 'description', 'user_nicename', 'rich_editing']],
        'user update' => [false, 'edit_users', 1, 1, ['display_name', 'first_name', 'last_name', 'user_email', 'user_url', 'nickname', 'description', 'role', 'skip-email', 'user_nicename', 'rich_editing', 'syntax_highlighting', 'comment_shortcuts', 'admin_color', 'show_admin_bar_front', 'locale']],
        'user delete' => [false, 'delete_users', 1, 1, ['reassign']],
        'user set-role' => [false, 'promote_users', 2, 2, []],
        'user add-role' => [false, 'promote_users', 2, 2, []],
        'user remove-role' => [false, 'promote_users', 2, 2, []],
        'user add-cap' => [false, 'promote_users', 2, 20, []],
        'user remove-cap' => [false, 'promote_users', 2, 20, []],
        'user meta get' => [true, 'list_users', 2, 2, []],
        'user meta list' => [true, 'list_users', 1, 1, ['keys', 'unserialize']],
        'user meta add' => [false, 'edit_users', 3, 3, []],
        'user meta update' => [false, 'edit_users', 3, 3, []],
        'user meta delete' => [false, 'edit_users', 2, 3, []],
        'role list' => [true, 'list_users', 0, 0, []],
        'role create' => [false, 'promote_users', 1, 2, ['clone']],
        'role delete' => [false, 'promote_users', 1, 1, []],
        'role reset' => [false, 'promote_users', 1, 1, []],
        'cap list' => [true, 'list_users', 1, 1, ['show-grant']],
        'cap add' => [false, 'promote_users', 2, 20, ['grant']],
        'cap remove' => [false, 'promote_users', 2, 20, []],
        'option get' => [true, 'manage_options', 1, 1, []],
        'option pluck' => [true, 'manage_options', 2, 20, []],
        'option list' => [true, 'manage_options', 0, 0, ['search', 'autoload', 'exclude', 'unserialize']],
        'option add' => [false, 'manage_options', 2, 2, ['autoload']],
        'option update' => [false, 'manage_options', 2, 2, ['autoload']],
        'option delete' => [false, 'manage_options', 1, 1, []],
        'option patch' => [false, 'manage_options', 3, 20, []],
        'transient get' => [true, 'manage_options', 1, 1, []],
        'transient list' => [true, 'manage_options', 0, 0, ['search', 'exclude', 'unserialize', 'human-readable']],
        'transient delete' => [false, 'manage_options', 1, 1, ['expired']],
        'theme mod list' => [true, 'edit_theme_options', 0, 0, []],
        'theme mod get' => [true, 'edit_theme_options', 1, 1, []],
        'theme mod set' => [false, 'edit_theme_options', 2, 2, []],
        'menu list' => [true, 'edit_theme_options', 0, 0, []],
        'menu create' => [false, 'edit_theme_options', 1, 1, []],
        'menu item list' => [true, 'edit_theme_options', 1, 1, []],
        'menu item add-custom' => [false, 'edit_theme_options', 3, 3, ['position', 'parent-id', 'description', 'attr-title', 'target', 'classes', 'xfn']],
        'menu item add-post' => [false, 'edit_theme_options', 2, 2, ['title', 'position', 'parent-id', 'description', 'target', 'classes', 'attr-title', 'xfn']],
        'menu item add-term' => [false, 'edit_theme_options', 3, 3, ['title', 'position', 'parent-id', 'description', 'target', 'classes', 'attr-title', 'xfn']],
        'menu item update' => [false, 'edit_theme_options', 1, 1, ['title', 'url', 'link', 'position', 'parent-id', 'description', 'attr-title', 'target', 'classes', 'xfn']],
        'menu item delete' => [false, 'edit_theme_options', 1, 1, []],
        'menu location list' => [true, 'edit_theme_options', 0, 0, []],
        'menu location assign' => [false, 'edit_theme_options', 2, 2, []],
        'sidebar list' => [true, 'edit_theme_options', 0, 0, []],
        'widget list' => [true, 'edit_theme_options', 1, 1, []],
    ];
    private const HELP = 'WP-CLI-compatible commands run through WordPress APIs, without shell access or a WP-CLI binary. Use wp help COMMAND for specific syntax. The wp prefix is optional. In full help, additional_commands lists exact native command names, permissions, positional argument counts and flags; flags lists content, media, term and store adapters. One command per child operation. Use start_fleet_job for ordered background commands across explicit connected sites, get_fleet_job for progress, and cancel_fleet_job to stop commands not yet started. Use --field=KEY or --fields=KEY,KEY on lists, post/term/user/plugin/theme get, theme mod get, core check-update, plugin search, plugin auto-updates status and media image-size. JSON is default; ids/count apply to returned list pages. Post creates are drafts. Use wp post-type list to check cli_content before editing a custom type. For other types discover the owning plugin’s native operation or registered route. Read a post/media version before editing and pass --expected-version. Publication is separate from content edits. Settings values are literal strings by default. On option add/update/patch and theme mod set, --format=json decodes the input value; use --format=plaintext for literal text. Example: wp option patch update my_option layout color green --format=plaintext. db query SELECT/COUNT uses the read ability; INSERT/UPDATE/DELETE uses the write ability. Database reads support single tables or up to four INNER/LEFT joined tables, COUNT/SUM/AVG/MIN/MAX, selected pure functions (see wp help db query), OR/IN/BETWEEN and expressions. Use wp db columns TABLE to discover custom-plugin columns. Joins use authorized/redacted snapshots capped at 1000 rows/table and 4 MiB; narrow single-table reads for larger data. Core changes use typed WordPress APIs. Custom-table INSERT/UPDATE/DELETE uses atomic InnoDB batches of at most 100 matching rows; WHERE is required, and optional --expected-count binds the match count. No DDL, credentials, connection-control tables, filesystem SQL or executable functions. Search-replace --dry-run uses the read ability; live changes use the write ability. Configuration inspection returns non-secret flags only. Unlisted commands are not implemented.';

    public static function register_abilities(): void
    {
        if (!function_exists('wp_register_ability')) { return; }
        foreach ([self::READ => true, self::WRITE => false] as $name => $read) {
            wp_register_ability($name, [
                'label' => $read ? 'WP-CLI: read' : 'WP-CLI: change',
                // Discovery returns at most 600 characters. Keep each complete description within that budget.
                'description' => $read
                    ? 'Run one supported read-only WordPress command, starting with wp. Examples: wp plugin list; wp plugin search rank-math; wp help. Only commands and flags listed by wp help are supported. The wp prefix is optional. Use wp help plugin list for list flags. No shell. JSON is the default. Inspect content, users, settings, plugins, themes and database tables. Use wp help wc for WooCommerce. Post metadata needs edit access and field permission. Plugin and theme lists require activate_plugins and switch_themes respectively. Use ai-puffer/wp-cli-write for changes.'
                    : 'Run one supported WordPress change, starting with wp. Example: wp plugin install seo-by-rank-math --activate. Only commands and flags listed by wp help are supported. The wp prefix is optional. JSON is default. No shell. Existing permissions and approvals apply. Post/media edits need --expected-version from a fresh read. Plugin/theme installs and updates use official WordPress.org packages. Manage WordPress core, content, menus, settings, users, plugins, themes, rewrite and SQL database tables. Check wp help wc for WooCommerce and wp taxonomy list for cli_terms.',
                'category' => Abilities::CATEGORY,
                'input_schema' => ['type' => 'object', 'properties' => ['command' => [
                    'type' => 'string', 'minLength' => 1, 'maxLength' => 12000,
                    'description' => 'One complete command starting with wp. The wp prefix is optional. Use wp help COMMAND via ai-puffer/wp-cli-read for syntax. Match the exact subcommand, positional count and allowed flags. For large reads, filter by ID ranges and select only needed columns. A small LIMIT alone may still scan too many source rows. Normal WP-CLI flags are not automatically supported. Use wp post-type list to check cli_content and native routes. For protected metadata prefer the owning plugin. Never add --force automatically. Use --field or --fields on supported lists and post, term, user, plugin or theme get. JSON is the default output. ' . ($read ? 'Read-only commands only. Examples: wp plugin list; wp plugin search rank-math; wp help.' : 'Website changes only. Example: wp plugin install seo-by-rank-math --activate. Read help with ai-puffer/wp-cli-read.'),
                    'examples' => $read ? ['wp plugin list --status=active --fields=name,version', 'wp plugin search rank-math', 'wp help plugin list'] : ['wp plugin install seo-by-rank-math --activate'],
                ]], 'required' => ['command'], 'additionalProperties' => false],
                // These commands belong to the assistant connection, not the core REST runner.
                'meta' => ['show_in_rest' => false, 'mcp' => ['public' => true],
                    'annotations' => ['readonly' => $read, 'destructive' => !$read]],
                'permission_callback' => static function (): bool {
                    return current_user_can('read') && (current_user_can('edit_posts') || current_user_can('edit_pages')
                        || current_user_can('edit_products') || current_user_can('manage_options'));
                },
                'execute_callback' => static function ($input) use ($read) {
                    // Managed changes go through the executor's journal and approval path, not a direct ability callback.
                    if (!$read) { return new \WP_Error('managed_execution_required', 'Use the connected assistant run_ability tool.'); }
                    $out = self::execute((array) $input, true, false);
                    return $out['state'] === 'succeeded' ? json_decode($out['result']['data_json'], true)
                        : new \WP_Error($out['error']['code'] ?? 'command_failed', $out['error']['message'] ?? self::HELP,
                            isset($out['operation_diagnostics']) ? ['operation_diagnostics' => $out['operation_diagnostics']] : null);
                },
            ]);
        }
    }

    /** Tokenization only: quoted text is literal, with no variable expansion, substitution or command execution. */
    private static function tokens(string $command): array
    {
        if ($command === '' || strlen($command) > 12000 || preg_match('/[\x00-\x1f\x7f]/', $command)) { throw new CliRefusal('invalid_command_line', 'Use one command on one line.'); }
        $tokens = []; $token = ''; $quote = ''; $started = false;
        for ($i = 0, $length = strlen($command); $i < $length; $i++) {
            $char = $command[$i];
            if ($char === '\\' && $quote !== "'") {
                if (++$i >= $length) { throw new CliRefusal('incomplete_escape', 'Incomplete escape.'); }
                $token .= $command[$i]; $started = true; continue;
            }
            if ($quote !== '') {
                if ($char === $quote) { $quote = ''; } else { $token .= $char; }
                continue;
            }
            if ($char === '"' || $char === "'") { $quote = $char; $started = true; continue; }
            if (strpos(';&|<>`$()', $char) !== false) { throw new CliRefusal('shell_operator', 'Shell operators are not supported. Quote literal text.'); }
            if ($char === ' ') {
                if ($started) { $tokens[] = $token; $token = ''; $started = false; }
            } else { $token .= $char; $started = true; }
            if (count($tokens) > 60) { throw new CliRefusal('argument_count', 'Too many arguments.'); }
        }
        if ($quote !== '') { throw new CliRefusal('unclosed_quote', 'Unclosed quote.'); }
        if ($started) { $tokens[] = $token; }
        return ($tokens[0] ?? '') === 'wp' ? array_slice($tokens, 1) : $tokens;
    }

    /** Parse and translate only; does not read or mutate the site. Unknown flags never silently disappear. */
    public static function plan(string $command): array
    {
        $tokens = self::tokens($command);
        try {
            return self::plan_tokens($tokens);
        } catch (CliRefusal $error) {
            // Reuse the router only on flag errors. Never suggest repairing a flag on an unavailable command.
            if (!in_array($error->reason, ['missing_flag_value', 'unsupported_flag', 'unexpected_flag_value', 'unsupported_format', 'invalid_or_duplicate_flag'], true)) {
                throw $error;
            }
            $length = 0;
            foreach ($tokens as $token) {
                if (strncmp($token, '--', 2) === 0) { break; }
                $length++;
            }
            if ($length < 2 || $length === count($tokens)) { throw $error; }
            try {
                self::plan_tokens(array_slice($tokens, 0, $length));
            } catch (CliRefusal $bare) {
                if ($bare->reason === 'command_not_supported') {
                    throw new CliRefusal('command_not_supported', 'This command or argument is unavailable. Use wp help to find supported commands.');
                }
            }
            throw $error;
        }
    }

    /** Only pass bounded, typed selectors to WP_Query. Never forward arbitrary query variables. */
    private static function post_filters(array &$flags): array
    {
        $filters = [];
        $ranges = ['p' => 2147483647, 'post_parent' => 2147483647, 'menu_order' => 2147483647,
            'comment_count' => 2147483647, 'cat' => 2147483647, 'tag_id' => 2147483647,
            'day' => 31, 'hour' => 23, 'minute' => 59, 'second' => 59, 'w' => 53];
        foreach ($ranges as $key => $max) {
            if (!isset($flags[$key])) { continue; }
            $min = in_array($key, ['post_parent', 'menu_order', 'comment_count', 'hour', 'minute', 'second'], true) ? 0 : 1;
            if (!preg_match('/^[0-9]{1,10}$/D', $flags[$key]) || (int) $flags[$key] < $min || (int) $flags[$key] > $max) {
                throw new CliRefusal('invalid_numeric_argument', 'Invalid post filter range.');
            }
            $filters[$key] = (int) $flags[$key];
        }
        foreach (['post__in', 'post__not_in', 'post_parent__in', 'post_parent__not_in', 'author__in', 'author__not_in',
            'category__in', 'category__and', 'category__not_in', 'tag__in', 'tag__and', 'tag__not_in',
            'tag_slug__in', 'tag_slug__and', 'post_name__in', 'category_name', 'tag', 'author_name', 'name'] as $key) {
            if (!isset($flags[$key])) { continue; }
            $values = explode(',', $flags[$key]);
            $list = strpos($key, '__') !== false;
            $slug = !$list || strpos($key, 'slug') !== false || $key === 'post_name__in';
            if (count($values) > ($list ? 50 : 1)) { throw new CliRefusal('invalid_input', 'Too many filter values.'); }
            foreach ($values as $value) {
                if (!preg_match($slug ? '/^[\pL\pN_.-]{1,200}$/uD' : '/^[1-9][0-9]{0,9}$/D', $value)) {
                    throw new CliRefusal('invalid_input', 'Use slugs or positive IDs for this filter.');
                }
            }
            $filters[$key] = !$list ? $values[0] : ($slug ? $values : array_map('intval', $values));
        }
        foreach (['post', 'post_parent', 'author'] as $prefix) {
            if (isset($filters[$prefix . '__in'], $filters[$prefix . '__not_in'])) {
                throw new CliRefusal('invalid_input', 'Choose either inclusion or exclusion for the same field.');
            }
        }
        foreach (['comment_status', 'ping_status'] as $key) {
            if (isset($flags[$key]) && in_array($flags[$key], ['open', 'closed'], true)) { $filters[$key] = $flags[$key]; }
        }
        if (isset($flags['m']) && preg_match('/^[1-9][0-9]{3}(0[1-9]|1[0-2])?$/D', $flags['m'])) { $filters['m'] = $flags['m']; }
        foreach (['exact', 'sentence'] as $key) {
            if (isset($flags['s'], $flags[$key]) && in_array($flags[$key], ['0', '1'], true)) { $filters[$key] = (bool) $flags[$key]; }
        }
        if (isset($flags['s'], $flags['search_columns'])) {
            $columns = explode(',', $flags['search_columns']);
            if (!array_diff($columns, ['post_title', 'post_excerpt', 'post_content'])) { $filters['search_columns'] = $columns; }
        }
        if (isset($flags['title']) && trim($flags['title']) !== '' && mb_strlen($flags['title']) <= 300) { $filters['title'] = $flags['title']; }
        if (($flags['perm'] ?? '') === 'readable') { unset($flags['perm']); }
        $flags = array_diff_key($flags, $filters);
        return $filters;
    }

    /** Only registered public term controllers. Do not build a URL from a supplied taxonomy name. */
    private static function term_route(string $name): ?string
    {
        if ($name === 'category') { return '/wp/v2/categories'; }
        if ($name === 'post_tag') { return '/wp/v2/tags'; }
        $tax = get_taxonomy($name);
        if (!$tax || $tax->_builtin || !$tax->public || !$tax->show_ui || !$tax->show_in_rest) { return null; }
        $route = rest_get_route_for_taxonomy_items($name);
        if (!$route || !preg_match('~^/[a-zA-Z0-9_-]+/v[0-9]+/[a-zA-Z0-9_-]+$~D', $route) || !Guard::allows_rest('POST', $route)) { return null; }
        $controller = $tax->get_rest_controller();
        if (!($controller instanceof \WP_REST_Terms_Controller)) { return null; }
        foreach (['GET' => 'get_items', 'POST' => 'create_item'] as $method => $callback) {
            if ((Guard::route_handler($method, $route)['callback'] ?? null) !== [$controller, $callback]) { return null; }
        }
        return $route;
    }

    /** Fixed WooCommerce resource paths. Never proxy arbitrary flags, verbs or URLs. */
    private const STORE = [
        'product' => ['products', 'name slug sku type status featured catalog_visibility description short_description regular_price sale_price date_on_sale_from date_on_sale_to manage_stock stock_quantity stock_status weight dimensions categories tags brands attributes virtual shipping_class'],
        'product_variation' => ['products/%d/variations', 'sku description regular_price sale_price date_on_sale_from date_on_sale_to manage_stock stock_quantity stock_status weight dimensions attributes virtual shipping_class'],
        'product_cat' => ['products/categories', 'name slug description parent'],
        'product_tag' => ['products/tags', 'name slug description'],
        'product_shipping_class' => ['products/shipping_classes', 'name slug description'],
        'product_attribute' => ['products/attributes', 'name slug type order_by has_archives'],
        'product_attribute_term' => ['products/attributes/%d/terms', 'name slug description'],
        'product_brand' => ['products/brands', 'name slug description parent'],
        'product_review' => ['products/reviews', 'status'],
        'customer' => ['customers', ''],
        'tax' => ['taxes', ''],
        'tax_class' => ['taxes/classes', ''],
        'shipping_method' => ['shipping_methods', ''],
        'shipping_zone_location' => ['shipping/zones/%d/locations', ''],
        'shop_coupon' => ['coupons', 'code amount discount_type description date_expires usage_limit usage_limit_per_user minimum_amount maximum_amount individual_use free_shipping'],
        'shop_order' => ['orders', 'status'],
        'order_note' => ['orders/%d/notes', 'note customer_note'],
        'shipping_zone' => ['shipping/zones', 'name order'],
        'shipping_zone_method' => ['shipping/zones/%d/methods', 'method_id enabled order'],
    ];

    private const STORE_FILTERS = 'page per_page search status sku slug category tag brand stock_status orderby order product type parent hide_empty featured on_sale min_price max_price after before customer';

    private static function store_verbs(string $resource): array
    {
        if (in_array($resource, ['shipping_zone_location', 'shipping_method', 'tax_class'], true)) { return ['list']; }
        if (!self::STORE[$resource][1]) { return ['list', 'get']; }
        if ($resource === 'order_note') { return ['list', 'get', 'create']; }
        if (in_array($resource, ['shop_order', 'product_review'], true)) { return ['list', 'get', 'update']; }
        return ['list', 'get', 'create', 'update'];
    }

    private static function store_command(array $words, array $flags, callable $positive): array
    {
        $resource = $words[1] ?? '';
        $verb = $words[2] ?? '';
        $read = in_array($verb, ['list', 'get'], true);
        if (!defined('WC_VERSION') || !isset(self::STORE[$resource]) || !in_array($verb, self::store_verbs($resource), true)) {
            throw new CliRefusal('store_command_unavailable', 'Check wp help wc for installed commands. Use a registered WooCommerce REST operation if available and permitted.');
        }
        [$path, $fields] = self::STORE[$resource];
        $nested = strpos($path, '%d') !== false;
        $item = $verb === 'get' || $verb === 'update';
        if (count($words) !== 3 + (int) $nested + (int) $item) { throw new CliRefusal('argument_count', 'Check the required parent and item IDs in wp help wc.'); }
        if ($nested) { $path = sprintf($path, $words[3] === '0' && strpos($path, 'shipping/') === 0 ? 0 : $positive($words[3])); }
        if ($item) { $path .= '/' . ($resource === 'shipping_zone' && $read && end($words) === '0' ? 0 : $positive(end($words))); }
        $route = '/wc/v3/' . $path;
        $method = $read ? 'GET' : ($item ? 'PUT' : 'POST');
        if (!$read && !$flags) {
            throw new CliRefusal('store_command_unavailable', 'Check wp help wc for permitted changes and fields.');
        }
        $handler = Guard::route_handler($method, $route);
        // Some WooCommerce reads wrap the handler in a cache closure. Check the permission controller.
        $permission = $handler['permission_callback'] ?? null;
        if (!is_array($permission) || !(($permission[0] ?? null) instanceof \WC_REST_Controller) || !Guard::allows_rest($method, $route)) {
            throw new CliRefusal('store_command_unavailable', 'This WooCommerce route is unavailable on the site.');
        }
        $allowed = explode(' ', $read ? ($item ? '' : self::STORE_FILTERS) : $fields);
        foreach ($flags as $key => $value) {
            if (!in_array($key, $allowed, true) || !isset($handler['args'][$key])) {
                throw new CliRefusal('unsupported_flag', 'Check wp help wc for supported fields. Do not drop filters.');
            }
            $type = $handler['args'][$key]['type'] ?? '';
            if (in_array('boolean', (array) $type, true)) {
                if ($key === 'manage_stock' && $value === 'parent' && $resource === 'product_variation') { continue; }
                if (!in_array($value, ['true', 'false'], true)) { throw new CliRefusal('invalid_command_arguments', 'Use true or false for boolean fields.'); }
                $flags[$key] = $value === 'true';
            } elseif (!$read && in_array($key, ['attributes', 'dimensions', 'categories', 'tags', 'brands'], true)) {
                $value = json_decode($value);
                if ($key === 'dimensions' ? !is_object($value) : !is_array($value)) {
                    throw new CliRefusal('invalid_command_arguments', 'Supply JSON for structured fields.');
                }
                $flags[$key] = $value;
            }
        }
        if (!$read && $resource === 'shop_order' && !in_array($flags['status'] ?? '', ['pending','on-hold','processing','completed','cancelled'], true)) {
            throw new CliRefusal('store_command_unavailable', 'Use a supported order status. Payments and refunds are not available here.');
        }
        if ($resource === 'order_note' && !$read && ($flags['customer_note'] ?? false) !== false) {
            throw new CliRefusal('store_command_unavailable', 'Only private order notes are available here.');
        }
        if ($resource === 'product' && $verb === 'create') {
            if (trim($flags['name'] ?? '') === '') { throw new CliRefusal('invalid_command_arguments', 'Supply --name for a new product.'); }
            $flags['status'] = $flags['status'] ?? 'draft';
        }
        $args = ['route' => $route];
        if (!$read) { $args['method'] = $method; }
        $args[$read ? 'query_json' : 'body_json'] = wp_json_encode((object) $flags);
        return [$args, $read];
    }

    private static function plan_tokens(array $tokens): array
    {
        $words = []; $flags = [];
        for ($index = 0, $count = count($tokens); $index < $count; $index++) {
            $token = $tokens[$index];
            if (strncmp($token, '--', 2) !== 0) { $words[] = $token; continue; }
            $parts = explode('=', substr($token, 2), 2);
            $key = $parts[0];
            if (isset($flags[$key]) || !preg_match('/^[a-z][a-zA-Z0-9_-]*$/D', $key)) { throw new CliRefusal('invalid_or_duplicate_flag', 'Invalid or duplicate flag.'); }
            $prefix = implode(' ', array_slice($words, 0, 2));
            if ($prefix === 'rewrite flush' && $key === 'hard') {
                throw new CliRefusal('rewrite_hard', 'A hard flush can change server files. Only use wp rewrite flush if refreshing WordPress rules alone meets the request.');
            }
            $switches = [
                'cron event' => ['due-now'], 'transient delete' => ['expired'], 'option list' => ['unserialize'],
                'plugin auto-updates' => ['enabled-only', 'disabled-only'], 'user update' => ['skip-email'],
                'post delete' => ['defer-term-counting'], 'user create' => ['send-email'],
                'transient list' => ['human-readable', 'unserialize'],
                'cap list' => ['show-grant'], 'plugin list' => ['skip-update-check', 'recently-active'],
                'theme list' => ['skip-update-check'], 'core version' => ['extra'],
                'post meta' => ['single', 'unserialize'], 'term meta' => ['unserialize', 'single'], 'user meta' => ['unserialize'],
                'db size' => self::SIZE_FLAGS, 'db search' => self::SEARCH_SWITCHES, 'media import' => ['skip-duplicates', 'featured_image']];
            if (($prefix === 'post create' || $prefix === 'post update') && $key === 'post_mime_type') {
                throw new CliRefusal('unsupported_flag', 'A MIME label cannot convert a post or image. Use wp media import for an image or wp post list --post_mime_type=image/png to find PNG attachments.');
            }
            if (($words[0] ?? '') === 'search-replace' && in_array($key, ['before_context', 'after_context', 'log'], true)) {
                throw new CliRefusal('unsupported_flag', 'Text logging is unavailable. Remove logging and context flags and preview with --dry-run --verbose to see affected rows and columns without surrounding text.');
            }
            if ($prefix === 'media import' && in_array($key, ['skip-copy', 'destination-dir', 'preserve-filetime'], true)) {
                throw new CliRefusal('unsupported_flag', 'Only public HTTPS imports are supported. Local file paths and source timestamps are unavailable.');
            }
            if ((($words[0] ?? '') === 'search-replace' && in_array($key, ['precise', 'verbose', 'report', 'report-changed-only'], true))
                || ($words === ['help'] && $key === 'full') || in_array($key, $switches[$prefix] ?? [], true) || in_array($key, ['porcelain', 'force', 'activate', 'deactivate', 'skip-delete', 'dry-run'], true)) {
                if (count($parts) !== 1 && !($key === 'porcelain' && $parts[1] === 'id' && array_slice($words, 0, 2) === ['media', 'import'])) {
                    throw new CliRefusal('unexpected_flag_value', 'Use boolean flags without a value.');
                }
                $flags[$key] = true;
            }
            elseif (count($parts) === 2) { $flags[$key] = $parts[1]; }
            elseif (isset($tokens[$index + 1]) && strncmp($tokens[$index + 1], '--', 2) !== 0) { $flags[$key] = $tokens[++$index]; }
            else {
                // A bare unsupported switch (e.g. --all) must never invite a retry with an invented value.
                $known = self::NATIVE[implode(' ', array_slice($words, 0, 3))][4] ?? self::NATIVE[$prefix][4] ?? [];
                if ($prefix === 'media import') { $known = array_merge(array_keys(self::IMPORT_FIELDS), ['post_id']); }
                if (!in_array($key, $known, true) && !in_array($key, ['format', 'field', 'fields', 'expected-version', 'status', 'update',
                    's', 'post_type', 'post_status', 'paged', 'posts_per_page', 'author', 'year', 'monthnum', 'orderby', 'order', 'offset', 'post_title', 'post_content', 'post_excerpt', 'post_name',
                    'post_category', 'tags_input', 'featured_media', 'publish-at', 'title', 'alt', 'search', 'page', 'number', 'name', 'slug', 'description', 'parent'], true)) {
                    throw new CliRefusal('unsupported_flag', 'Unsupported switch. Check wp help for supported flags.');
                }
                throw new CliRefusal('missing_flag_value', 'This flag needs a value. Use --flag=value.');
            }
        }
        $porcelain = $flags['porcelain'] ?? false; unset($flags['porcelain']);
        $input_format = $flags['format'] ?? null;
        $format = $input_format ?? 'json'; unset($flags['format']);
        if ($format === 'plaintext' && in_array(implode(' ', array_slice($words, 0, 2)), ['option add', 'option update', 'option patch', 'theme mod'], true)) { $format = 'json'; }
        if (!in_array($format, ['json', 'ids', 'count'], true)) { throw new CliRefusal('unsupported_format', 'Supported formats: json, ids, count.'); }
        $group = $words[0] ?? ''; $action = $words[1] ?? ''; $tool = ''; $args = []; $read = true;
        $consume = static function (array $mapping) use (&$flags, &$args): void {
            foreach ($mapping as $flag => $field) {
                if (array_key_exists($flag, $flags)) { $args[$field] = $flags[$flag]; unset($flags[$flag]); }
            }
        };
        $positive = static function ($value): int {
            if (!is_string($value) || !preg_match('/^[1-9][0-9]{0,9}$/D', $value)) { throw new CliRefusal('invalid_numeric_argument', 'Use a positive integer ID or page size.'); }
            return (int) $value;
        };
        // The media-list alias maps to the same attachment read, not a second media implementation.
        if ($words === ['media', 'list']) { $words = ['post', 'list']; $group = 'post'; $flags['post_type'] = 'attachment'; }
        $fields = null;
        if (isset($flags['fields']) || isset($flags['field'])) {
            $single = isset($flags['field']);
            $fields = explode(',', $flags['field'] ?? $flags['fields']);
            if (count(array_unique($fields)) !== count($fields) || ($single && (isset($flags['fields']) || count($fields) !== 1)) || $format !== 'json'
                || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*(,[a-zA-Z_][a-zA-Z0-9_]*){0,29}$/D', implode(',', $fields))) {
                throw new CliRefusal('unsupported_flag', 'Use --field=KEY or --fields=KEY,KEY on a supported list or get command with JSON output.');
            }
            unset($flags['fields'], $flags['field']);
        }
        $list_filters = [];
        // Inventory always uses cached updates. Metadata reads already use WordPress's decoded values.
        $recent = $words === ['plugin', 'list'] && isset($flags['recently-active']);
        $extra = $words === ['core', 'version'] && isset($flags['extra']);
        if ($extra) { unset($flags['extra']); }
        if ($recent) { unset($flags['recently-active']); }
        if (in_array($words, [['plugin', 'list'], ['theme', 'list']], true)) {
            unset($flags['skip-update-check']);
            foreach (['status' => ['active', 'inactive', 'must-use', 'active-network'], 'update' => ['available', 'none']] as $flag => $values) {
                if (!isset($flags[$flag])) { continue; }
                if (!in_array($flags[$flag], $values, true) || ($group === 'theme' && in_array($flags[$flag], ['must-use', 'active-network'], true))) {
                    throw new CliRefusal('unsupported_flag', 'Unsupported list filter. Check wp help for accepted values.');
                }
                $list_filters[$flag] = $flags[$flag];
                unset($flags[$flag]);
            }
        }
        if ($words === ['theme', 'restore-backup']) {
            if (!isset($flags['expected-version']) || !preg_match('/^[0-9a-f]{64}$/D', $flags['expected-version'])) {
                throw new CliRefusal('missing_expected_version', 'Use the live version from ai-puffer/theme-status for this Premium workspace.');
            }
            $tool = 'theme_rollback';
            $read = false;
            $consume(['expected-version' => 'version']);
        } elseif ($group === 'help') {
            if (count($words) > 4) { throw new CliRefusal('argument_count', 'Use help followed by a command name.'); }
            if ($words === ['help']) { unset($flags['full']); }
            $tool = 'help';
            $args['topic'] = implode(' ', array_slice($words, 1));
        }
        elseif (in_array($words, [['core', 'version'], ['plugin', 'list'], ['theme', 'list']], true)) { $tool = 'get_site_overview'; }
        elseif (in_array($group, ['post', 'media'], true)) {
            if ($group === 'post' && $action === 'meta' && ($words[4] ?? '') === '_wp_attachment_image_alt'
                && (($words[2] === 'get' && count($words) === 5) || ($words[2] === 'update' && count($words) === 6))) {
                $read = $words[2] === 'get'; $tool = $read ? 'get_media' : 'update_media'; $args['id'] = $positive($words[3]);
                if (!$read) {
                    $args['alt_text'] = $words[5]; $consume(['expected-version' => 'version']);
                    if (!isset($args['version'])) { throw new CliRefusal('missing_expected_version', 'Read the image with wp post get ID, then pass --expected-version=VERSION.'); }
                }
            } elseif ($group === 'media' && $action !== 'import' && !isset(self::NATIVE['media ' . $action])) {
                throw new CliRefusal('command_not_supported', 'Use wp post list --post_type=attachment, wp post get ID, or wp post meta update ID _wp_attachment_image_alt VALUE.');
            } elseif ($action === 'list' && count($words) === 2) {
                $tool = 'search_content';
                if (isset($flags['page_id']) || isset($flags['pagename'])) {
                    if (($flags['post_type'] ?? 'page') !== 'page' || isset($flags['page_id'], $flags['pagename']) || isset($flags['p']) || isset($flags['name'])) {
                        throw new CliRefusal('invalid_input', 'Use a single page selector.');
                    }
                    $flags['post_type'] = 'page';
                    if (isset($flags['page_id'])) { $flags['p'] = $flags['page_id']; }
                    else { $flags['name'] = $flags['pagename']; }
                    unset($flags['page_id'], $flags['pagename']);
                }
                if (isset($flags['post_mime_type'])) {
                    if (($flags['post_type'] ?? 'attachment') !== 'attachment' || !preg_match('~^image/[a-z0-9.+-]+$~D', $flags['post_mime_type'])) {
                        throw new CliRefusal('invalid_input', 'Only image attachment MIME types are supported.');
                    }
                    $flags['post_type'] = 'attachment';
                    $args['image_mime'] = $flags['post_mime_type'];
                    unset($flags['post_mime_type']);
                }
                if (isset($flags['meta_key'])) {
                    $key = $flags['meta_key'];
                    if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{0,99}$/D', $key) || Guard::private_key($key)
                        || ($flags['meta_compare'] ?? '=') !== '=' || strlen($flags['meta_value'] ?? '') > 200
                        || ($flags['post_type'] ?? 'post') === 'attachment') {
                        throw new CliRefusal('invalid_input', 'Use a public post field and an optional exact value.');
                    }
                    $consume(['meta_key' => 'public_field', 'meta_value' => 'public_value']);
                    unset($flags['meta_compare']);
                }
                $args['filters'] = self::post_filters($flags);
                $consume(['s' => 'query', 'post_type' => 'post_type', 'post_status' => 'status', 'paged' => 'page', 'posts_per_page' => 'per_page']);
                foreach (['author' => 2147483647, 'year' => 9999, 'monthnum' => 12, 'offset' => 1000000] as $key => $max) {
                    if (!isset($flags[$key])) { continue; }
                    $value = $flags[$key];
                    if (!preg_match('/^[0-9]{1,10}$/D', $value) || (int) $value > $max || ($key !== 'offset' && (int) $value < 1)
                        || ($key === 'year' && (int) $value < 1000)) {
                        throw new CliRefusal('invalid_numeric_argument', 'Use a positive author ID, a four-digit year, monthnum 1–12 and offset 0–1000000.');
                    }
                    $args[$key] = (int) $value;
                    unset($flags[$key]);
                }
                if (isset($flags['orderby'])) {
                    $sort = strtolower($flags['orderby']);
                    if (!in_array($sort, ['id', 'date', 'modified', 'title', 'name', 'author', 'menu_order', 'parent', 'comment_count'], true)) {
                        throw new CliRefusal('invalid_command_arguments', 'Unsupported sort field. See wp help post list.');
                    }
                    $args['orderby'] = $sort === 'id' ? 'ID' : $sort;
                    unset($flags['orderby']);
                }
                if (isset($flags['order'])) {
                    $args['order'] = strtoupper($flags['order']);
                    if (!in_array($args['order'], ['ASC', 'DESC'], true)) { throw new CliRefusal('invalid_command_arguments', 'Use --order=ASC or --order=DESC.'); }
                    unset($flags['order']);
                }
                if (($args['post_type'] ?? '') === 'attachment') {
                    if (isset($args['status']) && !in_array($args['status'], ['inherit', 'any'], true)) { throw new CliRefusal('unsupported_post_status', 'Attachment lists support inherit/any status.'); }
                    $tool = 'search_media'; unset($args['post_type'], $args['status']);
                }
                foreach (['page', 'per_page'] as $field) { if (isset($args[$field])) { $args[$field] = $positive($args[$field]); } }
            } elseif ($action === 'get' && count($words) === 3) {
                $tool = 'get_content'; $args['id'] = $positive($words[2]);
            } elseif ($action === 'create' && count($words) === 2) {
                $tool = 'create_draft'; $read = false;
                if (isset($flags['from-post'])) {
                    $args['source_id'] = $positive($flags['from-post']);
                    unset($flags['from-post']);
                }
                if (isset($flags['post_status'])) {
                    if ($flags['post_status'] !== 'draft') { throw new CliRefusal('unsupported_post_status', 'Create the draft first, read its version, then publish with post update.'); }
                    unset($flags['post_status']);
                }
                $consume(['post_type' => 'post_type', 'post_title' => 'title', 'post_content' => 'content', 'post_excerpt' => 'excerpt', 'post_name' => 'slug']);
            } elseif ($action === 'update' && count($words) === 3) {
                $read = false; $args['id'] = $positive($words[2]); $consume(['expected-version' => 'version']);
                if (!isset($args['version'])) { throw new CliRefusal('missing_expected_version', 'Read with wp post get ID, then pass its version as --expected-version=VERSION.'); }
                if (isset($flags['post_status'])) {
                    if (!in_array($flags['post_status'], ['publish', 'future'], true)) { throw new CliRefusal('unsupported_post_status', 'Only publication/scheduling is supported here; ordinary updates keep the current status.'); }
                    $tool = 'publish_content';
                    $consume(['post_title' => 'title']);
                    if ($flags['post_status'] === 'future' && !isset($flags['publish-at'])) { throw new CliRefusal('missing_publish_time', 'Scheduling requires --publish-at=ISO_DATE_WITH_TIMEZONE.'); }
                    unset($flags['post_status']); $consume(['publish-at' => 'publish_at']);
                } else {
                    $tool = 'update_content';
                    $consume(['post_type' => 'expected_type']);
                    $consume(['post_title' => 'title', 'post_content' => 'content', 'post_excerpt' => 'excerpt', 'post_name' => 'slug']);
                }
            } elseif ($group === 'media' && $action === 'import' && count($words) === 3) {
                $tool = 'upload_media'; $read = false; $args['url'] = $words[2];
                $consume(self::IMPORT_FIELDS);
                if (isset($flags['post_id'])) { $args['parent'] = $positive($flags['post_id']); unset($flags['post_id']); }
                if (isset($args['featured']) && empty($args['parent'])) { throw new CliRefusal('invalid_command_arguments', '--featured_image requires --post_id.'); }
                if (isset($args['filename']) && (validate_file($args['filename']) !== 0 || preg_match('~[/\\\\:]~', $args['filename']) || !sanitize_file_name($args['filename']) || strlen($args['filename']) > 180)) {
                    throw new CliRefusal('invalid_command_arguments', 'Supply a short filename without a path.');
                }
            }
            if (in_array($tool, ['create_draft', 'update_content'], true)) {
                $options = ['comment_status', 'ping_status', 'menu_order', 'post_parent', 'meta_input', 'post_date', 'post_date_gmt'];
                if (isset($flags['post_date'], $flags['post_date_gmt'])) { throw new CliRefusal('invalid_input', 'Supply one local or UTC date.'); }
                foreach ($options as $option) {
                    if (isset($flags[$option])) {
                        $args['post_options'][$option] = $flags[$option];
                        unset($flags[$option]);
                    }
                }
                if (isset($flags['tax_input'])) {
                    $terms = json_decode($flags['tax_input']);
                    if (!is_object($terms) || !(array) $terms || array_diff(array_keys((array) $terms), ['category', 'post_tag'])) {
                        throw new CliRefusal('invalid_input', 'Use category or post_tag arrays of term IDs.');
                    }
                    foreach (['category' => 'post_category', 'post_tag' => 'tags_input'] as $taxonomy => $option) {
                        if (!property_exists($terms, $taxonomy)) { continue; }
                        $ids = $terms->$taxonomy;
                        if (isset($flags[$option]) || !is_array($ids) || count($ids) > 100 || array_filter($ids, static function ($id) { return !is_int($id) || $id < 1; })) {
                            throw new CliRefusal('invalid_input', 'Specify each taxonomy once with up to 100 positive IDs.');
                        }
                        $flags[$option] = implode(',', $ids);
                    }
                    unset($flags['tax_input']);
                }
                foreach (['post_category' => 'categories', 'tags_input' => 'tags'] as $flag => $field) {
                    if (isset($flags[$flag])) { $args[$field] = $flags[$flag] === '' ? [] : array_map($positive, explode(',', $flags[$flag])); unset($flags[$flag]); }
                }
                if (isset($flags['featured_media'])) { $args['featured_media'] = $flags['featured_media'] === '0' ? 0 : $positive($flags['featured_media']); unset($flags['featured_media']); }
            }
        } elseif ($group === 'wc') {
            [$args, $read] = self::store_command($words, $flags, $positive);
            $tool = $read ? 'read_rest_route' : 'write_rest_route';
            $action = $words[2];
            $flags = [];
        } elseif ($group === 'term' && in_array($action, ['list', 'get', 'create', 'update', 'delete'], true)) {
            $route = self::term_route($words[2] ?? '');
            if (!$route) { throw new CliRefusal('term_taxonomy_unavailable', 'Choose a taxonomy with cli_terms in wp taxonomy list. Internal and non-REST taxonomies are unavailable.'); }
            if ($action === 'create') {
                if (trim($words[3] ?? '') === '') { throw new CliRefusal('term_name_missing', 'Supply a name after the taxonomy. A slug alone is not a name.'); }
                if (count($words) > 4) { throw new CliRefusal('term_name_multiple', 'Pass exactly one name. Quote a multiword name, for example wp term create category "Red Apple" --slug=red-apple.'); }
            }
            $body = [];
            if ($action === 'list' && count($words) === 3) {
                $tool = 'read_rest_route'; $consume(['search' => 'search', 'page' => 'page', 'number' => 'per_page']);
                foreach (['page', 'per_page'] as $field) { if (isset($args[$field])) { $args[$field] = $positive($args[$field]); } }
                $args = ['query_json' => wp_json_encode((object) $args)];
            } elseif (in_array($action, ['get', 'update', 'delete'], true) && count($words) === 4) {
                if (($flags['by'] ?? '') === 'id') { unset($flags['by']); }
                $route .= '/' . $positive($words[3]); $read = $action === 'get';
                if (!in_array($words[2], ['category', 'post_tag'], true)) {
                    $method = $read ? 'GET' : ($action === 'delete' ? 'DELETE' : 'POST');
                    $expected = [get_taxonomy($words[2])->get_rest_controller(), $action . '_item'];
                    if ((Guard::route_handler($method, $route)['callback'] ?? null) !== $expected) {
                        throw new CliRefusal('term_taxonomy_unavailable', 'This taxonomy does not offer the requested term operation.');
                    }
                }
                $tool = $read ? 'read_rest_route' : 'write_rest_route';
                if (!$read) { $args['method'] = $action === 'delete' ? 'DELETE' : 'POST'; }
            } elseif ($action === 'create' && count($words) === 4) {
                $read = false; $tool = 'write_rest_route'; $args['method'] = 'POST'; $body['name'] = $words[3];
            }
            if (!$tool) { throw new CliRefusal('argument_count', 'Use wp help term for the required taxonomy and ID.'); }
            if (!$read && $action !== 'delete') {
                if (isset($flags['parent']) && !is_taxonomy_hierarchical($words[2])) {
                    throw new CliRefusal('unsupported_flag', 'This taxonomy has no parent terms.');
                }
                foreach (['name', 'slug', 'description', 'parent'] as $field) {
                    if (!isset($flags[$field])) { continue; }
                    if ($field === 'name' && isset($body['name'])) { throw new CliRefusal('duplicate_argument', 'Specify a term name once.'); }
                    $body[$field] = $field === 'parent' ? ($flags[$field] === '0' ? 0 : $positive($flags[$field])) : $flags[$field]; unset($flags[$field]);
                }
            }
            if ($action === 'delete' && !$read) { $body['force'] = true; }
            $args['route'] = $route;
            if ($body) { $args['body_json'] = wp_json_encode($body); }
        }
        if ($tool === '') {
            foreach (self::NATIVE as $key => [$native_read, $cap, $min, $max, $accepted]) {
                $prefix = explode(' ', $key);
                if (array_slice($words, 0, count($prefix)) !== $prefix) { continue; }
                $positionals = array_slice($words, count($prefix));
                $unsupported_flags = array_diff(array_keys($flags), $accepted);
                if (count($positionals) < $min || count($positionals) > $max || $unsupported_flags) {
                    if ($key === 'db query' && !$unsupported_flags) {
                        throw new CliRefusal('argument_count', 'Pass one SQL statement as a single argument. Put double quotes around the entire statement and keep flags outside the quotes.');
                    }
                    $reason = $unsupported_flags ? 'unsupported_flag' : 'argument_count';
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The fixed reason and static flag names are returned as signed JSON; HTML consumers escape when rendering.
                    throw new CliRefusal($reason, 'Invalid arguments. Supported flags: ' . implode(', ', $accepted));
                }
                if ($key === 'menu item update' && isset($flags['link'])) {
                    if (isset($flags['url'])) { throw new CliRefusal('invalid_command_arguments', 'Pass either --link or --url.'); }
                    $flags['url'] = $flags['link'];
                    unset($flags['link']);
                }
                $tool = 'cli_native'; $read = $native_read;
                $args = ['key' => $key, 'positionals' => $positionals, 'flags' => $flags, 'cap' => $cap, 'input_format' => $input_format]; $flags = []; break;
            }
        }
        if ($tool === 'cli_native' && ($args['key'] === 'db query' || $args['key'] === 'search-replace')) { $read = $args['key'] === 'db query' ? (bool) preg_match('/^\s*SELECT\b/i', $args['positionals'][0]) : !empty($args['flags']['dry-run']); }
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Static help is returned in signed JSON; HTML views escape it at rendering time.
        if ($tool === '') { throw new CliRefusal('command_not_supported', 'This command or positional argument is not implemented. ' . self::HELP); }
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Flag names match the ASCII allowlist above; this is a JSON error, not HTML output.
        if ($flags) { throw new CliRefusal('unsupported_flag', 'Unsupported flag(s): ' . implode(', ', array_keys($flags)) . '. Use wp help.'); }
        if ($format !== 'json' && $action !== 'list' && !($tool === 'cli_native' && substr($args['key'], -5) === ' list')) { throw new CliRefusal('unsupported_format', 'ids/count formats apply to lists only.'); }
        if ($porcelain && $action !== 'create' && $tool !== 'upload_media' && strpos($args['key'] ?? '', 'menu item add-') !== 0) {
            throw new CliRefusal('unsupported_format', 'Use porcelain only when creating or importing an item.');
        }
        $field_group = $group;
        $single_record = false;
        if ($fields) {
            $command = $args['key'] ?? ($group . ' ' . $action);
            $single_record = in_array($command, self::FIELD_READS, true) || $command === 'wc get';
            if (!$read || (!$single_record && substr($command, -5) !== ' list' && !in_array($command, ['plugin search', 'media image-size'], true))) {
                throw new CliRefusal('unsupported_flag', 'Field selection requires a supported read.');
            }
            $field_group = $command === 'plugin search' ? $command : substr($command, 0, strrpos($command, ' '));
        }
        return ['recent' => $recent, 'extra' => $extra, 'fields' => $fields, 'single' => $single ?? false, 'filters' => $list_filters,
            'tool' => $tool, 'args' => (object) $args, 'read' => $read, 'format' => $format, 'group' => $group, 'field_group' => $field_group,
            'single_record' => $single_record, 'porcelain' => $porcelain];
    }

    public static function dispatch($result, string $name, $input, bool $preview)
    {
        if ($name !== self::WRITE) { return $result; }
        return self::execute((array) $input, false, $preview);
    }

    private static function can_rollback_theme(): bool
    {
        return class_exists(\WPAICG\Lib\Mcp\Themes::class) && function_exists('wp_has_ability') && wp_has_ability('ai-puffer/theme-rollback');
    }

    private static function execute(array $input, bool $read, bool $preview): array
    {
        try {
            $plan = self::plan($input['command'] ?? '');
            if ($read !== $plan['read']) { throw new CliRefusal($plan['read'] ? 'use_read_ability' : 'use_write_ability', $plan['read'] ? 'Use ai-puffer/wp-cli-read.' : 'This command changes the site. Use ai-puffer/wp-cli-write.'); }
            if ($plan['tool'] === 'theme_rollback') {
                if (!self::can_rollback_theme()) { return Operations::error('permission_denied'); }
                return \WPAICG\Lib\Mcp\Themes::execute('rollback', (array) $plan['args'], $preview);
            }
            if ($plan['tool'] === 'help') {
                $out = ['state' => 'succeeded', 'actions_used' => 1, 'result' => ['help' => self::HELP,
                    'additional_commands' => self::NATIVE, 'conditional_read_commands' => ['db query' => 'SELECT/COUNT uses wp-cli-read; INSERT/UPDATE/DELETE uses wp-cli-write.', 'search-replace' => '--dry-run uses wp-cli-read; live changes use wp-cli-write.'], 'flags' => [
                        'plugin list' => 'skip-update-check (cached), recently-active, status=active|inactive|must-use|active-network, update=available|none (cached), fields=name,title,file,version,status,update,update_version',
                        'theme list' => 'skip-update-check (cached), status=active|inactive, update=available|none (cached), fields=name,title,version,status,update,update_version',
                        'litespeed-purge' => 'No argument or all clears the full cache. For one path use url https://your-site/path/ on this site. Never replace a targeted purge with all.',
                        'post-type list' => 'cli_content identifies eligible types for post list, get, create, update, publish and delete. Permissions still apply.',
                        'core version' => 'extra', 'post get' => 'ID, --field or --fields (ID, post_title, post_name, post_type, post_content, post_excerpt, post_status, post_date_gmt, comment_status, ping_status or returned keys)', 'media list' => 's, paged, posts_per_page', 'term get' => 'taxonomy ID [--by=id]', 'term delete' => 'taxonomy ID [--by=id]',
                        'post list' => 'meta_key and optional meta_value (administrator, unreserved public fields only), post_mime_type (images), p, page_id, pagename, m (YYYY or YYYYMM), sentence=1, exact=1, search_columns, title, name, author_name, post_parent, menu_order, comment_status, ping_status, comment_count, day, hour, minute, second, w, cat, category_name, tag, tag_id, post_name__in, post/author/post_parent/category/tag __in or __not_in, category__and, tag__and, tag_slug__in, tag_slug__and (comma-separated lists up to 50), post_type, post_status, s, author (ID), year, monthnum (1–12), orderby (ID, date, modified, title, name, author, menu_order, parent, comment_count), order (ASC or DESC), offset (skip before paging), paged, posts_per_page', 'post create' => 'from-post (copy classic post or page title, text and excerpt to a draft), post_date_gmt, post_title, post_content, post_excerpt, post_name, post_type, post_status=draft, post_date (site-local YYYY-MM-DD HH:MM:SS), post_parent, menu_order, comment_status=open|closed, ping_status=open|closed (post types supporting trackbacks), meta_input (JSON object of public scalar fields), post_category/tags_input (term IDs) or tax_input (JSON category/post_tag ID arrays), featured_media', 'post update' => 'quoted expected-version plus post_date or post_date_gmt for historical dates, post_title/post_content/post_excerpt/post_name/post_category/tags_input/featured_media/post_parent/menu_order/comment_status/ping_status/meta_input (public scalar JSON object) or post_status=publish|future with optional post_title, publish-at. post_type on ordinary updates must match', 'media import' => 'Public HTTPS image. title, alt, post_id, post_name (attachment slug), file_name, caption, desc, featured_image (requires post_id), skip-duplicates (skip entire import on a matching image previously imported by this CLI). No local path or timestamp flags.',
                        'db size' => 'Current site estimate including indexes. --tables for largest 200, --human-readable. All-table flags remain site scoped. Multisite only includes registered blog tables.',
                        'db search' => 'TEXT [TABLE ...] searches standard posts/pages/attachments, public postmeta, comments, terms, term_taxonomy and basic site identity options only. Broad flags never expand beyond these fields. Network-wide searches are unavailable. Simple regex without groups. First match per field up to 100 characters. Follow each table cursor using TABLE --after-id=N. --limit=1..100 rows per table.', 'post meta update' => 'Attachment alt uses expected-version; use the owning plugin for protected metadata. Use --force only for an explicitly authorized field and change. Credential and connection metadata is never exposed.', 'taxonomy list' => 'cli_terms marks taxonomies supported by term commands. WordPress permissions still apply.',
                        'term list' => 'TAXONOMY [--search=TEXT] [--page=N] [--number=1..100]', 'term get' => 'TAXONOMY ID', 'term delete' => 'TAXONOMY ID',
                        'term create' => 'TAXONOMY "Term name" [--slug=slug] [--description=TEXT] [--parent=ID]. Use wp taxonomy list to find cli_terms.',
                        'term update' => 'TAXONOMY ID [--name=NAME] [--slug=slug] [--description=TEXT] [--parent=ID]',
                        'rewrite flush' => 'Refresh WordPress rewrite rules only. No flags or server-file updates.',
                        'db tables' => 'Current-site tables with inspectable columns. Check columns before querying. Protected fields stay hidden.'], 'format' => 'json default; ids/count on lists. No implicit shell expansion.']];
                if (self::can_rollback_theme()) {
                    $out['result']['flags']['theme restore-backup'] = 'Premium workspace rollback only. Pass --expected-version from ai-puffer/theme-status.';
                }
                $topic = $plan['args']->topic;
                if (defined('WC_VERSION') && ($topic === '' || $topic === 'wc' || strpos($topic, 'wc ') === 0)) {
                    foreach (self::STORE as $resource => [$path, $fields]) {
                        $parent = strpos($path, '%d') !== false ? ' PARENT_ID' : '';
                        foreach (self::store_verbs($resource) as $verb) {
                            $suffix = in_array($verb, ['get', 'update'], true) ? ' ID' : '';
                            if ($verb === 'list') { $suffix = ' (filters depend on the installed route)'; }
                            if ($verb === 'create' || $verb === 'update') { $suffix .= ' Fields: ' . $fields; }
                            $out['result']['flags']['wc ' . $resource . ' ' . $verb] = trim($parent . $suffix) ?: 'No arguments';
                        }
                    }
                    $out['result']['store'] = ['filters' => self::STORE_FILTERS, 'usage' => 'Use --name=value syntax for changes, JSON for structured fields and true or false for switches. New products require --name and default to draft. Notes are private. Order status changes can trigger notifications. No payments or refunds.'];
                }
                if ($topic !== '') {
                    $help = &$out['result'];
                    foreach (['flags', 'additional_commands', 'conditional_read_commands'] as $group) {
                        $help[$group] = array_filter($help[$group], static function ($key) use ($topic) {
                            return $key === $topic || strpos($key, $topic . ' ') === 0;
                        }, ARRAY_FILTER_USE_KEY);
                    }
                    if (!$help['flags'] && !$help['additional_commands']) { throw new CliRefusal('command_not_supported', 'Unknown topic. Use wp help for the full list.'); }
                    if ($topic === 'db query') {
                        $help['functions'] = array_keys(self::SQL_FUNCTIONS);
                        $help['syntax'] = 'wp db query "SELECT ID FROM posts LIMIT 1"';
                        $help['values'] = "Use single quotes for text, doubling apostrophes as in 'Oak''s desk'. Leave numbers and NULL unquoted. Keep flags outside the statement.";
                    }
                    $help['help'] = 'Native entries show read-only, capability, minimum and maximum arguments, then accepted flags. Use --field or --fields on supported lists and record reads. Use --flag=value.';
                }
            } else {
                if ($plan['tool'] === 'cli_native') {
                    $out = self::native((array) $plan['args'], $preview);
                } else {
                    if ($plan['tool'] === 'get_content' && get_post_type($plan['args']->id) === 'attachment') { $plan['tool'] = 'get_media'; }
                    $operation = Registry::get($plan['tool']);
                    if ($preview && $plan['tool'] === 'create_draft' && !Operations::supports_post_type($plan['args']->post_type ?? 'post', true)) {
                        $out = Operations::unsupported_post_type($plan['args']->post_type);
                    } elseif ($preview && empty($operation['prepare'])) {
                        if ($plan['tool'] === 'create_draft' && isset($plan['args']->post_options)) {
                            self::post_fields($plan['args']->post_options, $plan['args']->post_type ?? 'post', null);
                        }
                        return ['state' => 'pending_approval', 'actions_used' => 0, 'preview' => ['kind' => 'ability', 'title' => 'WP-CLI command', 'name' => self::WRITE, 'description' => 'One supported website command', 'risk' => 'publish', 'input' => $input['command']]];
                    } else {
                        $callback = $operation[$preview ? 'prepare' : 'run'];
                        if ($plan['tool'] === 'upload_media') {
                            $out = Operations::import_cli_image($plan['args']);
                        } elseif ($plan['tool'] === 'create_draft') {
                            $out = Operations::create_draft($plan['args'], [], true);
                        } elseif (in_array($plan['tool'], ['search_content', 'search_media', 'get_content', 'update_content', 'publish_content'], true)) {
                            $out = call_user_func($callback, $plan['args'], true);
                        } else {
                            $out = call_user_func($callback, $plan['args']);
                        }
                    }
                }
            }
            if ($out['state'] !== 'succeeded') {
                if (($out['error']['code'] ?? '') === 'unsupported_post_type' && $plan['group'] === 'post') {
                    $args = $plan['args'];
                    $type = $args->post_type ?? get_post_type($args->id ?? $args->positionals[0] ?? 0);
                    $command = $args->key ?? ['get_content' => 'post get', 'search_content' => 'post list', 'create_draft' => 'post create'][$plan['tool']] ?? 'post update';
                    $out['operation_diagnostics'] = ['ability_name' => $read ? self::READ : self::WRITE, 'ability_phase' => 'callback',
                        'cli_context' => ['command' => $command, 'post_type_category' => Operations::post_type_category((string) $type)]];
                }
                return $out;
            }
            $data = $out['result'];
            if ($plan['tool'] === 'get_site_overview') {
                if (($plan['group'] === 'plugin' && !isset($data['plugins'])) || ($plan['group'] === 'theme' && !isset($data['active_theme']))) {
                    return Operations::error('permission_denied');
                }
                if ($plan['group'] === 'theme') {
                    $items = [];
                    foreach (wp_get_themes() as $slug => $theme) {
                        $items[] = ['name' => $slug, 'title' => $theme->get('Name'), 'version' => $theme->get('Version'), 'status' => $slug === get_stylesheet() ? 'active' : 'inactive'];
                    }
                    $data = ['items' => $items, 'limit' => 100];
                } else { $data = $plan['group'] === 'core' ? ['version' => $data['wordpress_version']] : ['items' => $data['plugins']]; }
                if ($plan['extra']) {
                    global $wp_db_version, $tinymce_version, $wp_local_package;
                    $data += ['database_version' => $wp_db_version, 'tinymce_version' => $tinymce_version, 'package_language' => $wp_local_package ?? 'en_US'];
                }
            } elseif (isset($data['data_json'])) {
                $decoded = json_decode($data['data_json'], true);
                unset($data['data_json']); $data['data'] = $decoded;
            }
            if (in_array($plan['group'], ['plugin', 'theme'], true) && $plan['tool'] === 'get_site_overview') {
                $plugins = $plan['group'] === 'plugin';
                $updates = get_site_transient($plugins ? 'update_plugins' : 'update_themes');
                $items = [];
                $recent = $plan['recent'] ? (array) get_option('recently_activated', []) : [];
                foreach ($data['items'] as $item) {
                    if ($plan['recent'] && (!isset($recent[$item['file']]) || $item['active'] || $item['network_active'])) { continue; }
                    if ($plugins) {
                        $item['title'] = $item['name'];
                        $item['slug'] = strpos($item['file'], '/') === false ? basename($item['file'], '.php') : dirname($item['file']);
                        if ($plan['fields']) { $item['name'] = $item['slug']; }
                        $item['status'] = $item['type'] === 'must_use' ? 'must-use' : ($item['network_active'] ? 'active-network' : ($item['active'] ? 'active' : 'inactive'));
                    }
                    $key = $plugins ? $item['file'] : $item['name'];
                    $update = (array) ($updates->response[$key] ?? []);
                    $item['update'] = $update ? 'available' : (isset($updates->last_checked) ? 'none' : 'unknown');
                    $item['update_version'] = (string) ($update['new_version'] ?? '');
                    if (array_diff_assoc($plan['filters'], $item)) { continue; }
                    $items[] = $item;
                    if (!$plugins && count($items) === 100) { break; }
                }
                $data['items'] = $items;
            }
            if ($plan['fields']) {
                $aliases = self::FIELD_ALIASES[$plan['field_group']] ?? [];
                $project = static function ($row) use ($plan, $aliases) {
                    $selected = [];
                    foreach ($plan['fields'] as $field) {
                        $key = $aliases[$field] ?? $field;
                        if (!is_array($row) || !array_key_exists($key, $row)) {
                            throw new CliRefusal('unsupported_flag', 'Choose a field returned by the same read without --field or --fields.');
                        }
                        $selected[$field] = $row[$key];
                    }
                    return $plan['single'] ? reset($selected) : $selected;
                };
                if ($plan['single_record']) {
                    $row = $data['items'][0] ?? $data['data'] ?? $data;
                    $selected = $project($row);
                    $data = $plan['single'] ? ['value' => $selected] : $selected;
                    if (isset($row['next_offset']) && array_intersect($plan['fields'], ['post_content', 'content'])) {
                        $data['next_offset'] = $row['next_offset'];
                    }
                } else {
                    $list = isset($data['items']) ? 'items' : 'data';
                    if (!isset($data[$list]) || !is_array($data[$list])) { throw new CliRefusal('unsupported_flag', 'This list does not support field selection.'); }
                    if (($plan['args']->key ?? '') === 'media image-size') {
                        $sizes = [];
                        foreach ($data[$list] as $name => $size) { $sizes[] = ['name' => $name] + $size; }
                        $data[$list] = $sizes;
                    }
                    $data[$list] = array_map($project, $data[$list]);
                }
            }
            if ($plan['format'] !== 'json') {
                $items = $data['items'] ?? $data['data'] ?? [];
                if (!is_array($items) || ($items && array_keys($items) !== range(0, count($items) - 1))) { throw new CliRefusal('unsupported_format', 'This list does not support ids/count.'); }
                $data = ['value' => $plan['format'] === 'count' ? count($items) : array_map(static function ($item) { return $item['id'] ?? $item['file'] ?? $item['name'] ?? ''; }, $items), 'page_only' => true]
                    + array_intersect_key($data, array_flip(['has_more', 'page', 'total', 'total_pages']));
            }
            if ($plan['porcelain']) { $data = ['id' => $data['id'] ?? $data['data']['id'] ?? null]; }
            $json = wp_json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($json) || strlen($json) > 250000) { return Operations::$mutation_started ? self::native_unknown() : Operations::error('result_too_large', 'Narrow the list or read a specific field.'); }
            return ['state' => 'succeeded', 'actions_used' => $out['actions_used'], 'result' => ['data_json' => $json]];
        } catch (\InvalidArgumentException $error) {
            $out = self::refusal('unsupported_command', $error instanceof CliRefusal ? $error->reason : 'invalid_command_arguments', $error->getMessage());
            if ($error instanceof CliRefusal && $error->sql_function !== null) {
                $out['operation_diagnostics']['cli_context'] = ['command' => 'db query', 'statement' => 'SELECT', 'sql_function' => $error->sql_function];
            }
            if (Operations::$mutation_started) { $out['state'] = 'unknown'; }
            return $out;
        } catch (\Throwable $error) {
            return Operations::$mutation_started ? self::native_unknown() : Operations::error('command_unavailable', 'WordPress could not confirm this command. No successful action was recorded.');
        }
    }

    /** Only validated CLI fields reach the same post save as the ordinary content. */
    public static function post_fields(array $options, string $type, ?\WP_Post $post): array
    {
        $fields = [];
        foreach ($options as $name => $value) {
            if ($name === 'comment_status' || $name === 'ping_status') {
                if (!in_array($value, ['open', 'closed'], true)) {
                    throw new CliRefusal('invalid_command_arguments', 'Use open or closed for comments and pingbacks.');
                }
                if ($name === 'ping_status' && !post_type_supports($type, 'trackbacks')) {
                    throw new CliRefusal('unsupported_flag', 'This post type does not support pingbacks.');
                }
                $fields[$name] = $value;
            } elseif ($name === 'post_date' || $name === 'post_date_gmt') {
                if ($post && in_array($post->post_status, ['future', 'private'], true)) { throw new CliRefusal('invalid_input', 'Use the editor for scheduled or private post dates.'); }
                $zone = $name === 'post_date_gmt' ? new \DateTimeZone('UTC') : wp_timezone();
                $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, $zone);
                if (!$date || $date->format('Y-m-d H:i:s') !== $value || (int) $date->format('Y') < 1000) {
                    throw new CliRefusal('invalid_command_arguments', 'Use a valid site-local date YYYY-MM-DD HH:MM:SS.');
                }
                if ($post && $post->post_status === 'publish' && $date->getTimestamp() > time()) { throw new CliRefusal('invalid_input', 'Use publish-at to schedule a future post.'); }
                $fields['post_date'] = $date->setTimezone(wp_timezone())->format('Y-m-d H:i:s');
                if ($post && $post->post_status === 'publish') { $fields['post_date_gmt'] = gmdate('Y-m-d H:i:s', $date->getTimestamp()); }
                elseif ($post) { $fields['edit_date'] = true; }
            } elseif ($name === 'menu_order' || $name === 'post_parent') {
                $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $name === 'menu_order' ? -2147483648 : 0, 'max_range' => $name === 'menu_order' ? 2147483647 : PHP_INT_MAX]]);
                if ($number === false) { throw new CliRefusal('invalid_numeric_argument', 'Use a valid integer.'); }
                if ($name === 'post_parent' && $number) {
                    $parent = get_post($number);
                    if (!$parent || $parent->post_type !== $type || in_array($parent->post_status, ['trash', 'auto-draft'], true)
                        || !current_user_can('edit_post', $number) || ($post && ($post->ID === $number || in_array($post->ID, get_post_ancestors($parent), true)))) {
                        throw new CliRefusal('invalid_command_arguments', 'Choose an editable parent of the same type outside this subtree.');
                    }
                }
                $fields[$name] = $number;
            } elseif ($name === 'meta_input') {
                $meta = json_decode($value, false, 3);
                if (!is_object($meta) || !(array) $meta || count((array) $meta) > 20) {
                    throw new CliRefusal('invalid_command_arguments', 'Use a JSON object with 1 to 20 public fields.');
                }
                foreach ($meta as $key => $entry) {
                    if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{0,190}$/D', $key) || Guard::private_key($key) || is_protected_meta($key, 'post')
                        || ($post ? !self::allows_meta($post, $key) : self::has_meta_policy($type, $key))) {
                        throw new CliRefusal('protected_metadata_key', 'Use the authorized metadata operation for this field.');
                    }
                    if (!is_scalar($entry) || (is_string($entry) && (is_serialized($entry) || sanitize_textarea_field($entry) !== $entry))) {
                        throw new CliRefusal('invalid_command_arguments', 'Use plain text, numbers or booleans for metadata.');
                    }
                    $fields[$name][$key] = (string) $entry;
                }
            } else { throw new CliRefusal('invalid_command_arguments', 'Check wp help for accepted post options.'); }
        }
        return $fields;
    }

    public static function public_filter_allowed(string $type, string $key): bool
    {
        return current_user_can('manage_options') && !is_protected_meta($key, 'post')
            && !self::has_meta_policy($type, $key) && !Guard::private_key($key);
    }

    private static function has_meta_policy(string $type, string $key): bool
    {
        return has_filter("auth_post_meta_{$key}_for_{$type}") || has_filter("auth_post_meta_{$key}")
            || registered_meta_key_exists('post', $key, $type) || registered_meta_key_exists('post', $key);
    }

    /** Raw fields require object edit access. Respect field owners even for unregistered keys with auth filters. */
    private static function allows_meta(\WP_Post $post, string $key, string $capability = 'edit_post_meta'): bool
    {
        if (!$key || strlen($key) > 200 || Guard::private_key($key)) { return false; }
        if (self::has_meta_policy($post->post_type, $key)) {
            return current_user_can($capability, $post->ID, $key);
        }
        return current_user_can('edit_post', $post->ID);
    }

    private static function comment_fields(array &$fields): void
    {
        if (($fields['comment_type'] ?? 'comment') !== 'comment') { throw new CliRefusal('invalid_input', 'Only ordinary comments are supported.'); }
        if (isset($fields['comment_author_url'])) {
            $url = $fields['comment_author_url'];
            if (!preg_match('~^https?://~i', $url) || !filter_var($url, FILTER_VALIDATE_URL) || wp_parse_url($url, PHP_URL_USER) !== null) {
                throw new CliRefusal('invalid_input', 'Use an HTTP or HTTPS author URL without credentials.');
            }
            $fields['comment_author_url'] = esc_url_raw($url);
        }
        if (isset($fields['comment_date']) || isset($fields['comment_date_gmt'])) {
            $gmt = isset($fields['comment_date_gmt']);
            $value = $fields['comment_date_gmt'] ?? $fields['comment_date'];
            $utc = new \DateTimeZone('UTC');
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, $gmt ? $utc : wp_timezone());
            if (!$date || $date->format('Y-m-d H:i:s') !== $value || $date->getTimestamp() > time()
                || ($gmt && isset($fields['comment_date']) && $fields['comment_date'] !== $date->setTimezone(wp_timezone())->format('Y-m-d H:i:s'))) {
                throw new CliRefusal('invalid_input', 'Use a valid past comment date. Local and UTC times must agree.');
            }
            $fields['comment_date'] = $date->setTimezone(wp_timezone())->format('Y-m-d H:i:s');
            $fields['comment_date_gmt'] = $date->setTimezone($utc)->format('Y-m-d H:i:s');
        }
        if (isset($fields['comment_meta'])) {
            $meta = json_decode($fields['comment_meta']);
            if (!is_object($meta) || count((array) $meta) > 10) { throw new CliRefusal('invalid_input', 'Use a JSON object with up to ten public fields.'); }
            foreach ($meta as $key => $value) {
                if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{0,63}$/D', $key) || Guard::private_key($key) || is_protected_meta($key, 'comment')
                    || registered_meta_key_exists('comment', $key) || registered_meta_key_exists('comment', $key, 'comment')
                    || has_filter("auth_comment_meta_{$key}") || has_filter("auth_comment_meta_{$key}_for_comment")
                    || !is_scalar($value) || strlen((string) $value) > 500 || !current_user_can('manage_options')) {
                    throw new CliRefusal('invalid_input', 'Only administrators can import unreserved public scalar comment fields.');
                }
            }
            $fields['comment_meta'] = array_map('sanitize_text_field', (array) $meta);
        }
    }

    private static function native(array $args, bool $preview): array
    {
        $key = $args['key']; $p = $args['positionals']; $f = $args['flags'];
        if (!current_user_can($args['cap'])) { return Operations::error('permission_denied'); }
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal validation messages stay JSON text and are escaped by UI renderers.
        $id = static function ($value): int {
            if (!is_string($value) || !preg_match('/^[1-9][0-9]*$/D', $value) || (string) (int) $value !== $value) { throw new CliRefusal('invalid_numeric_argument', 'Use one valid numeric ID.'); }
            return (int) $value;
        };
        $effect = static function (callable $work) { Operations::$mutation_started = true; return $work(); };
        $ok = static function ($data): array {
            if (is_wp_error($data) || $data === false || $data === null) {
                return ['state' => Operations::$mutation_started ? 'unknown' : 'failed', 'actions_used' => 0,
                    'error' => ['code' => Operations::$mutation_started ? 'outcome_unknown' : 'command_failed', 'message' => is_wp_error($data) ? $data->get_error_message() : 'WordPress did not confirm this command.']];
            }
            return ['state' => 'succeeded', 'actions_used' => 1, 'result' => Guard::public_data(is_array($data) ? $data : ['value' => $data])];
        };
        $approval = static function () use ($key, $p, $f): array {
            return ['state' => 'pending_approval', 'actions_used' => 0, 'preview' => ['kind' => 'ability', 'title' => 'WP-CLI: ' . $key,
                'name' => 'ai-puffer/wp-cli-write', 'description' => 'Run the displayed WordPress command as the connected user.', 'risk' => 'publish',
                'input' => wp_json_encode(['command' => $key, 'arguments' => $p, 'flags' => $f])]];
        };
        if (in_array(explode(' ', $key)[0], ['cache', 'litespeed-purge', 'elementor', 'rocket', 'sg', 'super-cache', 'w3-total-cache', 'breeze', 'rewrite', 'cron'], true)) { return self::maintenance($args, $preview); }
        if (strpos($key, 'user ') === 0 || strpos($key, 'role ') === 0 || strpos($key, 'cap ') === 0) { return self::users($args, $preview); }
        if (strpos($key, 'option ') === 0 || strpos($key, 'transient ') === 0 || strpos($key, 'theme mod ') === 0) { return self::settings($args, $preview); }
        if (strpos($key, 'db ') === 0 || $key === 'config get' || $key === 'search-replace') { return self::database($args, $preview); }
        if (in_array($key, ['plugin search', 'plugin install', 'plugin activate', 'plugin deactivate', 'plugin update', 'plugin uninstall', 'plugin verify-checksums', 'plugin auto-updates status', 'plugin auto-updates enable', 'plugin auto-updates disable', 'theme install', 'theme activate', 'theme update', 'theme delete', 'core check-update', 'core update', 'core update-db', 'core verify-checksums', 'maintenance-mode status'], true)) { return self::administration($args, $preview); }
        if (in_array($key, ['cli version', 'cli info'], true)) { return $ok(['emulator' => 'AI Puffer', 'version' => WPAICG_VERSION, 'shell' => false, 'wp_cli_binary' => false, 'commands' => array_keys(self::NATIVE)]); }
        if (strpos($key, 'plugin ') === 0) {
            if (!function_exists('get_plugins')) { require_once ABSPATH . 'wp-admin/includes/plugin.php'; }
            $items = [];
            foreach (get_plugins() as $file => $plugin) {
                $slug = strpos($file, '/') !== false ? dirname($file) : basename($file, '.php');
                if (isset($p[0]) && $p[0] !== $slug && $p[0] !== $file) { continue; }
                $items[] = ['name' => $slug, 'file' => $file, 'title' => $plugin['Name'], 'version' => $plugin['Version'], 'status' => is_plugin_active($file) ? 'active' : 'inactive'];
            }
            return $items || $key === 'plugin status' ? $ok(['items' => $items, 'installed' => (bool) $items]) : Operations::error('plugin_not_found', 'The named plugin is not installed. Use wp plugin search before installing it.');
        }
        if (strpos($key, 'theme ') === 0) {
            $items = [];
            foreach (wp_get_themes() as $slug => $theme) {
                if (isset($p[0]) && $p[0] !== $slug) { continue; }
                $items[] = ['name' => $slug, 'title' => $theme->get('Name'), 'version' => $theme->get('Version'), 'status' => $slug === get_stylesheet() ? 'active' : 'inactive'];
            }
            return $items || $key === 'theme status' ? $ok(['items' => $items, 'installed' => (bool) $items]) : Operations::error('theme_not_found', 'The named theme is not installed.');
        }
        if (in_array($key, ['post-type list', 'post type list', 'taxonomy list'], true)) {
            $items = [];
            $objects = $key === 'taxonomy list' ? get_taxonomies([], 'objects') : get_post_types([], 'objects');
            foreach ($objects as $name => $object) {
                if (isset($f['object_type']) && !in_array($f['object_type'], (array) ($object->object_type ?? []), true)) { continue; }
                $item = ['name' => $name, 'label' => $object->label, 'public' => (bool) $object->public, 'show_in_rest' => (bool) $object->show_in_rest];
                if ($key === 'taxonomy list') {
                    $item['cli_terms'] = self::term_route($name) !== null;
                } else {
                    $routes = $object->show_in_rest ? Engines::post_type_routes($name) : [];
                    $item += ['cli_content' => Operations::supports_post_type($name, true), 'rest_route' => count($routes) === 1 ? $routes[0] : null, 'rest_routes' => $routes];
                }
                $items[] = $item;
            }
            return $ok(['items' => $items]);
        }
        if ($key === 'media image-size') { return $ok(['items' => wp_get_registered_image_subsizes()]); }
        if (strpos($key, 'menu ') === 0 || $key === 'sidebar list' || $key === 'widget list') {
            return self::navigation($args, $preview);
        }
        if (strpos($key, 'term meta ') === 0) {
            $term_id = $id($p[0]);
            $term = get_term($term_id);
            if (!$term || is_wp_error($term) || !current_user_can('edit_term', $term_id)) { return Operations::error('permission_denied'); }
            $verb = substr($key, 10);
            $cap = $verb === 'add' ? 'add_term_meta' : ($verb === 'delete' ? 'delete_term_meta' : 'edit_term_meta');
            $allowed = static function ($field) use ($term_id, $cap) {
                return is_string($field) && $field !== '' && strlen($field) <= 200 && $field[0] !== '_' && !Guard::private_key($field)
                    && !is_protected_meta($field, 'term') && current_user_can($cap, $term_id, $field);
            };
            if ($verb === 'list') {
                $items = [];
                $keys = isset($f['keys']) ? explode(',', $f['keys']) : array_keys(get_term_meta($term_id));
                foreach ($keys as $field) {
                    if ($allowed($field) && metadata_exists('term', $term_id, $field)) {
                        // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- These labels describe the response for a single term.
                        $items[] = ['meta_key' => $field, 'meta_value' => get_term_meta($term_id, $field, false)];
                    }
                }
                return $ok(['items' => $items]);
            }
            $field = $p[1];
            if (wp_slash($field) !== $field || !$allowed($field)) { return Operations::error('permission_denied'); }
            if ($verb === 'get') { return $ok(['id' => $term_id, 'key' => $field, 'value' => get_term_meta($term_id, $field, true)]); }
            if ($preview) { return $approval(); }
            $saved = $effect(static function () use ($verb, $term_id, $field, $p) {
                if ($verb === 'delete') { return delete_term_meta($term_id, $field); }
                if ($verb === 'add') { return add_term_meta($term_id, wp_slash($field), wp_slash($p[2])); }
                return update_term_meta($term_id, wp_slash($field), wp_slash($p[2]));
            });
            if (is_wp_error($saved) || ($verb === 'add' && !$saved)) { return $ok(false); }
            $verified = $verb === 'delete' ? !metadata_exists('term', $term_id, $field) : in_array($p[2], get_term_meta($term_id, $field, false), true);
            return $ok($verified ? ['id' => $term_id, 'key' => $field, 'deleted' => $verb === 'delete'] : false);
        }
        if (strpos($key, 'post ') === 0) {
            $post_id = $id($p[0]); $post = get_post($post_id);
            if (!$post || !current_user_can('edit_post', $post_id)
                || (in_array($key, ['post meta get', 'post meta list'], true) && !Operations::can_read_post($post))) {
                return Operations::error('permission_denied');
            }
            if ($key === 'post delete') {
                if (!current_user_can('delete_post', $post_id)) { return Operations::error('permission_denied'); }
                if (!Operations::supports_post_type($post->post_type, true)) { return Operations::unsupported_post_type($post->post_type); }
                if ($post->post_status === 'trash' && empty($f['force'])) { return Operations::error('already_trashed'); }
                if ($preview) { return $approval(); }
                $defer = !empty($f['defer-term-counting']) && !wp_defer_term_counting();
                if ($defer) { wp_defer_term_counting(true); }
                try {
                    $deleted = $effect(static function () use ($post_id, $f) { return !empty($f['force']) ? wp_delete_post($post_id, true) : wp_trash_post($post_id); });
                } finally {
                    if ($defer) { wp_defer_term_counting(false); }
                }
                return $deleted ? $ok(['id' => $post_id, 'deleted' => !empty($f['force']), 'status' => get_post_status($post_id) ?: 'deleted']) : $ok(false);
            }
            if (strpos($key, 'post meta ') === 0) {
                $meta = $p[1] ?? ''; $verb = substr($key, 10);
                if ($meta !== '' && Guard::private_key($meta)) { return Operations::error('private_metadata'); }
                if ($verb === 'list') {
                    $items = []; $keys = isset($f['keys']) ? explode(',', $f['keys']) : array_keys(get_post_meta($post_id));
                    foreach ($keys as $name) {
                        if (self::allows_meta($post, $name)) {
                            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- These labels describe the response for a single post.
                            $items[] = ['post_id' => $post_id, 'meta_key' => $name, 'meta_value' => get_post_meta($post_id, $name, false)];
                        }
                    }
                    return $ok(['items' => $items]);
                }
                if ($meta === '' || strlen($meta) > 200) { throw new CliRefusal('invalid_metadata_key', 'Invalid metadata key.'); }
                $capability = $verb === 'delete' ? 'delete_post_meta' : ($verb === 'add' ? 'add_post_meta' : 'edit_post_meta');
                if (!self::allows_meta($post, $meta, $capability)) { return Operations::error('permission_denied'); }
                if ($verb === 'get') { return $ok(['id' => $post_id, 'key' => $meta, 'value' => get_post_meta($post_id, $meta, true)]); }
                if ($meta[0] === '_' && empty($f['force'])) { throw new CliRefusal('protected_metadata_key', 'This field belongs to a plugin or WordPress. Use its native operation. Never add --force automatically. Direct updates require explicit authorization for this field and value.'); }
                if ($verb === 'delete' && (!metadata_exists('post', $post_id, $meta) || (count($p) === 3 && !in_array($p[2], get_post_meta($post_id, $meta, false), true)))) { return Operations::error('metadata_not_found'); }
                if ($preview) { return $approval(); }
                $value = $p[2] ?? '';
                if ($verb === 'add') { return $ok($effect(static function () use ($post_id, $meta, $value) { return add_post_meta($post_id, $meta, wp_slash($value)); })); }
                if ($verb === 'delete') {
                    $effect(static function () use ($post_id, $meta, $p) { return count($p) === 3 ? delete_post_meta($post_id, $meta, $p[2]) : delete_post_meta($post_id, $meta); });
                    return $ok(['id' => $post_id, 'key' => $meta, 'remaining' => get_post_meta($post_id, $meta, false)]);
                }
                $effect(static function () use ($post_id, $meta, $value) { return update_post_meta($post_id, $meta, wp_slash($value)); });
                return get_post_meta($post_id, $meta, true) === $value
                    ? $ok(['id' => $post_id, 'key' => $meta, 'value' => $value])
                    : Journal::uncertain('save_value_mismatch');
            }
            $taxonomy = get_taxonomy($p[1]);
            if (!$taxonomy || !is_object_in_taxonomy($post->post_type, $p[1]) || !current_user_can($taxonomy->cap->assign_terms)) { return Operations::error('permission_denied'); }
            if ($key === 'post term list') {
                if (!Operations::can_read_post($post)) { return Operations::error('permission_denied'); }
                $terms = wp_get_object_terms($post_id, $p[1]);
                if (is_wp_error($terms)) { return $ok(false); }
                $items = [];
                foreach ($terms as $term) { $items[] = ['term_id' => $term->term_id, 'name' => $term->name, 'slug' => $term->slug, 'taxonomy' => $term->taxonomy]; }
                return $ok(['items' => $items]);
            }
            $by = $f['by'] ?? 'slug'; if (!in_array($by, ['slug', 'id', 'name'], true)) { throw new CliRefusal('invalid_term_lookup', 'by must be slug, id or name.'); }
            $ids = [];
            foreach (array_slice($p, 2) as $value) {
                $term = get_term_by($by, $by === 'id' ? $id($value) : $value, $p[1]);
                if (!$term || is_wp_error($term)) { throw new CliRefusal('term_missing', 'The requested term does not exist. Create it first.'); } $ids[] = (int) $term->term_id;
            }
            if ($preview) { return $approval(); }
            $result = $effect(static function () use ($key, $post_id, $p, $ids) {
                return $key === 'post term remove' ? wp_remove_object_terms($post_id, $ids, $p[1]) : wp_set_object_terms($post_id, $ids, $p[1], $key === 'post term add');
            });
            return is_wp_error($result) ? $ok($result) : $ok(['id' => $post_id, 'taxonomy' => $p[1], 'term_ids' => wp_get_object_terms($post_id, $p[1], ['fields' => 'ids'])]);
        }
        if (strpos($key, 'comment ') === 0) {
            if ($key === 'comment list' || $key === 'comment count') {
                foreach (['number', 'offset', 'post_id'] as $field) { if (isset($f[$field]) && !preg_match('/^\d+$/D', $f[$field])) { throw new CliRefusal('invalid_numeric_argument', 'Invalid numeric comment filter.'); } }
                if ($key === 'comment count') { return $ok((array) wp_count_comments((int) ($f['post_id'] ?? 0))); }
                $f['number'] = min(100, max(1, (int) ($f['number'] ?? 20))); $items = [];
                foreach (get_comments($f) as $comment) { $items[] = ['id' => (int) $comment->comment_ID, 'post_id' => (int) $comment->comment_post_ID, 'author' => $comment->comment_author, 'content' => $comment->comment_content, 'status' => wp_get_comment_status($comment)]; }
                return $ok(['items' => $items]);
            }
            if ($key === 'comment create') {
                $post_id = $id($f['comment_post_ID'] ?? '');
                if (!get_post($post_id) || !current_user_can('edit_post', $post_id) || empty($f['comment_content'])) { return Operations::error('permission_denied'); }
                if (isset($f['comment_approved']) && !in_array($f['comment_approved'], ['0', '1'], true)) { throw new CliRefusal('invalid_comment_status', 'comment_approved must be 0 or 1.'); }
                $parent = isset($f['comment_parent']) ? get_comment($id($f['comment_parent'])) : null;
                if (isset($f['comment_parent']) && (!$parent || (int) $parent->comment_post_ID !== $post_id)) { throw new CliRefusal('invalid_parent_comment', 'Parent comment must exist on this post.'); }
                if (isset($f['comment_author_email']) && !is_email($f['comment_author_email'])) { throw new CliRefusal('invalid_comment_email', 'Use a valid comment author email.'); }
                self::comment_fields($f);
                if ($preview) { return $approval(); }
                $f['user_id'] = get_current_user_id(); $f['comment_content'] = wp_kses_post($f['comment_content']);
                $created = $effect(static function () use ($f) { return wp_insert_comment(wp_slash($f)); });
                if ($created) {
                    foreach ($f['comment_meta'] ?? [] as $key_name => $value) {
                        if (get_comment_meta($created, $key_name, true) !== $value) { return self::native_unknown(); }
                    }
                }
                return $created ? $ok(['id' => (int) $created, 'status' => wp_get_comment_status($created)]) : $ok(false);
            }
            $comment_id = $id($p[0]); $comment = get_comment($comment_id);
            if (!$comment || !current_user_can('edit_comment', $comment_id)) { return Operations::error('permission_denied'); }
            if ($preview) { return $approval(); }
            $verb = substr($key, 8);
            $result = $effect(static function () use ($verb, $comment_id, $f) {
                switch ($verb) {
                    case 'approve': return wp_set_comment_status($comment_id, 'approve', true);
                    case 'unapprove': return wp_set_comment_status($comment_id, 'hold', true);
                    case 'spam': return wp_spam_comment($comment_id);
                    case 'unspam': return wp_unspam_comment($comment_id);
                    case 'trash': return wp_trash_comment($comment_id);
                    case 'untrash': return wp_untrash_comment($comment_id);
                    case 'delete': return wp_delete_comment($comment_id, !empty($f['force']));
                }
                return false;
            });
            return $result && !is_wp_error($result) ? $ok(['id' => $comment_id, 'status' => wp_get_comment_status($comment_id) ?: 'deleted']) : $ok($result);
        }
        return self::refusal('unsupported_command', 'command_not_supported');
    }

    /** Classic navigation menus. Block-theme wp_navigation documents are a different WordPress interface. */
    private static function navigation(array $args, bool $preview): array
    {
        $key = $args['key']; $p = $args['positionals']; $flags = $args['flags'];
        if (!current_user_can('edit_theme_options')) { return Operations::error('permission_denied'); }
        $ok = static function (array $data): array { return ['state' => 'succeeded', 'actions_used' => 1, 'result' => $data]; };
        $pending = ['state' => 'pending_approval', 'actions_used' => 0, 'preview' => ['kind' => 'ability', 'title' => 'WP-CLI: ' . $key,
            'name' => self::WRITE, 'description' => 'Change the selected WordPress navigation menu.', 'risk' => 'publish', 'input' => wp_json_encode(['arguments' => $p, 'flags' => $flags])]];
        if ($key === 'sidebar list' || $key === 'widget list') {
            global $wp_registered_sidebars, $wp_registered_widgets;
            if ($key === 'sidebar list') {
                return $ok(['items' => array_values(array_map(static function ($sidebar) { return array_intersect_key($sidebar, array_flip(['id', 'name', 'description'])); }, (array) $wp_registered_sidebars))]);
            }
            // phpcs:ignore Generic.PHP.ForbiddenFunctions.Found -- Read-only widget inspection needs the native runtime mapping, including core filters, without changing its option.
            $sidebars = wp_get_sidebars_widgets();
            if (!isset($wp_registered_sidebars[$p[0]]) && $p[0] !== 'wp_inactive_widgets') { return Operations::error('sidebar_not_found'); }
            $items = [];
            foreach ($sidebars[$p[0]] ?? [] as $position => $widget_id) { $items[] = ['id' => $widget_id, 'name' => $wp_registered_widgets[$widget_id]['name'] ?? $widget_id, 'position' => $position + 1, 'sidebar' => $p[0]]; }
            return $ok(['items' => $items]);
        }
        if ($key === 'menu list') {
            $items = [];
            foreach (wp_get_nav_menus(['number' => 100]) as $menu) { $items[] = ['id' => (int) $menu->term_id, 'name' => $menu->name, 'slug' => $menu->slug, 'count' => (int) $menu->count]; }
            return $ok(['items' => $items, 'limit' => 100]);
        }
        if ($key === 'menu location list') {
            $assigned = get_nav_menu_locations(); $items = [];
            foreach (get_registered_nav_menus() as $location => $description) { $items[] = ['name' => $location, 'description' => $description, 'menu_id' => (int) ($assigned[$location] ?? 0)]; }
            return $ok(['items' => $items]);
        }
        if ($key === 'menu create') {
            if (trim($p[0]) === '' || strlen($p[0]) > 200 || wp_get_nav_menu_object($p[0])) { return Operations::error('invalid_or_existing_menu'); }
            if ($preview) { return $pending; }
            Operations::$mutation_started = true;
            $created = wp_create_nav_menu(wp_strip_all_tags($p[0]));
            return is_wp_error($created) ? self::native_unknown() : $ok(['id' => (int) $created, 'name' => $p[0]]);
        }
        $item = null;
        if (in_array($key, ['menu item update', 'menu item delete'], true)) {
            if (!ctype_digit($p[0])) { return Operations::error('invalid_input'); }
            $post = get_post((int) $p[0]);
            if (!$post || $post->post_type !== 'nav_menu_item') { return Operations::error('menu_item_not_found'); }
            $ids = wp_get_object_terms($post->ID, 'nav_menu', ['fields' => 'ids']);
            if (is_wp_error($ids) || count($ids) !== 1) { return Operations::error('menu_item_not_found'); }
            $menu = wp_get_nav_menu_object((int) $ids[0]); $item = wp_setup_nav_menu_item($post);
        } else { $menu = wp_get_nav_menu_object($p[0]); }
        if (!$menu || is_wp_error($menu)) { return Operations::error('menu_not_found'); }
        if ($key === 'menu item list') {
            $items = [];
            foreach (wp_get_nav_menu_items($menu->term_id) ?: [] as $entry) {
                $items[] = ['id' => (int) $entry->ID, 'title' => $entry->title, 'url' => $entry->url, 'type' => $entry->type,
                    'object' => $entry->object, 'object_id' => (int) $entry->object_id, 'parent' => (int) $entry->menu_item_parent, 'position' => (int) $entry->menu_order,
                    'target' => $entry->target, 'classes' => $entry->classes, 'description' => $entry->description];
            }
            return $ok(['items' => $items]);
        }
        if ($key === 'menu location assign') {
            if (!array_key_exists($p[1], get_registered_nav_menus())) { return Operations::error('menu_location_not_registered'); }
            if ($preview) { return $pending; }
            $locations = get_nav_menu_locations(); $locations[$p[1]] = (int) $menu->term_id;
            Operations::$mutation_started = true; set_theme_mod('nav_menu_locations', $locations);
            return (int) (get_nav_menu_locations()[$p[1]] ?? 0) === (int) $menu->term_id ? $ok(['location' => $p[1], 'menu_id' => (int) $menu->term_id]) : self::native_unknown();
        }
        if ($key === 'menu item delete') {
            if ($preview) { return $pending; }
            Operations::$mutation_started = true; $removed = wp_delete_post($item->ID, true);
            return $removed && !get_post($item->ID) ? $ok(['id' => (int) $item->ID, 'deleted' => true]) : self::native_unknown();
        }
        if ($item && $item->type !== 'custom' && isset($flags['url'])) { return Operations::error('menu_url_is_derived', 'Post and term menu URLs follow their source. Change the source URL or use a custom menu link.'); }
        $data = $item ? ['menu-item-type' => $item->type, 'menu-item-object' => $item->object, 'menu-item-object-id' => $item->object_id,
            'menu-item-title' => $item->title, 'menu-item-url' => $item->url, 'menu-item-parent-id' => $item->menu_item_parent,
            'menu-item-position' => $item->menu_order, 'menu-item-attr-title' => $item->attr_title, 'menu-item-description' => $item->description,
            'menu-item-target' => $item->target, 'menu-item-classes' => implode(' ', $item->classes), 'menu-item-xfn' => $item->xfn]
            : ['menu-item-status' => 'publish'];
        if ($key === 'menu item add-custom') {
            $url = esc_url_raw($p[2]);
            if ($url === '') { return Operations::error('invalid_url'); }
            $data += ['menu-item-type' => 'custom', 'menu-item-title' => wp_strip_all_tags($p[1]), 'menu-item-url' => $url];
        } elseif ($key === 'menu item add-post') {
            $post = ctype_digit($p[1]) ? get_post((int) $p[1]) : null;
            if (!$post || !current_user_can('read_post', $post->ID) || $post->post_status === 'trash') { return Operations::error('permission_denied'); }
            $data += ['menu-item-type' => 'post_type', 'menu-item-object' => $post->post_type, 'menu-item-object-id' => $post->ID];
        } elseif ($key === 'menu item add-term') {
            $term = ctype_digit($p[2]) ? get_term((int) $p[2], $p[1]) : null;
            if (!$term || is_wp_error($term) || is_wp_error(get_term_link($term))) { return Operations::error('term_not_found'); }
            $data += ['menu-item-type' => 'taxonomy', 'menu-item-object' => $p[1], 'menu-item-object-id' => $term->term_id];
        }
        foreach ($flags as $field => $value) {
            if (in_array($field, ['position', 'parent-id'], true)) {
                if (!ctype_digit($value)) { return Operations::error('invalid_input'); }
                $value = (int) $value;
                if ($field === 'parent-id' && $value > 0) {
                    $parent_menus = wp_get_object_terms($value, 'nav_menu', ['fields' => 'ids']);
                    if (($item && $value === (int) $item->ID) || is_wp_error($parent_menus) || !in_array((int) $menu->term_id, $parent_menus, true)) { return Operations::error('invalid_menu_parent'); }
                    $seen = []; $ancestor = $value;
                    while ($ancestor) {
                        if (isset($seen[$ancestor]) || ($item && $ancestor === (int) $item->ID)) { return Operations::error('invalid_menu_parent'); }
                        $seen[$ancestor] = true; $ancestor = (int) get_post_meta($ancestor, '_menu_item_menu_item_parent', true);
                    }
                }
            } elseif ($field === 'url') { $value = esc_url_raw($value); if ($value === '') { return Operations::error('invalid_url'); } }
            elseif ($field === 'classes') { $value = implode(' ', array_map('sanitize_html_class', preg_split('/\s+/', trim($value)))); }
            elseif ($field === 'target' && !in_array($value, ['', '_blank', '_self'], true)) { return Operations::error('invalid_input'); }
            else { $value = sanitize_text_field($value); }
            $data['menu-item-' . $field] = $value;
        }
        if ($preview) { return $pending; }
        Operations::$mutation_started = true;
        $saved = wp_update_nav_menu_item((int) $menu->term_id, $item ? (int) $item->ID : 0, wp_slash($data));
        return is_wp_error($saved) || !$saved ? self::native_unknown() : $ok(['id' => (int) $saved, 'menu_id' => (int) $menu->term_id]);
    }

    private static function writable_option(string $name): bool
    {
        global $wpdb; if (!preg_match('/^[a-zA-Z0-9_.:-]{1,172}$/D', $name)) { return false; } $name = strtolower($name);
        return !Guard::private_key($name) && !in_array($name, ['active_plugins', 'active_sitewide_plugins', 'cron', 'rewrite_rules', 'stylesheet', 'template', 'users_can_register', 'default_role', 'auto_update_plugins', 'auto_update_themes', 'allowedthemes', 'uninstall_plugins', strtolower($wpdb->prefix . 'user_roles')], true)
            && strpos($name, 'theme_mods_') !== 0 && strpos($name, '_transient_') !== 0 && strpos($name, '_site_transient_') !== 0;
    }

    private static function table_restriction(string $name): ?string
    {
        global $wpdb;
        if (!preg_match('/^[a-zA-Z0-9_]{1,64}$/D', $name)) { return 'table_invalid_name'; }
        if (strpos($name, $wpdb->prefix) !== 0 || (is_multisite() && $wpdb->prefix === $wpdb->base_prefix && preg_match('/^[0-9]+_/', substr($name, strlen($wpdb->prefix))))) { return 'table_wrong_prefix'; }
        if (Guard::private_key($name) || preg_match('/(?:aipkit|aipuffer|wpaicg|freemius|sessions?|oauth|credentials?)/i', $name)) { return 'table_protected'; }
        return null;
    }

    private static function public_column(string $name, string $type): bool
    {
        return preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $name) && !Guard::private_key($name) && !preg_match('/binary|blob|geometry/i', $type);
    }

    private static function table_error(string $reason): array
    {
        $messages = [
            'table_invalid_name' => 'Use a valid table identifier from wp db tables.',
            'table_wrong_prefix' => 'Use the current site prefix from wp db prefix. Check wp db tables.',
            'table_protected' => 'This table is protected. Use an authorized application operation instead.',
            'table_not_base' => 'Views are excluded. Use a base table from wp db tables.',
            'table_no_public_columns' => 'This table has no inspectable columns.',
            'table_metadata_unavailable' => 'WordPress could not inspect the table schema.',
            'table_unavailable' => 'The requested table was not found for this site. Check wp db tables.',
        ];
        return self::refusal('table_not_exposed', $reason, $messages[$reason]);
    }

    /** The data-query facade never exposes credential columns or the MCP/Cloud control tables. */
    private static function database_tables(?string $custom = null, ?string &$reason = null): array
    {
        global $wpdb;
        $tables = [
            'posts' => ['table' => $wpdb->posts, 'id' => 'ID', 'columns' => ['ID', 'post_author', 'post_date', 'post_date_gmt', 'post_title', 'post_content', 'post_excerpt', 'post_status', 'post_name', 'post_type', 'post_parent', 'post_modified', 'guid'], 'search' => ['post_title', 'post_content', 'post_excerpt', 'guid']],
            'postmeta' => ['table' => $wpdb->postmeta, 'id' => 'meta_id', 'columns' => ['meta_id', 'post_id', 'meta_key', 'meta_value'], 'search' => ['meta_value']],
            'comments' => ['table' => $wpdb->comments, 'id' => 'comment_ID', 'columns' => ['comment_ID', 'comment_post_ID', 'comment_author', 'comment_author_email', 'comment_author_url', 'comment_date', 'comment_content', 'comment_approved', 'comment_parent', 'user_id'], 'search' => ['comment_author_url', 'comment_content']],
            'commentmeta' => ['table' => $wpdb->commentmeta, 'id' => 'meta_id', 'columns' => ['meta_id', 'comment_id', 'meta_key', 'meta_value'], 'search' => ['meta_value']],
            'options' => ['table' => $wpdb->options, 'id' => 'option_id', 'columns' => ['option_id', 'option_name', 'option_value', 'autoload'], 'search' => ['option_value']],
            'terms' => ['table' => $wpdb->terms, 'id' => 'term_id', 'columns' => ['term_id', 'name', 'slug', 'term_group'], 'search' => ['name', 'slug']],
            'term_taxonomy' => ['table' => $wpdb->term_taxonomy, 'id' => 'term_taxonomy_id', 'columns' => ['term_taxonomy_id', 'term_id', 'taxonomy', 'description', 'parent', 'count'], 'search' => ['description']],
            'users' => ['table' => $wpdb->users, 'id' => 'ID', 'columns' => ['ID', 'user_login', 'user_email', 'user_url', 'user_registered', 'display_name'], 'search' => []],
            'usermeta' => ['table' => $wpdb->usermeta, 'id' => 'umeta_id', 'columns' => ['umeta_id', 'user_id', 'meta_key', 'meta_value'], 'search' => []],
        ];
        if ($custom !== null && !isset($tables[$custom]) && !in_array($custom, array_column($tables, 'table'), true)) {
            $reason = self::table_restriction($custom);
            if ($reason !== null) { return $tables; }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Exact escaped table lookup; views cannot disguise another schema or protected source.
            $kind = $wpdb->get_row($wpdb->prepare('SHOW FULL TABLES LIKE %s', $wpdb->esc_like($custom)), ARRAY_N);
            if (!$kind || $kind[0] !== $custom) { $reason = $wpdb->last_error ? 'table_metadata_unavailable' : 'table_unavailable'; return $tables; }
            if (($kind[1] ?? '') !== 'BASE TABLE') { $reason = 'table_not_base'; return $tables; }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Validated current-site identifier; names/columns are inspected, never caller SQL.
            $columns = $wpdb->get_results('SHOW FULL COLUMNS FROM `' . $custom . '`', ARRAY_A);
            if ($wpdb->last_error || !$columns) { $reason = 'table_metadata_unavailable'; return $tables; }
            $public = []; $text = []; $types = []; $primary = [];
            foreach ($columns as $column) {
                if (!self::public_column($column['Field'], $column['Type'])) { continue; }
                $field = $column['Field']; $public[] = $field; $types[$field] = $column['Type'];
                if ($column['Key'] === 'PRI') { $primary[] = $field; }
                if (preg_match('/char|text|json/i', $column['Type'])) { $text[] = $field; }
            }
            if (!$public) { $reason = 'table_no_public_columns'; return $tables; }
            $tables[$custom] = ['table' => $custom, 'id' => count($primary) === 1 ? $primary[0] : '', 'columns' => $public, 'search' => $text, 'types' => $types, 'custom' => true];
        }
        return $tables;
    }

    /** Strict one-statement SQL tokenizer. Input SQL is parsed, never concatenated into a database command. */
    private static function sql_tokens(string $sql): array
    {
        $tokens = []; $length = strlen($sql);
        for ($i = 0; $i < $length;) {
            $char = $sql[$i];
            if (ctype_space($char)) { $i++; continue; }
            if ($char === "'") {
                $value = ''; $closed = false; $i++;
                while ($i < $length) { if ($sql[$i] === "'") { if (($sql[$i + 1] ?? '') === "'") { $value .= "'"; $i += 2; continue; } $i++; $closed = true; break; } $value .= $sql[$i++]; }
                if (!$closed) { throw new CliRefusal('unclosed_sql_quote', 'Close the SQL string; escape a quote as two single quotes.'); }
                $tokens[] = ['kind' => 'value', 'value' => $value]; continue;
            }
            if ($char === '`') {
                $end = strpos($sql, '`', $i + 1); if ($end === false) { throw new CliRefusal('unclosed_sql_quote', 'Unclosed SQL identifier.'); }
                $name = substr($sql, $i + 1, $end - $i - 1); if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $name)) { throw new CliRefusal('invalid_sql_identifier', 'Use a simple table or column name.'); }
                $tokens[] = ['kind' => 'word', 'value' => $name]; $i = $end + 1; continue;
            }
            if (preg_match('/\G-?[0-9]+(?:\.[0-9]+)?/', $sql, $match, 0, $i)) { $tokens[] = ['kind' => 'value', 'value' => strpos($match[0], '.') === false ? (int) $match[0] : (float) $match[0]]; $i += strlen($match[0]); continue; }
            if (preg_match('/\G[a-zA-Z_][a-zA-Z0-9_]*/', $sql, $match, 0, $i)) { $tokens[] = ['kind' => 'word', 'value' => $match[0]]; $i += strlen($match[0]); continue; }
            $two = substr($sql, $i, 2);
            if (in_array($two, ['>=', '<=', '!=', '<>'], true)) { $tokens[] = ['kind' => 'operator', 'value' => $two]; $i += 2; continue; }
            if (strpos('(),.*=<>;+-/', $char) !== false) { $tokens[] = ['kind' => 'operator', 'value' => $char]; $i++; continue; }
            throw new CliRefusal('unsupported_sql_syntax', 'Unsupported SQL syntax. Use one single-table statement, without comments, variables, joins or executable SQL functions.');
        }
        if (count($tokens) > 300) { throw new CliRefusal('sql_complexity_limit', 'Narrow this database statement.'); } return $tokens;
    }

    private static function sql_plan(string $sql): array
    {
        $tokens = self::sql_tokens($sql); $at = 0;
        $take = static function (string $word) use (&$at, $tokens): bool { $token = $tokens[$at] ?? null; if ($token && $token['kind'] !== 'value' && strcasecmp((string) $token['value'], $word) === 0) { $at++; return true; } return false; };
        $need = static function (string $word) use ($take): void { if (!$take($word)) { throw new CliRefusal('unsupported_sql_syntax', 'Unsupported SQL syntax. Use wp help for the supported single-table forms.'); } };
        $name = static function () use (&$at, $tokens): string { $token = $tokens[$at++] ?? null; if (!$token || $token['kind'] !== 'word') { throw new CliRefusal('invalid_sql_identifier', 'Expected a table or column name.'); } return $token['value']; };
        $value = static function () use (&$at, $tokens) {
            $token = $tokens[$at++] ?? null;
            if ($token && $token['kind'] === 'value') { return $token['value']; }
            if ($token && strtoupper((string) $token['value']) === 'NULL') { return null; }
            throw new CliRefusal('invalid_sql_literal', "A value is missing or unsupported. Use single quotes for text such as 'Pear', double any apostrophe inside it, and leave numbers and NULL unquoted. Expressions are not supported here.");
        };
        $out = ['type' => strtoupper($name()), 'fields' => [], 'values' => [], 'where' => [], 'group' => [], 'order' => null, 'limit' => 100, 'offset' => 0];
        if ($out['type'] === 'SELECT') {
            do {
                if (($tokens[$at]['kind'] ?? '') === 'word' && strcasecmp((string) $tokens[$at]['value'], 'COUNT') === 0 && ($tokens[$at + 1]['value'] ?? '') === '(' && $take('COUNT')) { $need('('); $need('*'); $need(')'); $field = ['column' => '*', 'count' => true, 'alias' => 'count']; }
                elseif ($take('*')) { $field = ['column' => '*', 'count' => false, 'alias' => '*']; }
                else { $column = $name(); $field = ['column' => $column, 'count' => false, 'alias' => $column]; }
                if ($take('AS') || (($tokens[$at]['kind'] ?? '') === 'word' && strcasecmp($tokens[$at]['value'], 'FROM') !== 0)) { $field['alias'] = $name(); }
                if (($field['column'] === '*' && !$field['count'] && $field['alias'] !== '*') || strpos(strtolower($field['alias']), '_mcp_') === 0 || strlen($field['alias']) > 64) { throw new CliRefusal('invalid_sql_alias', 'Reserved SQL result alias.'); }
                $out['fields'][] = $field;
            } while ($take(',')); $need('FROM'); $out['table'] = $name();
        } elseif ($out['type'] === 'UPDATE') {
            $out['table'] = $name(); $need('SET');
            do { $column = $name(); $need('='); if (array_key_exists($column, $out['values'])) { throw new CliRefusal('invalid_sql_columns', 'Specify a column once.'); } $out['values'][$column] = $value(); } while ($take(','));
        } elseif ($out['type'] === 'DELETE') { $need('FROM'); $out['table'] = $name(); }
        elseif ($out['type'] === 'INSERT') {
            $need('INTO'); $out['table'] = $name(); $need('('); $columns = []; do { $columns[] = $name(); } while ($take(',')); $need(')'); $need('VALUES'); $need('('); $values = []; do { $values[] = $value(); } while ($take(',')); $need(')');
            if (count($columns) !== count($values) || count(array_unique($columns)) !== count($columns)) { throw new CliRefusal('invalid_sql_columns', 'SQL columns and values must match once.'); } $out['values'] = array_combine($columns, $values);
        } else { throw new CliRefusal('unsupported_sql_statement', 'Use SELECT, or a typed single-record INSERT/UPDATE/DELETE. Use wp db tables for table names.'); }
        if ($take('WHERE')) {
            do { $column = $name(); $token = $tokens[$at++] ?? null; $op = strtoupper((string) ($token['value'] ?? '')); if (!in_array($op, ['=', '!=', '<>', '<', '>', '<=', '>=', 'LIKE', 'IS'], true)) { throw new CliRefusal('invalid_sql_comparison', 'Use supported comparisons joined by AND.'); } $literal = $value(); if (($literal === null) !== ($op === 'IS')) { throw new CliRefusal('invalid_sql_comparison', 'Use IS NULL for a null comparison.'); } $out['where'][] = ['column' => $column, 'operator' => $op, 'value' => $literal]; } while ($take('AND'));
        }
        if ($out['type'] === 'SELECT') {
            if ($take('GROUP')) { $need('BY'); do { $out['group'][] = $name(); } while ($take(',')); }
            if ($take('ORDER')) { $need('BY'); $out['order'] = ['column' => $name(), 'descending' => $take('DESC')]; if (!$out['order']['descending']) { $take('ASC'); } }
            if ($take('LIMIT')) {
                $out['limit'] = $value();
                if ($take('OFFSET')) { $out['offset'] = $value(); }
                elseif ($take(',')) { $out['offset'] = $out['limit']; $out['limit'] = $value(); }
            }
            self::validate_page($out['limit'], $out['offset']);
        }
        $take(';'); if ($at !== count($tokens)) { throw new CliRefusal('unsupported_sql_statement', 'Only one supported single-table SQL statement is allowed.'); } return $out;
    }

    private static function validate_page($limit, $offset): void
    {
        if (!is_int($limit) || $limit < 1 || $limit > 1000 || !is_int($offset) || $offset < 0 || $offset > 1000000) {
            throw new CliRefusal('invalid_sql_page', 'Use a LIMIT from 1 to 1000 and an OFFSET from 0 to 1000000.');
        }
    }

    /** Size is an estimate for the connected site. Never include sibling sites or unprefixed tables. */
    private static function database_size(array $flags): array
    {
        global $wpdb;
        $core = array_flip($wpdb->tables(is_multisite() ? 'blog' : 'all'));
        $wide = isset($flags['all-tables-with-prefix']) || isset($flags['all-tables']);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live storage statistics for the connected prefix.
        $tables = $wpdb->get_results($wpdb->prepare('SHOW TABLE STATUS LIKE %s', $wpdb->esc_like($wpdb->prefix) . '%'), ARRAY_A);
        if ($wpdb->last_error || !$wpdb->prefix || !is_array($tables)) { return Operations::error('database_unavailable'); }
        $total = 0; $items = [];
        foreach ($tables as $table) {
            $name = $table['Name'];
            if (!$table['Engine'] || strpos($name, $wpdb->prefix) !== 0 || !preg_match('/^[a-zA-Z0-9_]+$/D', $name)) { continue; }
            if (!isset($core[$name]) && (!$wide || is_multisite() || preg_match('/^[0-9]+_/', substr($name, strlen($wpdb->prefix))))) { continue; }
            $bytes = (int) $table['Data_length'] + (int) $table['Index_length'];
            $total += $bytes;
            $item = ['table' => $name, 'bytes' => $bytes];
            if (isset($flags['human-readable'])) { $item['size'] = size_format($bytes, 2); }
            $items[] = $item;
        }
        $data = ['scope' => $wide && !is_multisite() ? 'Current site prefix only' : 'Current site registered tables only',
            'estimated_bytes' => $total, 'table_count' => count($items)];
        if (isset($flags['human-readable'])) { $data['size'] = size_format($total, 2); }
        if (isset($flags['tables'])) {
            usort($items, static function ($a, $b) { return $b['bytes'] <=> $a['bytes']; });
            $data['items'] = array_slice($items, 0, 200);
            $data['truncated'] = count($items) > 200;
        }
        return $data;
    }

    /** Search bounded pages of authorized text. Never return a surrounding secret or serialized setting. */
    private static function database_search(array $p, array $flags): array
    {
        global $wpdb;
        $term = array_shift($p);
        if ($term === '' || strlen($term) > 160) { return Operations::error('invalid_input', 'Use 1–160 bytes of search text.'); }
        $regex = isset($flags['regex']);
        if ($regex && (strpbrk($term, '()~') !== false || preg_match('/[\\\\][CK]/', $term))) {
            return Operations::error('invalid_input', 'Use a simple pattern without groups, ~ or byte escapes.');
        }
        $pattern = '~(*LIMIT_MATCH=10000)(*LIMIT_RECURSION=128)' . ($regex ? $term : preg_quote($term, '~')) . '~u';
        if ($regex && @preg_match($pattern, '') !== 0) { return Operations::error('invalid_input', 'Use a valid nonempty pattern.'); }
        $tables = array_intersect_key(self::database_tables(), array_flip(['posts', 'comments', 'terms', 'term_taxonomy', 'options', 'postmeta']));
        $selected = [];
        foreach ($p as $table) {
            foreach ($tables as $key => $schema) {
                if ($table === $key || $table === $schema['table']) { $selected[$key] = $schema; continue 2; }
            }
            return Operations::error('permission_denied', 'Choose a searchable site table from wp help db search.');
        }
        if (isset($flags['after-id']) && (count($selected) !== 1 || !ctype_digit($flags['after-id']))) {
            return Operations::error('invalid_input', 'Resume one table with a numeric --after-id.');
        }
        $limit = $flags['limit'] ?? '30';
        if (!ctype_digit($limit) || (int) $limit < 1 || (int) $limit > 100) { return Operations::error('invalid_input', 'Use --limit=1 to 100.'); }
        $items = []; $next = []; $scanned = 0; $matches = 0; $skipped = 0; $previous = '';
        foreach (($selected ?: $tables) as $key => $schema) {
            $cursor = (int) ($flags['after-id'] ?? 0);
            if ($matches >= 100) { $next[$schema['table']] = $cursor; continue; }
            $columns = array_diff($schema['search'], ['guid']);
            $fields = array_intersect($schema['columns'], ['ID', 'post_id', 'meta_key', 'option_name', 'comment_approved', $schema['id']]);
            foreach ($columns as $column) { $fields[] = "IF(OCTET_LENGTH(`$column`) <= 65536, `$column`, NULL) AS `$column`"; }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Only fixed schema entries above supply identifiers.
            $rows = $wpdb->get_results($wpdb->prepare('SELECT ' . implode(',', $fields) . ' FROM `' . $schema['table'] . '` WHERE `' . $schema['id'] . '` > %d ORDER BY `' . $schema['id'] . '` LIMIT %d', $cursor, (int) $limit + 1), ARRAY_A);
            if ($wpdb->last_error || !is_array($rows)) { return Operations::error('database_unavailable'); }
            foreach ($rows as $index => $row) {
                if ($index >= (int) $limit || $matches >= 100) { $next[$schema['table']] = $cursor; break; }
                $cursor = (int) $row[$schema['id']];
                if (($key === 'options' && !in_array($row['option_name'], ['blogname','blogdescription','home','siteurl'], true))
                    || ($key === 'postmeta' && (is_protected_meta($row['meta_key'], 'post') || is_serialized($row['meta_value'])))
                    || !self::database_row_visible($key, $row)) { continue; }
                if (in_array($key, ['posts', 'postmeta'], true) && !in_array(get_post_type((int) ($row['ID'] ?? $row['post_id'])), ['post', 'page', 'attachment'], true)) { continue; }
                $scanned++;
                foreach ($columns as $column) {
                    if (!isset($row[$column])) { $skipped++; continue; }
                    $hit = @preg_match($pattern, $row[$column], $found);
                    if ($hit === false || ($hit && $found[0] === '')) { return Operations::error('invalid_input', 'Pattern too complex or empty. Narrow your search.'); }
                    if (!$hit) { continue; }
                    $matches++;
                    $label = $schema['table'] . ':' . $column;
                    $text = mb_substr($found[0], 0, 100);
                    if (isset($flags['matches_only'])) { $items[] = $text; }
                    elseif (isset($flags['one_line'])) { $items[] = $label . ':' . $cursor . ':' . str_replace(["\r", "\n"], ' ', $text); }
                    else {
                        $item = ['id' => $cursor, 'match' => $text];
                        if (!isset($flags['table_column_once']) || $previous !== $label) { $item += ['table' => $schema['table'], 'column' => $column]; }
                        $items[] = $item;
                    }
                    $previous = $label;
                }
            }
        }
        $result = ['scope' => 'Current site only. Standard posts, pages, attachments, public post metadata, comments, terms and site identity settings. First match per field.', 'items' => $items,
            'next_after_id_by_table' => $next, 'skipped_large_or_null_fields' => $skipped];
        if (isset($flags['stats'])) { $result['stats'] = ['visible_rows_scanned' => $scanned, 'matching_fields' => $matches]; }
        return $result;
    }

    private static function database(array $args, bool $preview): array
    {
        global $wpdb;
        $key = $args['key']; $p = $args['positionals'];
        $ok = static function (array $data): array { return ['state' => 'succeeded', 'actions_used' => 1, 'result' => $data]; };
        if ($key === 'db size' || $key === 'db search') {
            if (isset($args['flags']['network']) && is_multisite()) {
                return Operations::error('permission_denied', 'Select one connected site at a time. Network-wide access is not granted.');
            }
            $data = $key === 'db size' ? self::database_size($args['flags']) : self::database_search($p, $args['flags']);
            return isset($data['state']) ? $data : $ok($data);
        }
        if ($key === 'db prefix') { return $ok(['prefix' => $wpdb->prefix]); }
        if ($key === 'db tables') {
            // One bounded metadata scan avoids a second trip per table. Do not advertise views or protected sources.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current-site schema discovery only.
            $fields = $wpdb->get_results($wpdb->prepare("SELECT c.TABLE_NAME, c.COLUMN_NAME, c.DATA_TYPE FROM information_schema.COLUMNS c INNER JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME WHERE c.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = 'BASE TABLE' AND c.TABLE_NAME LIKE %s ORDER BY c.TABLE_NAME LIMIT 10001", $wpdb->esc_like($wpdb->prefix) . '%'), ARRAY_N);
            if ($wpdb->last_error) { return Operations::error('database_unavailable'); }
            $items = [];
            $core = array_column(self::database_tables(), 'table');
            foreach ($fields as [$name, $column, $type]) {
                if (isset($items[$name]) || !self::public_column($column, $type)) { continue; }
                if (self::table_restriction($name) !== null && !in_array($name, $core, true)) { continue; }
                $items[$name] = ['name' => $name];
                if (count($items) > 200) { break; }
            }
            return $ok(['items' => array_slice(array_values($items), 0, 200), 'limit' => 200, 'truncated' => count($items) > 200 || count($fields) > 10000, 'scope' => 'Inspectable current-site tables. Use wp db columns TABLE before querying.']);
        }
        if ($key === 'config get') {
            $allowed = ['WP_DEBUG', 'WP_DEBUG_LOG', 'WP_DEBUG_DISPLAY', 'SCRIPT_DEBUG', 'WP_CACHE', 'DISALLOW_FILE_MODS', 'DISALLOW_FILE_EDIT', 'DISABLE_WP_CRON', 'ALTERNATE_WP_CRON', 'AUTOMATIC_UPDATER_DISABLED', 'WP_AUTO_UPDATE_CORE', 'WP_MEMORY_LIMIT', 'WP_MAX_MEMORY_LIMIT', 'WP_ENVIRONMENT_TYPE', 'WP_HOME', 'WP_SITEURL', 'EMPTY_TRASH_DAYS', 'WP_POST_REVISIONS'];
            if ($p[0] === 'table_prefix') { return $ok(['name' => 'table_prefix', 'defined' => true, 'value' => $wpdb->prefix]); }
            if (!in_array($p[0], $allowed, true)) { return Operations::error('config_value_not_exposed', 'Only non-secret WordPress behavior flags are exposed. Use wp db prefix for the table prefix; passwords, salts, keys and database credentials are excluded.'); }
            $data = ['name' => $p[0], 'defined' => defined($p[0]), 'value' => defined($p[0]) ? constant($p[0]) : null]; if ($p[0] === 'WP_ENVIRONMENT_TYPE') { $data['runtime_value'] = wp_get_environment_type(); } return $ok($data);
        }
        if ($key === 'db columns') {
            foreach (self::database_tables($p[0], $reason) as $name => $schema) { if ($name === $p[0] || $schema['table'] === $p[0]) { return $ok(['table' => $schema['table'], 'primary_key' => $schema['id'], 'columns' => $schema['columns'], 'types' => $schema['types'] ?? [], 'custom' => !empty($schema['custom'])]); } }
            return self::table_error($reason);
        }
        if ($key === 'search-replace') { return self::search_replace($args, $preview); }
        if (preg_match('/^\s*SELECT\b/i', $p[0]) && preg_match('/\b(?:JOIN|OR|BETWEEN|DISTINCT)\b|\bIN\s*\(|\bCOUNT\s*\(\s*[a-zA-Z_]|\b(?:SUM|AVG|MIN|MAX|LOWER|UPPER|LENGTH|CHAR_LENGTH|COALESCE|IFNULL|ABS|ROUND|CONCAT|DATE|YEAR|MONTH)\s*\(|[a-zA-Z_]\w*\.[a-zA-Z_*]/i', $p[0])) { return self::relational_select($p[0]); }
        try { $plan = self::sql_plan($p[0]); }
        catch (\InvalidArgumentException $error) { if (preg_match('/^\s*SELECT\b/i', $p[0])) { return self::relational_select($p[0]); } throw $error; }
        $schema = null; $name = '';
        foreach (self::database_tables($plan['table'], $reason) as $candidate => $definition) { if ($plan['table'] === $candidate || $plan['table'] === $definition['table']) { $schema = $definition; $name = $candidate; break; } }
        if (!$schema) { return self::table_error($reason); }
        // Text may contain nested secrets. Apply text predicates/grouping/sorting to redacted snapshots, never raw stored values.
        if (!empty($schema['custom']) && $plan['type'] === 'SELECT') {
            $text = array_map('strtolower', $schema['search']);
            $tested = array_merge(array_column($plan['where'], 'column'), $plan['group']);
            if ($plan['order']) {
                $sort = $plan['order']['column'];
                foreach ($plan['fields'] as $field) { if (strcasecmp($field['alias'], $sort) === 0) { $sort = $field['column']; break; } }
                $tested[] = $sort;
            }
            if (array_intersect(array_map('strtolower', $tested), $text)) { return self::relational_select($p[0]); }
        }
        if (in_array($name, ['users', 'usermeta'], true) && !current_user_can('list_users')) { return Operations::error('permission_denied'); }
        $column = static function (string $input) use ($schema): string { foreach ($schema['columns'] as $valid) { if (strcasecmp($valid, $input) === 0) { return $valid; } } self::missing_column($input); };
        $values = []; foreach ($plan['values'] as $field => $literal) { $field = $column($field); if (array_key_exists($field, $values)) { return Operations::error('duplicate_column'); } $values[$field] = $literal; } $plan['values'] = $values;
        foreach ($plan['where'] as &$condition) { $condition['column'] = $column($condition['column']); } unset($condition);
        foreach ($plan['where'] as $condition) {
            if ($plan['type'] !== 'SELECT' && !empty($schema['custom']) && in_array($condition['column'], $schema['search'], true)) { return Operations::error('text_predicate_requires_ids', 'Read the redacted data first, then change its exact numeric IDs. Raw text predicates could reveal nested protected data.'); }
        }
        foreach ($plan['where'] as $condition) { if (in_array($condition['column'], ['option_value', 'meta_value'], true)) { return Operations::error('value_predicate_not_exposed', 'Filter by a named option/meta key, then inspect the redacted result. Raw value predicates could reveal protected nested data.'); } }
        if ($plan['type'] !== 'SELECT') { return !empty($schema['custom']) ? self::custom_write($schema, $plan, $preview, $args['flags']) : self::database_write($name, $plan, $preview); }
        $expanded = [];
        foreach ($plan['fields'] as $field) {
            if ($field['column'] === '*' && !$field['count']) { foreach ($schema['columns'] as $valid) { $expanded[] = ['column' => $valid, 'alias' => $valid, 'count' => false]; } }
            else { if (!$field['count']) { $field['column'] = $column($field['column']); } $expanded[] = $field; }
        }
        if (count(array_unique(array_map('strtolower', array_column($expanded, 'alias')))) !== count($expanded)) { return Operations::error('duplicate_result_alias'); }
        $plan['fields'] = $expanded; $plan['group'] = array_map($column, $plan['group']);
        $aggregate = (bool) array_filter($expanded, static function ($field) { return $field['count']; });
        if ($plan['group'] && !$aggregate) { return Operations::error('unsupported_group_query', 'Use GROUP BY with COUNT(*).'); }
        if ($aggregate) { foreach ($expanded as $field) { if (!$field['count'] && !in_array($field['column'], $plan['group'], true)) { return Operations::error('invalid_group_projection'); } } }
        $where = []; $parameters = [];
        foreach ($plan['where'] as $condition) {
            $where[] = '`' . $condition['column'] . '` ' . $condition['operator'] . ($condition['value'] === null ? ' NULL' : ' %s');
            if ($condition['value'] !== null) { $parameters[] = $condition['value']; }
        }
        $large_fields = array_unique(array_merge(['post_content', 'post_excerpt', 'meta_value', 'option_value', 'comment_content', 'description'], !empty($schema['custom']) ? $schema['search'] : []));
        if (array_intersect($plan['group'], $large_fields)) { return Operations::error('large_group_field', 'Group by a short status, type or key field.'); }
        $needed = $schema['id'] !== '' ? [$schema['id']] : []; foreach ($expanded as $field) { if (!$field['count']) { $needed[] = $field['column']; } }
        $needed = array_merge($needed, $plan['group'], ['post_id', 'meta_key', 'option_name', 'setting_key', 'key_name', 'comment_id', 'comment_approved', 'comment_ID', 'user_id']);
        if (array_intersect(array_column($expanded, 'column'), $large_fields) && $plan['limit'] > 100) { return Operations::error('text_page_too_large', 'Read at most100 rows when requesting large text values.'); }
        $select = [];
        foreach (array_intersect($schema['columns'], $needed) as $field) {
            if (in_array($field, $large_fields, true)) { $select[] = 'IF(OCTET_LENGTH(`' . $field . '`) > 65536, NULL, `' . $field . '`) AS `' . $field . '`'; }
            else { $select[] = '`' . $field . '`'; }
        }
        // COUNT(*) on a table without a single-column primary key still needs one
        // marker per visible row. Never generate an empty SELECT list or load private columns.
        if (!$select) { $select[] = '1 AS `_mcp_row`'; }
        $order = $schema['id'] ?: $schema['columns'][0]; $descending = false;
        if ($plan['order'] && !$aggregate) {
            $order = $plan['order']['column']; foreach ($expanded as $field) { if (strcasecmp($field['alias'], $order) === 0) { $order = $field['column']; break; } }
            $order = $column($order); if (in_array($order, ['option_value', 'meta_value'], true)) { return Operations::error('value_order_not_exposed'); } $descending = $plan['order']['descending'];
        }
        // A simple count of visible posts needs only IDs. Keep object checks and
        // a hard ceiling, and never treat a partial count as a full result.
        $ceiling = $name === 'posts' && !$plan['group'] && count($expanded) === 1 && $aggregate ? 3000 : 1000;
        $fetch = $aggregate ? $ceiling + 1 : $plan['limit'] + 1; $offset = $aggregate ? 0 : $plan['offset'];
        $sql = 'SELECT ' . implode(', ', $select) . ' FROM `' . $schema['table'] . '`' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY `' . $order . '` ' . ($descending ? 'DESC' : 'ASC') . ' LIMIT %d OFFSET %d';
        $parameters[] = $fetch; $parameters[] = $offset;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Only fixed schema identifiers/operators reach this rebuilt query; every literal and page bound is prepared.
        $rows = $wpdb->get_results($wpdb->prepare($sql, $parameters), ARRAY_A);
        if ($wpdb->last_error || !is_array($rows)) { return self::database_failure('select'); }
        if ($aggregate && count($rows) > $ceiling) { return Operations::error('query_too_broad', 'Narrow the WHERE clause: filter by ID range. Exact counts stop at the input limit and never return partial totals.'); }
        $has_more = !$aggregate && count($rows) > $plan['limit']; if (!$aggregate) { $rows = array_slice($rows, 0, $plan['limit']); }
        $items = []; $omitted = 0;
        foreach ($rows as $row) {
            if (!self::database_row_visible($name, $row)) { $omitted++; continue; }
            foreach (!empty($schema['custom']) ? $schema['search'] : ['meta_value', 'option_value'] as $field) { if (isset($row[$field])) { $row[$field] = self::database_value($row[$field]); } }
            $items[] = $row;
        }
        if ($aggregate) {
            $groups = []; foreach ($items as $row) { $group_key = wp_json_encode(array_intersect_key($row, array_flip($plan['group']))); if (!isset($groups[$group_key])) { $groups[$group_key] = ['row' => $row, 'count' => 0]; } $groups[$group_key]['count']++; }
            if (!$groups && !$plan['group']) { $groups['all'] = ['row' => [], 'count' => 0]; }
            $projected = []; foreach ($groups as $group) { $item = []; foreach ($expanded as $field) { $item[$field['alias']] = $field['count'] ? $group['count'] : ($group['row'][$field['column']] ?? null); } $projected[] = $item; }
            if ($plan['order']) { $sort = $plan['order']['column']; foreach (array_column($expanded, 'alias') as $alias) { if (strcasecmp($alias, $sort) === 0) { $sort = $alias; break; } } if (!in_array($sort, array_column($expanded, 'alias'), true)) { return Operations::error('unknown_order_alias'); } $direction = $plan['order']['descending'] ? -1 : 1; usort($projected, static function ($a, $b) use ($sort, $direction) { return ($a[$sort] <=> $b[$sort]) * $direction; }); }
            $has_more = count($projected) > $plan['offset'] + $plan['limit'];
            $items = array_slice($projected, $plan['offset'], $plan['limit']);
        } else { $projected = []; foreach ($items as $row) { $item = []; foreach ($expanded as $field) { $item[$field['alias']] = $row[$field['column']] ?? null; } $projected[] = Guard::public_data($item); } $items = $projected; }
        return $ok(['items' => $items, 'limit' => $plan['limit'], 'offset' => $plan['offset'], 'has_more' => $has_more, 'protected_rows_omitted' => $omitted,
            'scope' => 'Supported single-table query facade, not unrestricted SQL. Credential/control data excluded. Values over64KB are omitted as null; use a specific WordPress read tool for large content.']);
    }

    /** Atomic custom-plugin data writes. Caller SQL is parsed; identifiers come from the inspected site schema. */
    private static function custom_write(array $schema, array $plan, bool $preview, array $flags): array
    {
        global $wpdb;
        if (!$schema['id'] || !preg_match('/int/i', $schema['types'][$schema['id']] ?? '')) { return Operations::error('integer_primary_key_required', 'Custom data changes require one integer primary key.'); }
        if ($plan['type'] !== 'INSERT' && !$plan['where']) { return Operations::error('where_required', 'Choose the records with WHERE before changing custom-table data.'); }
        foreach ($plan['values'] as $field => $value) {
            if ($field === $schema['id'] || !is_scalar($value) && $value !== null) { return Operations::error('unsupported_write_column'); }
            if (strlen((string) $value) > 65536) { return Operations::error('value_too_large'); }
            if (in_array($field, ['meta_key', 'option_name', 'setting_key', 'key_name'], true) && Guard::private_key((string) $value)) { return Operations::error('protected_key'); }
        }
        if (isset($flags['expected-count']) && (!ctype_digit((string) $flags['expected-count']) || (int) $flags['expected-count'] > 100)) { return Operations::error('invalid_input'); }
        $where = []; $params = [];
        foreach ($plan['where'] as $condition) { $where[] = '`' . $condition['column'] . '` ' . $condition['operator'] . ($condition['value'] === null ? ' NULL' : ' %s'); if ($condition['value'] !== null) { $params[] = $condition['value']; } }
        $where_sql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $select = 'SELECT ' . implode(',', array_map(static function ($field) { return '`' . $field . '`'; }, $schema['columns'])) . ' FROM `' . $schema['table'] . '`' . $where_sql . ' ORDER BY `' . $schema['id'] . '` LIMIT 101';
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Column/table identifiers were inspected; external WHERE literals use placeholders.
        $query = $params ? $wpdb->prepare($select, $params) : $select;
        $size_fields = array_map(static function ($field) { return 'COALESCE(OCTET_LENGTH(`' . $field . '`),0)'; }, $schema['columns']);
        $size_sql = 'SELECT SUM(row_bytes) FROM (SELECT ' . implode('+', $size_fields) . ' AS row_bytes FROM `' . $schema['table'] . '`' . $where_sql . ' LIMIT 101) AS selected_sizes';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Bounded aggregate over inspected identifiers, external WHERE literals prepared; prevents loading oversized records.
        $bytes = $plan['type'] === 'INSERT' ? 0 : $wpdb->get_var($params ? $wpdb->prepare($size_sql, $params) : $size_sql);
        if ($wpdb->last_error || (int) $bytes > 4194304) { return Operations::error('write_snapshot_too_large', 'Narrow the matching records: an atomic custom-data snapshot is limited to 4 MiB.'); }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Identifiers are schema-inspected; all external literals prepared above. Preflight does not write.
        $rows = $plan['type'] === 'INSERT' ? [] : $wpdb->get_results($query, ARRAY_A);
        if ($wpdb->last_error || !is_array($rows)) { return self::database_failure('write_lookup'); }
        $count = $plan['type'] === 'INSERT' ? 1 : count($rows);
        if ($count > 100) { return Operations::error('batch_too_large', 'Narrow WHERE to at most100 matching records per atomic change.'); }
        foreach ($rows as $row) { if (!self::database_row_visible($schema['table'], $row)) { return Operations::error('protected_rows_selected'); } }
        if (isset($flags['expected-count']) && $count !== (int) $flags['expected-count']) { return self::count_changed('matching_count_changed', (int) $flags['expected-count'], $count); }
        $summary = ['table' => $schema['table'], 'statement' => $plan['type'], 'matching_rows' => $count, 'columns' => array_keys($plan['values'])];
        if ($preview) { return ['state' => 'pending_approval', 'actions_used' => 0, 'preview' => ['kind' => 'ability', 'title' => 'Custom-table data change', 'name' => self::WRITE, 'description' => 'Apply only the displayed custom-plugin data change. WordPress/plugin lifecycle hooks are not run by SQL.', 'risk' => 'publish', 'input' => wp_json_encode($summary + ['values' => $plan['values'], 'where' => $plan['where']])]]; }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check the actual engine before a transaction.
        $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS WHERE Name = %s', $schema['table']), ARRAY_A);
        if (!$status || strcasecmp($status['Engine'] ?? '', 'InnoDB') !== 0) { return Operations::error('transactional_tables_required'); }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Explicit transaction; failed or lost commit remains unknown.
        if ($wpdb->query('START TRANSACTION') === false) { return Operations::error('database_unavailable'); }
        try {
            if ($plan['type'] !== 'INSERT') {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Same prepared preflight, now locked; compare exact records before any effect.
                $locked = $wpdb->get_results($query . ' FOR UPDATE', ARRAY_A);
                if ($wpdb->last_error || $locked !== $rows) { throw new \RuntimeException('Selected records changed'); }
            }
            Operations::$mutation_started = true;
            $affected = 0; $inserted = null;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Allowlisted typed custom-table write under this transaction; wpdb prepares inserted values.
            if ($plan['type'] === 'INSERT') { $affected = $wpdb->insert($schema['table'], $plan['values']); $inserted = (int) $wpdb->insert_id; if ($affected !== 1) { throw new \RuntimeException('Insert not confirmed'); } }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Allowlisted custom-table records are locked and changed through prepared wpdb APIs; no cached read is valid here.
            else { foreach ($rows as $row) { $result = $plan['type'] === 'DELETE' ? $wpdb->delete($schema['table'], [$schema['id'] => $row[$schema['id']]]) : $wpdb->update($schema['table'], $plan['values'], [$schema['id'] => $row[$schema['id']]]); if ($result === false || ($plan['type'] === 'DELETE' && $result !== 1)) { throw new \RuntimeException('Write not confirmed'); } $affected += $result; } }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Commit acknowledgement is required for success.
            if ($wpdb->query('COMMIT') === false) { throw new \RuntimeException('Commit not confirmed'); }
        } catch (\Throwable $error) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Roll back this batch only; do not auto-retry unknown effects.
            $wpdb->query('ROLLBACK'); return Operations::$mutation_started ? self::native_unknown() : Operations::error('matching_records_changed');
        }
        wp_cache_flush();
        return ['state' => 'succeeded', 'actions_used' => 1, 'result' => $summary + ['rows_changed' => $affected, 'insert_id' => $inserted, 'hooks' => 'Direct custom-table data only; use the owning plugin ability for emails, billing, indexes or other lifecycle effects.']];
    }

    private static function sql_literal($value): string
    {
        global $wpdb;
        if ($value === null) { return 'NULL'; }
        if (is_int($value)) { return (string) $value; }
        if (is_float($value)) { return $wpdb->prepare('%f', $value); }
        $value = (string) $value;
        // wpdb's charset probe mistakes derived-table SELECTs for a table name
        // when they contain non-ASCII text. Hex keeps generated SQL ASCII-only;
        // MySQL CAST alone can pick the charset's default collation instead of the
        // connection collation, making mixed ASCII/Unicode snapshot rows incompatible.
        if (preg_match('/[^\x00-\x7f]/', $value)) {
            if (self::$sql_text_encoding === null) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Connection-local metadata, read once only when this operation contains Unicode; persistent caching would be stale after SET NAMES.
                $encoding = $wpdb->get_row('SELECT @@character_set_connection AS charset, @@collation_connection AS collation', ARRAY_A);
                if (!is_array($encoding) || !preg_match('/^[a-zA-Z0-9_]{1,64}$/D', (string) ($encoding['charset'] ?? '')) || !preg_match('/^[a-zA-Z0-9_]{1,64}$/D', (string) ($encoding['collation'] ?? ''))) {
                    throw new \RuntimeException('Database connection encoding is unavailable.');
                }
                self::$sql_text_encoding = $encoding;
            }
            // Hex bytes and strictly validated server metadata only; no caller SQL.
            return "(CAST(X'" . bin2hex($value) . "' AS CHAR CHARACTER SET " . self::$sql_text_encoding['charset'] . ') COLLATE ' . self::$sql_text_encoding['collation'] . ')';
        }
        return $wpdb->prepare('%s', $value);
    }

    /** Relational SELECT over authorized, redacted source snapshots; SQL can never reference the raw credential tables. */
    private static function relational_select(string $input, int $window = 0): array
    {
        global $wpdb;
        if ($window === 0) { self::$sql_text_encoding = null; }
        $tokens = self::sql_tokens($input); $at = 0; $depth = 0;
        $peek = static function () use (&$at, $tokens) { return $tokens[$at]['value'] ?? null; };
        $take = static function (string $word) use (&$at, $tokens): bool { if (($tokens[$at]['kind'] ?? '') !== 'value' && strcasecmp((string) ($tokens[$at]['value'] ?? ''), $word) === 0) { $at++; return true; } return false; };
        $need = static function (string $word) use ($take): void { if (!$take($word)) { throw new CliRefusal('unsupported_sql_syntax', 'Unexpected SQL syntax. Check the supported clause order.'); } };
        $name = static function () use (&$at, $tokens): string { $t = $tokens[$at++] ?? []; if (($t['kind'] ?? '') !== 'word') { throw new CliRefusal('invalid_sql_identifier', 'Expected SQL identifier'); } return $t['value']; };
        $expr = null;
        $expr = static function (int $minimum = 0) use (&$expr, &$at, &$depth, $tokens, $peek, $take, $need, $name) {
            if (++$depth > 24) { throw new CliRefusal('sql_complexity_limit', 'SQL expression too deep'); }
            $t = $tokens[$at] ?? null;
            if ($take('(')) { $node = $expr(); $need(')'); }
            elseif ($t && $t['kind'] === 'value') { $at++; $node = ['literal', $t['value']]; }
            elseif ($take('NULL')) { $node = ['literal', null]; }
            elseif ($take('*')) { $node = ['star', null]; }
            else {
                $word = $name();
                if ($take('(')) {
                    $function = strtoupper($word);
                    if (!isset(self::SQL_FUNCTIONS[$function])) {
                        $recognized = ['DATE_FORMAT', 'GROUP_CONCAT', 'JSON_EXTRACT', 'JSON_UNQUOTE', 'REPLACE', 'SUBSTRING_INDEX', 'REGEXP_REPLACE', 'UNIX_TIMESTAMP', 'TIMESTAMPDIFF', 'NOW', 'CURDATE', 'CAST', 'CONVERT', 'IF', 'CONCAT_WS'];
                        throw new CliRefusal('unsupported_sql_function', 'SQL function is not supported. Check wp help db query.', in_array($function, $recognized, true) ? esc_html($function) : null);
                    }
                    $args = [];
                    if (!$take(')')) { do { $args[] = $expr(); } while ($take(',')); $need(')'); }
                    $arity = self::SQL_FUNCTIONS[$function];
                    $bounds = is_array($arity) ? $arity : [$arity, $arity];
                    if (count($args) < $bounds[0] || count($args) > $bounds[1]) { throw new CliRefusal('invalid_sql_function_arguments', esc_html('Invalid number of arguments for SQL function ' . $function . '.')); }
                    foreach ($args as $arg) {
                        if ($arg[0] === 'star' && ($function !== 'COUNT' || $arg[1] !== null)) { throw new CliRefusal('unsupported_sql_wildcard', 'Only COUNT(*) accepts a wildcard argument.', esc_html($function)); }
                    }
                    $node = ['function', $function, $args];
                }
                elseif ($take('.')) { $node = $take('*') ? ['star', $word] : ['column', $word, $name()]; }
                else { $node = ['column', null, $word]; }
            }
            $precedence = ['OR' => 1, 'AND' => 2, '=' => 3, '!=' => 3, '<>' => 3, '<' => 3, '>' => 3, '<=' => 3, '>=' => 3, 'LIKE' => 3, 'IS' => 3, 'IN' => 3, 'BETWEEN' => 3, '+' => 4, '-' => 4, '*' => 5, '/' => 5];
            while (isset($precedence[strtoupper((string) $peek())]) && $precedence[strtoupper((string) $peek())] >= $minimum) {
                $operator = strtoupper((string) $peek()); $at++; $rank = $precedence[$operator];
                if ($operator === 'IS') { $not = $take('NOT'); $need('NULL'); $node = ['binary', $not ? 'IS NOT' : 'IS', $node, ['literal', null]]; }
                elseif ($operator === 'IN') { $need('('); $values = []; do { $values[] = $expr(4); } while ($take(',')); $need(')'); if (count($values) > 100) { throw new CliRefusal('sql_complexity_limit', 'Too many IN values'); } $node = ['in', $node, $values]; }
                elseif ($operator === 'BETWEEN') { $low = $expr(4); $need('AND'); $high = $expr(4); $node = ['between', $node, $low, $high]; }
                else { $node = ['binary', $operator, $node, $expr($rank + 1)]; }
            }
            $depth--; return $node;
        };
        $need('SELECT'); $distinct = $take('DISTINCT'); $fields = [];
        do { $node = $expr(4); $alias = null; if ($take('AS') || (($tokens[$at]['kind'] ?? '') === 'word' && strcasecmp($tokens[$at]['value'], 'FROM') !== 0)) { $alias = $name(); } $fields[] = [$node, $alias]; } while ($take(','));
        $source = static function () use ($name, $take, $peek): array { $table = $name(); $alias = $table; if ($take('AS')) { $alias = $name(); } elseif (is_string($peek()) && preg_match('/^[a-zA-Z_]\w*$/D', $peek()) && !in_array(strtoupper($peek()), ['WHERE', 'JOIN', 'LEFT', 'INNER', 'GROUP', 'ORDER', 'LIMIT'], true)) { $alias = $name(); } return [$table, $alias]; };
        $need('FROM'); $sources = [[$source(), null, null]];
        while (in_array(strtoupper((string) $peek()), ['JOIN', 'INNER', 'LEFT'], true)) { $kind = $take('LEFT') ? 'LEFT' : 'INNER'; if ($kind === 'LEFT') { $take('OUTER'); } else { $take('INNER'); } $need('JOIN'); $table = $source(); $need('ON'); $sources[] = [$table, $kind, $expr()]; if (count($sources) > 4) { throw new CliRefusal('sql_complexity_limit', 'At most four tables per read'); } }
        $where = $take('WHERE') ? $expr() : null; $groups = []; $orders = [];
        if ($take('GROUP')) { $need('BY'); do { $groups[] = $expr(4); } while ($take(',')); }
        if ($take('ORDER')) { $need('BY'); do { $node = $expr(4); $descending = $take('DESC'); if (!$descending) { $take('ASC'); } $orders[] = [$node, $descending]; } while ($take(',')); }
        $limit = 100; $offset = 0;
        if ($take('LIMIT')) {
            $limit = $tokens[$at++]['value'] ?? null;
            if ($take('OFFSET')) { $offset = $tokens[$at++]['value'] ?? null; }
            elseif ($take(',')) { $offset = $limit; $limit = $tokens[$at++]['value'] ?? null; }
        }
        self::validate_page($limit, $offset);
        $take(';'); if ($at !== count($tokens)) { throw new CliRefusal('unsupported_sql_statement', 'Only one SELECT statement is supported'); }
        // Resolve the complete schema before planning: an unqualified column must never become
        // unambiguous merely because another source has not been fetched yet.
        $schemas = []; $logical_names = [];
        foreach ($sources as [$table]) {
            [$requested, $alias] = $table;
            if (in_array(strtolower($alias), array_map('strtolower', array_keys($schemas)), true) || strlen($alias) > 64) { throw new CliRefusal('invalid_sql_alias', 'Use unique source aliases'); }
            foreach (self::database_tables($requested, $reason) as $key => $candidate) {
                if ($key === $requested || $candidate['table'] === $requested) { $schemas[$alias] = $candidate; $logical_names[$alias] = $key; break; }
            }
            if (!isset($schemas[$alias])) { return self::table_error($reason); }
            if (in_array($logical_names[$alias], ['users', 'usermeta'], true) && !current_user_can('list_users')) { return Operations::error('permission_denied'); }
        }
        $needed = []; $aggregate = false;
        $inspect = null;
        $inspect = static function (array $node) use (&$inspect, &$needed, &$aggregate, $schemas): void {
            if ($node[0] === 'column') { [$alias, $column] = self::sql_column($node, $schemas); $needed[$alias][$column] = true; }
            elseif ($node[0] === 'star') { foreach ($schemas as $alias => $schema) { if ($node[1] === null || strcasecmp($node[1], $alias) === 0) { foreach ($schema['columns'] as $column) { $needed[$alias][$column] = true; } } } }
            elseif ($node[0] === 'function') { if (in_array($node[1], ['COUNT', 'SUM', 'AVG', 'MIN', 'MAX'], true)) { $aggregate = true; } foreach ($node[2] as $child) { if ($child[0] !== 'star') { $inspect($child); } } }
            elseif ($node[0] === 'binary') { $inspect($node[2]); $inspect($node[3]); }
            elseif ($node[0] === 'in') { $inspect($node[1]); foreach ($node[2] as $child) { $inspect($child); } }
            elseif ($node[0] === 'between') { $inspect($node[1]); $inspect($node[2]); $inspect($node[3]); }
        };
        foreach ($fields as [$node]) { $inspect($node); }
        if ($where) { $inspect($where); }
        foreach ($groups as $node) { $inspect($node); }
        foreach ($sources as $entry) { if ($entry[2]) { $inspect($entry[2]); } }
        $source_orders = $orders;
        foreach ($source_orders as &$order) {
            if ($order[0][0] === 'column' && $order[0][1] === null) {
                foreach ($fields as [$node, $alias]) { if ($alias !== null && strcasecmp($alias, $order[0][2]) === 0) { $order[0] = $node; break; } }
            }
            $inspect($order[0]);
        }
        unset($order);
        $base = array_key_first($schemas);
        // A source window is valid only when later rows cannot outrank it. Never pre-limit
        // aggregates, DISTINCT, groups or ordering by a joined/redacted value.
        $paged = !$aggregate && !$distinct && !$groups && $limit + $offset < 1000;
        foreach ($source_orders as [$node]) { if (self::sql_source_expression($node, $base, $schemas) === null) { $paged = false; } }
        $initial_window = count($sources) > 1 ? 1 : $limit + $offset + 1;
        $window = $paged ? min(1000, max($window, $initial_window)) : 1000;
        $from = ''; $budget = 0; $source_counts = []; $snapshots = []; $truncated = false;
        foreach ($sources as [$table, $kind, $on]) {
            [, $alias] = $table; $schema = $schemas[$alias]; $logical = $logical_names[$alias];
            // Keep authorization keys even when they were not projected by the caller.
            $visibility = ['options' => ['option_name'], 'posts' => ['ID'], 'postmeta' => ['post_id', 'meta_key'], 'comments' => ['comment_ID', 'comment_approved'], 'commentmeta' => ['comment_id', 'meta_key'], 'users' => ['ID'], 'usermeta' => ['user_id', 'meta_key']];
            $required = $needed[$alias] ?? [];
            foreach ($visibility[$logical] ?? ['meta_key', 'option_name', 'setting_key', 'key_name'] as $column) { if (in_array($column, $schema['columns'], true)) { $required[$column] = true; } }
            $columns = [];
            foreach (array_intersect($schema['columns'], array_keys($required)) as $column) { $columns[] = 'IF(OCTET_LENGTH(`' . $column . '`) > 65536, NULL, `' . $column . '`) AS `' . $column . '`'; }
            // COUNT(*) still needs a source row when no authorization fields apply.
            if (!$columns) { $columns[] = '1 AS `_mcp_row`'; }
            $filters = [];
            // WHERE on a nullable LEFT source cannot be moved below its join (IS NULL
            // would otherwise manufacture matches). ON constraints on that source can.
            if ($where && ($alias === $base || $kind !== 'LEFT')) { $filter = self::sql_source_filter($where, $alias, $schemas); if ($filter !== null) { $filters[] = $filter; } }
            if ($on) {
                $filter = self::sql_source_filter($on, $alias, $schemas); if ($filter !== null) { $filters[] = $filter; }
                $filter = self::sql_join_filter($on, $alias, $schemas, $snapshots); if ($filter !== null) { $filters[] = $filter; }
            }
            $ordering = [];
            if ($paged && $alias === $base) { foreach ($source_orders as [$node, $descending]) { $ordering[] = self::sql_source_expression($node, $base, $schemas) . ($descending ? ' DESC' : ' ASC'); } }
            if (!$ordering && $schema['id']) { $ordering[] = '`' . $alias . '`.`' . $schema['id'] . '` ASC'; }
            $source_limit = $paged && $alias === $base ? $window : 1000;
            $query = 'SELECT ' . implode(',', $columns) . ' FROM `' . $schema['table'] . '` AS `' . $alias . '`'
                . ($filters ? ' WHERE ' . implode(' AND ', $filters) : '') . ($ordering ? ' ORDER BY ' . implode(',', $ordering) : '') . ' LIMIT ' . ($source_limit + 1);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Reconstructed AST filters use prepared literals and schema-inspected invariant columns; bounded snapshots are authorized/redacted before final SQL.
            $rows = $wpdb->get_results($query, ARRAY_A);
            if ($wpdb->last_error || !is_array($rows)) { return self::database_failure('joined_snapshot'); }
            if (count($rows) > $source_limit) {
                if (!$paged || $alias !== $base) { return Operations::error('source_too_large', 'Narrow the read using IDs or numeric ranges: at most 1000 selected source rows per table.'); }
                $truncated = true; $rows = array_slice($rows, 0, $source_limit);
            }
            $selects = []; $snapshots[$alias] = [];
            foreach ($rows as $row) {
                if (!self::database_row_visible($logical, $row)) { continue; }
                $values = [];
                foreach (array_keys($row) as $column) {
                    $value = self::database_value($row[$column]); if (is_array($value) || is_object($value)) { $value = wp_json_encode($value); }
                    $row[$column] = $value;
                    $literal = self::sql_literal($value); $type = $schema['types'][$column] ?? (preg_match('/^(ID|.*_id|.*_ID|count|parent|post_author|post_parent|term_group|user_id)$/D', $column) ? 'bigint' : 'text');
                    if ($value !== null && preg_match('/int/i', $type)) { $literal = 'CAST(' . $literal . (stripos($type, 'unsigned') !== false ? ' AS UNSIGNED)' : ' AS SIGNED)'); }
                    elseif ($value !== null && preg_match('/^(?:decimal|numeric)\(([0-9]{1,2}),([0-9]{1,2})\)/i', $type, $precision)) { $literal = 'CAST(' . $literal . ' AS DECIMAL(' . min(65, (int) $precision[1]) . ',' . min(30, (int) $precision[2]) . '))'; }
                    elseif ($value !== null && preg_match('/float|double/i', $type)) { $literal = 'CAST(' . $literal . ' AS DECIMAL(65,15))'; }
                    $values[] = $literal . ' AS `' . $column . '`';
                }
                $snapshots[$alias][] = $row;
                $part = 'SELECT ' . implode(',', $values); $budget += strlen($part); if ($budget > 4194304) { return Operations::error('source_too_large', 'Narrow this read: authorized source snapshots are limited to 4 MiB.'); } $selects[] = $part;
            }
            $source_counts[$alias] = count($selects); $candidates = 1; foreach ($source_counts as $source_count) { $candidates *= max(1, $source_count); } if ($candidates > 1000000) { return Operations::error('join_too_broad', 'Narrow the joined data: at most one million source-row combinations per read.'); }
            if (!$selects) { $selects[] = 'SELECT ' . implode(',', array_map(static function ($column) { return 'NULL AS `' . $column . '`'; }, $schema['columns'])) . ' WHERE 1=0'; }
            $part = '(' . implode(' UNION ALL ', $selects) . ') AS `' . $alias . '`';
            $from .= $kind ? ' ' . $kind . ' JOIN ' . $part . ' ON ' . self::sql_expression($on, $schemas) : $part;
        }
        $projection = []; $aliases = [];
        foreach ($fields as [$node, $alias]) {
            if ($node[0] === 'star') {
                foreach ($schemas as $source_alias => $schema) { if ($node[1] !== null && $node[1] !== $source_alias) { continue; } foreach ($schema['columns'] as $column) { if (isset($aliases[strtolower($column)])) { throw new CliRefusal('invalid_sql_alias', 'Select explicit unique aliases for duplicate columns'); } $projection[] = '`' . $source_alias . '`.`' . $column . '` AS `' . $column . '`'; $aliases[strtolower($column)] = $column; } }
            } else { $alias = $alias ?? ($node[0] === 'column' ? $node[2] : ($node[0] === 'function' ? strtolower($node[1]) : 'value')); if (!preg_match('/^[a-zA-Z_]\w{0,63}$/D', $alias) || isset($aliases[strtolower($alias)])) { throw new CliRefusal('invalid_sql_alias', 'Use unique result aliases'); } $aliases[strtolower($alias)] = $alias; $projection[] = self::sql_expression($node, $schemas) . ' AS `' . $alias . '`'; }
        }
        if (!$projection) { throw new CliRefusal('invalid_sql_columns', 'No selected columns'); }
        $query = 'SELECT ' . ($distinct ? 'DISTINCT ' : '') . implode(',', $projection) . ' FROM ' . $from;
        if ($where) { $query .= ' WHERE ' . self::sql_expression($where, $schemas); }
        if ($groups) { $query .= ' GROUP BY ' . implode(',', array_map(static function ($node) use ($schemas) { return self::sql_expression($node, $schemas); }, $groups)); }
        if ($orders) { $parts = []; foreach ($orders as [$node, $descending]) { $parts[] = ($node[0] === 'column' && $node[1] === null && isset($aliases[strtolower($node[2])]) ? '`' . $aliases[strtolower($node[2])] . '`' : self::sql_expression($node, $schemas)) . ($descending ? ' DESC' : ' ASC'); } $query .= ' ORDER BY ' . implode(',', $parts); }
        $query .= ' LIMIT ' . ($limit + 1) . ' OFFSET ' . $offset;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fully reconstructed SELECT over authorized/redacted literal snapshots, supported AST operators/functions and inspected identifiers only. No caller SQL reaches the database.
        $items = $wpdb->get_results($query, ARRAY_A);
        if ($wpdb->last_error || !is_array($items)) { return self::database_failure('joined_select'); }
        if ($truncated && count($items) <= $limit) {
            // Do not turn an incomplete scan into an empty page, a partial count, or false has_more.
            if ($window >= 1000) { return Operations::error('source_too_large', 'Narrow the read: its result could not be established within 1000 source rows.'); }
            return self::relational_select($input, min(1000, $window * 2));
        }
        return ['state' => 'succeeded', 'actions_used' => 1, 'result' => ['items' => array_slice($items, 0, $limit), 'limit' => $limit, 'offset' => $offset, 'has_more' => count($items) > $limit, 'sources' => $source_counts, 'scope' => 'Authorized source snapshots, maximum1000 rows/table and4MiB. Protected fields/rows are excluded before joins, predicates and aggregates.']];
    }

    private static function sql_expression(array $node, array $schemas): string
    {
        $kind = $node[0];
        if ($kind === 'literal') { return self::sql_literal($node[1]); }
        if ($kind === 'star') { return '*'; }
        if ($kind === 'column') {
            [$alias, $column] = self::sql_column($node, $schemas); return '`' . $alias . '`.`' . $column . '`';
        }
        if ($kind === 'function') { return $node[1] . '(' . implode(',', array_map(static function ($child) use ($schemas) { return self::sql_expression($child, $schemas); }, $node[2])) . ')'; }
        if ($kind === 'binary') { return '(' . self::sql_expression($node[2], $schemas) . ' ' . $node[1] . ' ' . self::sql_expression($node[3], $schemas) . ')'; }
        if ($kind === 'in') { return '(' . self::sql_expression($node[1], $schemas) . ' IN (' . implode(',', array_map(static function ($child) use ($schemas) { return self::sql_expression($child, $schemas); }, $node[2])) . '))'; }
        if ($kind === 'between') { return '(' . self::sql_expression($node[1], $schemas) . ' BETWEEN ' . self::sql_expression($node[2], $schemas) . ' AND ' . self::sql_expression($node[3], $schemas) . ')'; }
        throw new CliRefusal('unsupported_sql_syntax', 'Unsupported SQL expression');
    }

    /** Classify sensitive names without checking whether a hidden column exists. */
    private static function missing_column(string $name): void
    {
        if (Guard::private_key($name) || in_array(strtolower($name), ['user_pass', 'post_password', 'user_activation_key'], true)) {
            throw new CliRefusal('protected_sql_column', 'This field is protected. Omit it and use only public columns.');
        }
        throw new CliRefusal('unknown_sql_column', 'Column unavailable. Check wp db columns TABLE and the table alias.');
    }

    /** Resolve against all sources, including protected/ambiguous column rejection. */
    private static function sql_column(array $node, array $schemas): array
    {
        $matches = [];
        foreach ($schemas as $alias => $schema) {
            if ($node[1] !== null && strcasecmp($node[1], $alias) !== 0) { continue; }
            foreach ($schema['columns'] as $column) { if (strcasecmp($node[2], $column) === 0) { $matches[] = [$alias, $column]; } }
        }
        if (!$matches) { self::missing_column($node[2]); }
        if (count($matches) > 1) { throw new CliRefusal('ambiguous_sql_column', 'Qualify the column with its table alias.'); }
        return $matches[0];
    }

    /** Only typed integers/dates are invariant under PHP redaction and the64KB cell cap.
     * Text, JSON and serialized data must still be filtered AFTER database_value(). */
    private static function sql_source_expression(array $node, string $source, array $schemas, ?array &$structural = null): ?string
    {
        if ($node[0] === 'literal') { return self::sql_literal($node[1]); }
        if ($node[0] === 'column') {
            [$alias, $column] = self::sql_column($node, $schemas);
            if ($alias !== $source) { return null; }
            $type = $schemas[$alias]['types'][$column] ?? (preg_match('/^(ID|.*_id|.*_ID|count|parent|post_author|post_parent|term_group|user_id)$/D', $column) ? 'bigint' : 'text');
            $sql = '`' . $alias . '`.`' . $column . '`';
            if (preg_match('/^(?:tinyint|smallint|mediumint|int|integer|bigint)(?:\b|\()/i', $type)) { return 'CAST(' . $sql . (stripos($type, 'unsigned') !== false ? ' AS UNSIGNED)' : ' AS SIGNED)'); }
            // Core dates are known WordPress DATETIME fields, not arbitrary text.
            if (preg_match('/^(?:date|datetime|timestamp|time)(?:\(|$)/i', $type)
                || (empty($schemas[$alias]['custom']) && in_array($column, ['post_date', 'post_date_gmt', 'post_modified', 'comment_date', 'user_registered'], true))) { return 'CAST(' . $sql . ' AS CHAR)'; }
            if ($structural !== null && empty($schemas[$alias]['custom']) && in_array($column, ['post_type', 'post_status'], true)) {
                // Ordinary WP type/status keys are invariant. Always retain unexpected
                // encodings/oversized cells too, so PHP redaction still decides their match.
                $structural[] = '(OCTET_LENGTH(' . $sql . ') > 65536 OR CAST(' . $sql . ' AS CHAR) NOT REGEXP ' . self::sql_literal('^[a-zA-Z0-9_-]*$') . ')';
                return 'CAST(' . $sql . ' AS CHAR)';
            }
            return null;
        }
        if ($node[0] === 'function' || $node[0] === 'star') { return null; }
        if ($node[0] === 'binary') {
            $left = self::sql_source_expression($node[2], $source, $schemas, $structural); $right = self::sql_source_expression($node[3], $source, $schemas, $structural);
            return $left === null || $right === null ? null : '(' . $left . ' ' . $node[1] . ' ' . $right . ')';
        }
        if ($node[0] === 'in' || $node[0] === 'between') {
            $parts = []; foreach ($node[0] === 'in' ? array_merge([$node[1]], $node[2]) : array_slice($node, 1) as $child) { $part = self::sql_source_expression($child, $source, $schemas, $structural); if ($part === null) { return null; } $parts[] = $part; }
            return $node[0] === 'in' ? '(' . array_shift($parts) . ' IN (' . implode(',', $parts) . '))' : '(' . $parts[0] . ' BETWEEN ' . $parts[1] . ' AND ' . $parts[2] . ')';
        }
        return null;
    }

    /** Extract only necessary AND conditions. Never narrow one branch of a mixed OR. */
    private static function sql_source_filter(array $node, string $source, array $schemas): ?string
    {
        $structural = [];
        $sql = self::sql_source_expression($node, $source, $schemas, $structural);
        if ($sql !== null) { return $structural ? '(' . $sql . ' OR ' . implode(' OR ', array_unique($structural)) . ')' : $sql; }
        if ($node[0] !== 'binary' || $node[1] !== 'AND') { return null; }
        $parts = [];
        foreach ([$node[2], $node[3]] as $child) { $part = self::sql_source_filter($child, $source, $schemas); if ($part !== null) { $parts[] = $part; } }
        return $parts ? '(' . implode(' AND ', $parts) . ')' : null;
    }

    /** Reduce an equijoin to already authorized/redacted source IDs, never raw private values. */
    private static function sql_join_filter(array $node, string $source, array $schemas, array $snapshots): ?string
    {
        if ($node[0] === 'binary' && $node[1] === 'AND') {
            $parts = []; foreach ([$node[2], $node[3]] as $child) { $part = self::sql_join_filter($child, $source, $schemas, $snapshots); if ($part !== null) { $parts[] = $part; } }
            return $parts ? '(' . implode(' AND ', $parts) . ')' : null;
        }
        if ($node[0] !== 'binary' || $node[1] !== '=' || $node[2][0] !== 'column' || $node[3][0] !== 'column') { return null; }
        foreach ([[$node[2], $node[3]], [$node[3], $node[2]]] as [$current, $previous]) {
            [$alias, $column] = self::sql_column($previous, $schemas);
            if (!array_key_exists($alias, $snapshots)) { continue; }
            $sql = self::sql_source_expression($current, $source, $schemas);
            $prior = self::sql_source_expression($previous, $alias, $schemas);
            if ($sql === null || $prior === null || !preg_match('/ AS (?:SIGNED|UNSIGNED)\)$/D', $sql) || !preg_match('/ AS (?:SIGNED|UNSIGNED)\)$/D', $prior)) { continue; }
            $values = []; foreach ($snapshots[$alias] as $row) { if ($row[$column] !== null) { $literal = self::sql_literal($row[$column]); $values[] = 'CAST(' . $literal . (substr($prior, -12) === 'AS UNSIGNED)' ? ' AS UNSIGNED)' : ' AS SIGNED)'); } }
            return $values ? '(' . $sql . ' IN (' . implode(',', array_unique($values)) . '))' : '(1=0)';
        }
        return null;
    }

    private static function database_value($value)
    {
        if (!is_string($value) || !is_serialized($value)) { return Guard::public_data($value); }
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Existing WordPress data only; classes disabled and depth bounded, so no object callbacks can run.
        $decoded = @unserialize($value, ['allowed_classes' => false, 'max_depth' => 32]);
        return is_object($decoded) ? '[serialized object omitted]' : Guard::public_data($decoded);
    }

    private static function database_row_visible(string $table, array $row): bool
    {
        if ($table === 'options') { return !Guard::private_key($row['option_name']); }
        if (in_array($table, ['postmeta', 'commentmeta', 'usermeta'], true) && Guard::private_key($row['meta_key'])) { return false; }
        if ($table === 'posts' || $table === 'postmeta') {
            $id = (int) ($table === 'posts' ? $row['ID'] : $row['post_id']);
            $post = $id > 0 ? get_post($id) : null;
            return $post && Operations::can_read_post($post) && ($table === 'posts' || self::allows_meta($post, $row['meta_key']));
        }
        if ($table === 'comments') { return $row['comment_approved'] === '1' || current_user_can('edit_comment', (int) $row['comment_ID']); }
        if ($table === 'commentmeta') { return current_user_can('edit_comment', (int) $row['comment_id']); }
        if ($table === 'users' || $table === 'usermeta') { $id = (int) ($row['ID'] ?? $row['user_id']); return current_user_can('list_users') && (!is_multisite() || current_user_can('manage_network_users') || is_user_member_of_blog($id)); }
        foreach (['meta_key', 'option_name', 'setting_key', 'key_name'] as $key) { if (isset($row[$key]) && Guard::private_key((string) $row[$key])) { return false; } }
        return true;
    }

    /** Write SQL is an input facade for typed APIs: no arbitrary database statement is executed. */
    private static function database_write(string $name, array $plan, bool $preview): array
    {
        $where = []; foreach ($plan['where'] as $condition) { if ($condition['operator'] !== '=' || array_key_exists($condition['column'], $where)) { return Operations::error('single_record_required', 'Use one exact ID/key for a data change, or search-replace --dry-run for a bulk text change.'); } $where[$condition['column']] = $condition['value']; }
        $values = $plan['values'];
        if ($name === 'options') {
            if ($plan['type'] === 'INSERT') { if (array_diff(array_keys($values), ['option_name', 'option_value']) || !isset($values['option_name'], $values['option_value'])) { return Operations::error('unsupported_insert_columns'); } $key = $values['option_name']; $value = $values['option_value']; $verb = 'add'; }
            else { if (array_keys($where) !== ['option_name'] || ($plan['type'] === 'UPDATE' && array_keys($values) !== ['option_value'])) { return Operations::error('single_record_required'); } $key = $where['option_name']; $value = $values['option_value'] ?? ''; $verb = $plan['type'] === 'DELETE' ? 'delete' : 'update'; }
            if (!is_string($key) || !is_scalar($value)) { return Operations::error('invalid_input'); }
            return self::settings(['key' => 'option ' . $verb, 'positionals' => $verb === 'delete' ? [$key] : [$key, (string) $value], 'flags' => [], 'input_format' => 'plaintext'], $preview);
        }
        if ($name === 'posts') {
            $fields = ['post_title' => 'title', 'post_content' => 'content', 'post_excerpt' => 'excerpt', 'post_name' => 'slug', 'post_status' => 'status', 'post_type' => 'post_type']; $body = [];
            foreach ($values as $field => $value) { if (!isset($fields[$field]) || !is_scalar($value)) { return Operations::error('unsupported_write_column'); } $body[$fields[$field]] = (string) $value; }
            if ($plan['type'] === 'INSERT') {
                if (($body['status'] ?? 'draft') !== 'draft') { return Operations::error('create_a_draft_first', 'Create a draft, read its version, then request publication as a separate operation.'); }
                $body['post_type'] = $body['post_type'] ?? 'post'; $body['title'] = $body['title'] ?? ''; unset($body['status']);
                if (!in_array($body['post_type'], ['post', 'page'], true)) { return Operations::error('unsupported_post_type'); }
                if (!current_user_can($body['post_type'] === 'page' ? 'edit_pages' : 'edit_posts')) { return Operations::error('permission_denied'); }
                if ($preview) { return ['state' => 'pending_approval', 'actions_used' => 0, 'preview' => ['kind' => 'ability', 'title' => 'SQL: create draft', 'name' => self::WRITE, 'description' => 'Create the displayed draft.', 'risk' => 'publish', 'input' => wp_json_encode($body)]]; }
                return Operations::create_draft((object) $body);
            }
            if (array_keys($where) !== ['ID'] || !ctype_digit((string) $where['ID']) || !(int) $where['ID']) { return Operations::error('single_record_required'); }
            $id = (int) $where['ID']; $post = get_post($id);
            if (!$post || !current_user_can($plan['type'] === 'DELETE' ? 'delete_post' : 'edit_post', $id)) { return Operations::error('permission_denied'); }
            if (!in_array($post->post_type, ['post', 'page'], true)) { return Operations::unsupported_post_type($post->post_type); }
            if ($plan['type'] === 'DELETE') { return self::native(['key' => 'post delete', 'positionals' => [(string) $id], 'flags' => ['force' => true], 'cap' => 'delete_posts'], $preview); }
            if (isset($body['post_type'])) { return Operations::error('post_type_change_not_supported'); }
            $route = '/wp/v2/' . ($post->post_type === 'page' ? 'pages' : 'posts') . '/' . $id;
            $args = (object) ['method' => 'POST', 'route' => $route, 'body_json' => wp_json_encode($body)];
            return $preview ? Engines::rest_preview($args) : Engines::write_rest_route($args);
        }
        return Operations::error('typed_command_required', 'Use wp post meta, wp user, wp term or the owning plugin ability for this change. This SQL facade does not bypass those handlers.');
    }

    private static function unsafe_serialized_tree($value, int $depth = 0): bool
    {
        if ($depth > 32 || is_object($value)) { return true; }
        if (is_array($value)) { foreach ($value as $child) { if (self::unsafe_serialized_tree($child, $depth + 1)) { return true; } } } return false;
    }

    /** Replace values recursively, preserving serialized lengths and leaving credential fields/array keys unchanged. */
    private static function replace_value($value, string $old, string $new, int &$matches, array &$skips, int &$growth, int $depth = 0)
    {
        if ($depth > 32 || is_object($value)) { $skips['unsafe_value']++; return $value; }
        if (is_array($value)) { foreach ($value as $key => $child) { if (!is_string($key) || !Guard::private_key($key)) { $value[$key] = self::replace_value($child, $old, $new, $matches, $skips, $growth, $depth + 1); } } return $value; }
        if (!is_string($value)) { return $value; }
        if (is_serialized($value)) {
            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Classes disabled and object/deep trees rejected before any edit; never caller-created PHP objects.
            $decoded = @unserialize($value, ['allowed_classes' => false, 'max_depth' => 32]);
            if (($decoded === false && $value !== 'b:0;') || self::unsafe_serialized_tree($decoded)) { $skips['unsafe_value']++; return $value; }
            $next = self::replace_value($decoded, $old, $new, $matches, $skips, $growth, $depth + 1);
            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Preserves the existing WordPress serialized representation and byte lengths; object trees were rejected above.
            return $next === $decoded ? $value : serialize($next);
        }
        if (preg_match('/^\s*[\[{]/', $value)) {
            $decoded = json_decode($value, true, 32);
            if (is_array($decoded)) { $next = self::replace_value($decoded, $old, $new, $matches, $skips, $growth, $depth + 1); return $next === $decoded ? $value : wp_json_encode($next, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); }
        }
        $count = substr_count($value, $old); $needed = max(0, $count * (strlen($new) - strlen($old)));
        if ($needed > $growth) { $skips['output_limit']++; return $value; } $growth -= $needed;
        $next = str_replace($old, $new, $value); $matches += $count; return $next;
    }

    private static function search_replace(array $args, bool $preview): array
    {
        global $wpdb;
        [$old, $new] = $args['positionals']; $flags = $args['flags']; $dry = !empty($flags['dry-run']);
        if ($old === '') { return self::refusal('invalid_replacement', 'empty_search_text'); }
        if (strlen($old) > 2000) { return self::refusal('invalid_replacement', 'search_text_too_long'); }
        if (strlen($new) > 2000) { return self::refusal('invalid_replacement', 'replacement_text_too_long'); }
        foreach (['limit', 'after-id', 'expected-count'] as $field) { if (isset($flags[$field]) && (!ctype_digit($flags[$field]) || strlen($flags[$field]) > 10)) { return Operations::error('invalid_input'); } }
        $limit = (int) ($flags['limit'] ?? 100); $after = (int) ($flags['after-id'] ?? 0);
        if ($limit < 1 || $limit > 100) { return Operations::error('invalid_input', 'Replacement batches support 1–100 rows per table; follow returned cursors for more.'); }
        $definitions = self::database_tables(); $selected = array_slice($args['positionals'], 2); $tables = [];
        foreach ($selected as $custom) { $definitions = array_merge($definitions, self::database_tables($custom)); }
        foreach ($definitions as $name => $definition) { if ($definition['search'] && $definition['id'] !== '' && (!$selected || in_array($name, $selected, true) || in_array($definition['table'], $selected, true))) { $tables[$name] = $definition; } }
        foreach ($selected as $table) { if (!isset($tables[$table]) && !in_array($table, array_column($tables, 'table'), true)) { return Operations::error('unsupported_replacement_table', 'Choose the listed WordPress content/settings tables; credentials, users, caches, connection state and arbitrary plugin tables are excluded.'); } }
        if (isset($flags['skip-tables'])) {
            foreach (explode(',', $flags['skip-tables']) as $skip) {
                if (!isset($tables[$skip]) && !in_array($skip, array_column($tables, 'table'), true)) { return Operations::error('unsupported_replacement_table', 'Exclude only tables in the current selection.'); }
                foreach ($tables as $name => $schema) {
                    if ($skip === $name || $skip === $schema['table']) { unset($tables[$name]); }
                }
            }
        }
        $include = isset($flags['include-columns']) ? explode(',', $flags['include-columns']) : [];
        $exclude = isset($flags['skip-columns']) ? explode(',', $flags['skip-columns']) : ['guid'];
        foreach (array_merge($include, $exclude) as $field) { if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $field)) { return Operations::error('invalid_column'); } }
        $known = []; foreach ($tables as $schema) { $known = array_merge($known, $schema['search']); }
        if (array_diff($include, $known) || array_diff($exclude, array_merge($known, ['guid']))) { return Operations::error('unsupported_replacement_column'); }
        foreach ($tables as $name => $schema) { $fields = array_values(array_diff($include ? array_intersect($schema['search'], $include) : $schema['search'], $exclude)); if (!$fields) { unset($tables[$name]); } else { $tables[$name]['replacement_fields'] = $fields; } }
        if ($after > 0 && count($tables) > 1) { return Operations::error('one_table_per_cursor', 'Resume one returned table/cursor at a time; table IDs are not interchangeable.'); }
        $changes = []; $reports = []; $matches = 0; $skips = ['unsafe_value' => 0, 'output_limit' => 0]; $large = 0; $protected = 0; $unsupported_type = 0; $more = false; $budget = 0; $budget_stop = false;
        foreach ($tables as $name => $schema) {
            $fields = $schema['replacement_fields'];
            $select = []; foreach ($schema['columns'] as $field) { $select[] = in_array($field, $schema['search'], true) ? 'IF(OCTET_LENGTH(`' . $field . '`) > 65536, NULL, COALESCE(`' . $field . '`, \'\')) AS `' . $field . '`' : '`' . $field . '`'; }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Identifiers originate in fixed or inspected current-site schemas; cursor and limit are prepared. Never caller SQL.
            $rows = $wpdb->get_results($wpdb->prepare('SELECT ' . implode(', ', $select) . ' FROM `' . $schema['table'] . '` WHERE `' . $schema['id'] . '` > %d ORDER BY `' . $schema['id'] . '` LIMIT %d', $after, $limit + 1), ARRAY_A);
            if ($wpdb->last_error || !is_array($rows)) { return self::database_failure('replacement_scan', 'database_unavailable'); }
            $has_more = count($rows) > $limit; $more = $more || $has_more; $rows = array_slice($rows, 0, $limit); $table_matches = 0; $row_changes = 0; $last = $after; $processed = 0;
            foreach ($rows as $row) {
                $previous_cursor = $last; $last = (int) $row[$schema['id']]; $processed++;
                if (!self::database_row_visible($name, $row) || ($name === 'options' && !self::writable_option($row['option_name']))) { $protected++; continue; }
                if ($name === 'posts' || $name === 'postmeta') {
                    $post_id = (int) ($name === 'posts' ? $row['ID'] : $row['post_id']);
                    $post = get_post($post_id);
                    if ($post && !in_array($post->post_type, ['post', 'page', 'attachment'], true)) { $unsupported_type++; continue; }
                    if (!$post || !current_user_can('edit_post', $post_id)) { $protected++; continue; }
                }
                if (($name === 'comments' || $name === 'commentmeta') && !current_user_can('edit_comment', (int) ($row['comment_ID'] ?? $row['comment_id']))) { $protected++; continue; }
                if (in_array($name, ['terms', 'term_taxonomy'], true) && !current_user_can('manage_categories')) { $protected++; continue; }
                $set = []; $before = []; $row_matches = 0;
                foreach ($fields as $field) {
                    if ($row[$field] === null) { $large++; continue; }
                    $count = 0; $skip_before = $skips; $growth = max(0, 65536 - strlen($row[$field]));
                    $changed = self::replace_value($row[$field], $old, $new, $count, $skips, $growth);
                    if ($skips !== $skip_before) { continue; }
                    if (strlen($changed) > 65536) { $skips['output_limit']++; continue; }
                    if ($changed !== $row[$field]) { $set[$field] = $changed; $before[$field] = $row[$field]; $row_matches += $count; }
                }
                if ($set) {
                    $bytes = array_sum(array_map('strlen', $set)) + array_sum(array_map('strlen', $before));
                    if ($budget + $bytes > 4194304) { $last = $previous_cursor; $processed--; $has_more = true; $more = true; $budget_stop = true; break; }
                    $budget += $bytes; $table_matches += $row_matches;
                    $context = array_intersect_key($row, array_flip(['post_id', 'option_name', 'comment_id', 'term_id', 'taxonomy']));
                    $changes[] = ['schema' => $schema, 'kind' => $name, 'id' => (int) $row[$schema['id']], 'row' => $context, 'set' => $set, 'before' => $before]; $row_changes++;
                }
            }
            $matches += $table_matches; $reports[] = ['table' => $schema['table'], 'rows_scanned' => $processed, 'rows_with_changes' => $row_changes, 'replacements' => $table_matches, 'has_more' => $has_more, 'next_after_id' => $has_more ? $last : null];
            if ($budget_stop) { break; }
        }
        if (isset($flags['expected-count']) && (int) $flags['expected-count'] !== $matches) {
            $out = self::count_changed('replacement_count_changed', (int) $flags['expected-count'], $matches);
            $out['operation_diagnostics']['replacement_scan'] = [
                'protected_rows' => $protected, 'unsupported_post_type_rows' => $unsupported_type, 'oversize_values' => $large,
                'unsafe_values' => $skips['unsafe_value'], 'output_limit_values' => $skips['output_limit'], 'has_more' => $more,
            ];
            return $out;
        }
        $skipped = array_sum($skips);
        $result = ['dry_run' => $dry, 'replacements' => $matches, 'rows_with_changes' => count($changes), 'tables' => $reports, 'has_more' => $more, 'unscanned_tables' => array_slice(array_column($tables, 'table'), count($reports)),
            'values_skipped' => $skipped, 'skip_reasons' => 'Serialized objects, excessive depth or output expansion' , 'large_values_omitted' => $large, 'protected_rows_excluded' => $protected + $unsupported_type,
            'complete_for_eligible_values' => !$more && !$skipped && !$large, 'scope' => 'Eligible text values only; array keys, serialized objects, credential/access/cache/connection settings and unsupported post types are unchanged. Explicit custom tables use their inspected noncredential columns. GUIDs excluded by default. No save_post hooks; rebuild third-party indexes when needed.'];
        // The scan is already PHP-based and always reports counts. Never include raw customer text.
        if (!empty($flags['report-changed-only'])) {
            $result['tables'] = array_values(array_filter($reports, static function ($report) {
                return $report['rows_with_changes'] || $report['has_more'];
            }));
        }
        if ($dry || $preview || !empty($flags['verbose'])) {
            $result['locations'] = array_map(static function ($change) {
                return ['table' => $change['schema']['table'], 'id' => $change['id'], 'columns' => array_keys($change['set'])];
            }, array_slice($changes, 0, 20));
            $result['locations_truncated'] = count($changes) > 20;
        }
        if ($dry) { return ['state' => 'succeeded', 'actions_used' => 1, 'result' => $result]; }
        if ($preview) { return ['state' => 'pending_approval', 'actions_used' => 0, 'preview' => ['kind' => 'ability', 'title' => 'Search and replace', 'name' => self::WRITE,
            'description' => 'Apply this bounded replacement. A fresh scan runs at approval; expected-count can bind the earlier dry-run count.', 'risk' => 'publish', 'input' => wp_json_encode(['old' => $old, 'new' => $new, 'scan' => $result])]]; }
        if (!$changes) { return ['state' => 'succeeded', 'actions_used' => 1, 'result' => $result + ['rows_changed' => 0]]; }
        $changed_tables = []; foreach ($changes as $change) { $changed_tables[$change['schema']['table']] = $change['schema']; }
        foreach ($changed_tables as $schema) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live engine verification is required before an atomic replacement batch.
            $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS WHERE Name = %s', $schema['table']), ARRAY_A);
            if (!$status || strcasecmp($status['Engine'] ?? '', 'InnoDB') !== 0) { return Operations::error('transactional_tables_required', 'Dry-run is available, but applying this batch requires transactional InnoDB tables.'); }
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A bounded atomic replacement; no caller statement enters this transaction.
        if ($wpdb->query('START TRANSACTION') === false) { return Operations::error('database_unavailable'); }
        try {
            foreach ($changes as $change) {
                $set_sql = []; $compare = []; $parameters = [];
                foreach ($change['set'] as $field => $value) { $set_sql[] = '`' . $field . '` = %s'; $parameters[] = $value; }
                $parameters[] = $change['id'];
                foreach ($change['before'] as $field => $value) { $compare[] = 'BINARY `' . $field . '` = BINARY %s'; $parameters[] = $value; }
                $schema = $change['schema']; $sql = 'UPDATE `' . $schema['table'] . '` SET ' . implode(', ', $set_sql) . ' WHERE `' . $schema['id'] . '` = %d AND ' . implode(' AND ', $compare);
                Operations::$mutation_started = true;
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed or inspected current-site identifiers only; all replacement and comparison data are prepared, with compare-and-swap against the scanned row.
                if ($wpdb->query($wpdb->prepare($sql, $parameters)) !== 1) { throw new \RuntimeException('Replacement row changed or failed'); }
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Commit acknowledgement determines whether the batch can be reported successful.
            if ($wpdb->query('COMMIT') === false) { throw new \RuntimeException('Commit not confirmed'); }
        } catch (\Throwable $error) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Best-effort rollback; ambiguous storage never becomes a successful retryable result.
            $wpdb->query('ROLLBACK'); return self::native_unknown();
        }
        foreach ($changes as $change) {
            if ($change['kind'] === 'posts') { clean_post_cache($change['id']); }
            elseif ($change['kind'] === 'postmeta') { wp_cache_delete((int) $change['row']['post_id'], 'post_meta'); clean_post_cache((int) $change['row']['post_id']); }
            elseif ($change['kind'] === 'options') { wp_cache_delete($change['row']['option_name'], 'options'); wp_cache_delete('alloptions', 'options'); wp_cache_delete('notoptions', 'options'); }
            elseif ($change['kind'] === 'comments') { clean_comment_cache($change['id']); }
            elseif ($change['kind'] === 'commentmeta') { wp_cache_delete((int) $change['row']['comment_id'], 'comment_meta'); }
            elseif ($change['kind'] === 'terms') { clean_term_cache($change['id']); }
            elseif ($change['kind'] === 'term_taxonomy') { clean_term_cache((int) $change['row']['term_id'], $change['row']['taxonomy']); }
        }
        foreach ($changed_tables as $schema) { if (!empty($schema['custom'])) { wp_cache_flush(); break; } }
        return ['state' => 'succeeded', 'actions_used' => 1, 'result' => $result + ['rows_changed' => count($changes)]];
    }

    public const ACTIVATION_CHANGED = 'The software or its version changed since this request was prepared. Nothing was activated. Ask for a new preview before approving.';

    /** The preview shown in chat and WordPress must describe the same target that will run. */
    private static function activation(array $pending, bool $preview, array $target): ?array
    {
        $target['name'] = sanitize_text_field($target['name']);
        $input = wp_json_encode($target);
        if (!is_string($input) || !Registry::matches_approval_input($input)) {
            return ['state' => 'conflict', 'actions_used' => 0, 'error' => ['code' => 'content_changed', 'message' => self::ACTIVATION_CHANGED]];
        }
        if (!$preview) { return null; }
        $verb = $target['install'] ? 'Install and activate' : 'Activate';
        $pending['preview']['title'] = trim($verb . ' ' . ($target['name'] ?: $target['slug']) . ' ' . $target['version']);
        $pending['preview']['description'] = $target['type'] === 'theme'
            ? 'Switch the live website to this theme. Its code will run on the site.'
            : 'Turn on this plugin. Its code will run on the live website.';
        $pending['preview']['input'] = $input;
        return $pending;
    }

    /** Official repository administration uses WordPress upgraders and honors host filesystem/capability policy. */
    private static function administration(array $args, bool $preview): array
    {
        $key = $args['key']; $p = $args['positionals']; $f = $args['flags'];
        $ok = static function (array $data): array { return ['state' => 'succeeded', 'actions_used' => 1, 'result' => $data]; };
        $pending = ['state' => 'pending_approval', 'actions_used' => 0, 'preview' => ['kind' => 'ability', 'title' => 'WP-CLI: ' . $key,
            'name' => self::WRITE, 'description' => 'Apply the displayed WordPress software change.', 'risk' => 'publish', 'input' => wp_json_encode(['arguments' => $p, 'flags' => $f])]];
        require_once ABSPATH . 'wp-admin/includes/plugin.php'; require_once ABSPATH . 'wp-admin/includes/theme.php';
        require_once ABSPATH . 'wp-admin/includes/update.php'; require_once ABSPATH . 'wp-admin/includes/file.php';
        if ($key === 'maintenance-mode status') { return $ok(['core_active' => wp_is_maintenance_mode(), 'custom_maintenance_page' => file_exists(WP_CONTENT_DIR . '/maintenance.php'), 'scope' => 'Core maintenance state; third-party coming-soon settings are not inferred.']); }
        if ($key === 'plugin search') {
            require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
            foreach (['per-page' => 20, 'page' => 100] as $field => $max) { if (isset($f[$field]) && (!ctype_digit($f[$field]) || (int) $f[$field] < 1 || (int) $f[$field] > $max)) { return Operations::error('invalid_input'); } }
            $result = plugins_api('query_plugins', ['search' => $p[0], 'per_page' => (int) ($f['per-page'] ?? 20), 'page' => (int) ($f['page'] ?? 1), 'fields' => ['sections' => false, 'short_description' => true]]);
            if (is_wp_error($result)) { return Operations::error('repository_unavailable'); }
            $items = []; foreach ($result->plugins as $plugin) { $items[] = ['name' => $plugin['slug'], 'title' => wp_strip_all_tags($plugin['name']), 'version' => $plugin['version'], 'description' => wp_strip_all_tags($plugin['short_description'])]; }
            return $ok(['items' => $items, 'page' => (int) ($result->info['page'] ?? 1), 'total_pages' => (int) ($result->info['pages'] ?? 1)]);
        }
        if ($key === 'core verify-checksums') {
            $checksums = get_core_checksums(get_bloginfo('version'), get_locale());
            if (!$checksums || !is_array($checksums)) { return Operations::error('checksums_unavailable'); }
            $changed = []; $checked = 0;
            foreach ($checksums as $relative => $expected) {
                if (!is_string($relative) || strpos($relative, '..') !== false || strpos($relative, ':') !== false || $relative[0] === '/' || strpos($relative, 'wp-content/') === 0) { continue; }
                $checked++; if (!is_file(ABSPATH . $relative) || !hash_equals($expected, (string) md5_file(ABSPATH . $relative))) { $changed[] = $relative; }
            }
            return $ok(['verified' => !$changed, 'files_checked' => $checked, 'mismatches' => array_slice($changed, 0, 100), 'scope' => 'Official core-file checksums; custom wp-content files are excluded.']);
        }
        if ($key === 'core update-db') {
            if ($preview) { return $pending; }
            require_once ABSPATH . 'wp-admin/includes/upgrade.php'; Operations::$mutation_started = true; wp_upgrade();
            global $wp_db_version;
            return (int) get_option('db_version') === (int) $wp_db_version ? $ok(['database_version' => $wp_db_version, 'updated' => true]) : self::native_unknown();
        }
        if ($key === 'core check-update' || $key === 'core update') {
            wp_version_check([], true); $updates = get_core_updates();
            if (!is_array($updates) || !$updates) { return Operations::error('update_check_unavailable'); }
            $current = $updates[0];
            if ($key === 'core check-update') { return $ok(['current_version' => get_bloginfo('version'), 'available_version' => $current->current, 'update_available' => $current->response === 'upgrade']); }
            if ($current->response === 'latest') { return $ok(['version' => get_bloginfo('version'), 'up_to_date' => true]); }
            if ($current->response !== 'upgrade') { return Operations::error('unsupported_release_channel'); }
            foreach ((array) $current->packages as $package) { if ($package && !self::official_package($package)) { return Operations::error('unsupported_update_source'); } }
            if ($preview) { return $pending; }
            require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
            if (!WP_Filesystem()) { return Operations::error('filesystem_access_required', 'Use WordPress Updates to configure the filesystem access required by this host.'); }
            Operations::$mutation_started = true;
            $upgrader = new \Core_Upgrader(new \Automatic_Upgrader_Skin()); $saved = $upgrader->upgrade($current, ['attempt_rollback' => true]);
            return is_wp_error($saved) || !$saved ? self::native_unknown() : $ok(['version' => $saved, 'database_update' => 'Run wp core update-db next if WordPress requires it.']);
        }
        $theme = strpos($key, 'theme ') === 0; $install = substr($key, -8) === ' install';
        $slug = $p[0];
        if (!preg_match('/^[a-zA-Z0-9_.\/-]{1,191}$/D', $slug) || strpos($slug, '..') !== false || $slug[0] === '/') { return Operations::error('invalid_software_name'); }
        if (isset($f['exclude']) && in_array($slug, explode(',', $f['exclude']), true)) { return $ok(['skipped' => 'excluded']); }
        $activating = $key === 'plugin activate' || $key === 'theme activate' || ($install && !empty($f['activate']));
        if ($activating) {
            // An administrator or auto-update may have replaced the files since the owner opened the preview.
            if ($theme) { wp_clean_themes_cache(false); } else { wp_clean_plugins_cache(false); }
        }
        $file = null; $object = null;
        if ($theme) { $object = wp_get_theme($slug); if (!$install && !$object->exists()) { return Operations::error('theme_not_found'); } }
        else {
            foreach (get_plugins() as $entry => $metadata) { if ($slug === $entry || $slug === (strpos($entry, '/') !== false ? dirname($entry) : basename($entry, '.php'))) { $file = $entry; $object = $metadata; break; } }
            if (!$install && !$file) { return Operations::error('plugin_not_found'); }
            if ($file && strpos($file, basename(untrailingslashit(WPAICG_PLUGIN_DIR)) . '/') === 0 && !self::NATIVE[$key][0]) { return Operations::error('active_connection_plugin', 'Disconnect website management and use WordPress to change AI Puffer itself.'); }
        }
        if (!$theme && strpos($key, 'plugin auto-updates ') === 0) {
            if (is_multisite() && !current_user_can('manage_network_plugins')) { return Operations::error('permission_denied'); }
            $enabled = (array) get_site_option('auto_update_plugins', []);
            if (isset($f['enabled-only'], $f['disabled-only'])) { return Operations::error('invalid_input'); }
            if ((isset($f['enabled-only']) && !in_array($file, $enabled, true)) || (isset($f['disabled-only']) && in_array($file, $enabled, true))) {
                return $ok(['items' => [], 'matched' => false]);
            }
            if ($key === 'plugin auto-updates status') { return $ok(['name' => dirname($file) === '.' ? basename($file, '.php') : dirname($file), 'file' => $file, 'enabled' => in_array($file, $enabled, true)]); }
            if ($preview) { return $pending; } Operations::$mutation_started = true;
            $enabled = array_values(array_diff($enabled, [$file])); if ($key === 'plugin auto-updates enable') { $enabled[] = $file; }
            update_site_option('auto_update_plugins', $enabled);
            return (array) get_site_option('auto_update_plugins', []) === $enabled ? $ok(['file' => $file, 'enabled' => $key === 'plugin auto-updates enable']) : self::native_unknown();
        }
        if ($key === 'plugin verify-checksums') {
            $repo_slug = strpos($file, '/') !== false ? dirname($file) : basename($file, '.php');
            $response = wp_remote_get(add_query_arg(['slug' => $repo_slug, 'version' => $object['Version']], 'https://downloads.wordpress.org/plugin-checksums/' . rawurlencode($repo_slug) . '/' . rawurlencode($object['Version']) . '.json'), ['timeout' => 10]);
            if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) { return Operations::error('checksums_unavailable', 'This installed version has no published WordPress.org checksums.'); }
            $body = json_decode(wp_remote_retrieve_body($response), true); if (!is_array($body['files'] ?? null)) { return Operations::error('checksums_unavailable'); }
            $base = strpos($file, '/') !== false ? WP_PLUGIN_DIR . '/' . dirname($file) . '/' : WP_PLUGIN_DIR . '/'; $changed = []; $count = 0;
            foreach ($body['files'] as $relative => $hashes) { if (strpos($relative, '..') !== false || strpos($relative, ':') !== false || $relative[0] === '/') { continue; } $count++; if (!is_file($base . $relative) || !in_array(md5_file($base . $relative), (array) ($hashes['md5'] ?? []), true)) { $changed[] = $relative; } }
            return $ok(['name' => $repo_slug, 'verified' => !$changed && $count > 0, 'files_checked' => $count, 'mismatches' => array_slice($changed, 0, 100)]);
        }
        if ($key === 'plugin activate' || $key === 'plugin deactivate') {
            if (is_plugin_active_for_network($file)) { return Operations::error('network_managed_plugin'); }
            if ($activating) {
                $review = self::activation($pending, $preview, ['type' => 'plugin', 'install' => false, 'slug' => $slug,
                    'file' => $file, 'name' => $object['Name'], 'version' => $object['Version']]);
                if ($review) { return $review; }
            } elseif ($preview) { return $pending; }
            Operations::$mutation_started = true;
            $result = $key === 'plugin activate' ? activate_plugin($file) : deactivate_plugins($file, false, false);
            return !is_wp_error($result) && is_plugin_active($file) === ($key === 'plugin activate') ? $ok(['file' => $file, 'active' => is_plugin_active($file)]) : self::native_unknown();
        }
        if ($key === 'plugin uninstall') {
            if (is_plugin_active_for_network($file)) { return Operations::error('network_managed_plugin'); }
            if (is_plugin_active($file) && (empty($f['deactivate']) || !current_user_can('activate_plugins'))) { return Operations::error('deactivate_first'); }
            if ($preview) { return $pending; }
            if (empty($f['skip-delete']) && !WP_Filesystem()) { return Operations::error('filesystem_access_required'); }
            Operations::$mutation_started = true;
            if (is_plugin_active($file)) { deactivate_plugins($file); }
            if (!empty($f['skip-delete'])) { uninstall_plugin($file); return $ok(['file' => $file, 'uninstalled' => true, 'files_kept' => true]); }
            $deleted = delete_plugins([$file]); wp_clean_plugins_cache();
            return !is_wp_error($deleted) && !isset(get_plugins()[$file]) ? $ok(['file' => $file, 'deleted' => true]) : self::native_unknown();
        }
        if ($key === 'theme activate') {
            if ($object->errors() || !$object->is_allowed()) { return Operations::error('theme_unavailable'); }
            $parent = $object->parent();
            $review = self::activation($pending, $preview, ['type' => 'theme', 'install' => false, 'slug' => $slug,
                'name' => $object->get('Name'), 'version' => $object->get('Version'),
                'parent' => $parent ? $parent->get_stylesheet() : '', 'parent_version' => $parent ? $parent->get('Version') : '']);
            if ($review) { return $review; }
            Operations::$mutation_started = true; switch_theme($slug);
            return get_stylesheet() === $slug ? $ok(['name' => $slug, 'active' => true]) : self::native_unknown();
        }
        if ($key === 'theme delete') {
            if (in_array($slug, [get_stylesheet(), get_template()], true)) { return Operations::error('active_theme_in_use'); }
            if ($preview) { return $pending; } if (!WP_Filesystem()) { return Operations::error('filesystem_access_required'); }
            Operations::$mutation_started = true; $deleted = delete_theme($slug); wp_clean_themes_cache();
            return !is_wp_error($deleted) && !wp_get_theme($slug)->exists() ? $ok(['name' => $slug, 'deleted' => true]) : self::native_unknown();
        }
        if ($install) {
            if (!preg_match('/^[a-z0-9-]+$/D', $slug) || ($theme ? $object->exists() : $file !== null)) { return Operations::error('invalid_or_installed_software'); }
            if (!empty($f['activate']) && !current_user_can($theme ? 'switch_themes' : 'activate_plugins')) { return Operations::error('permission_denied'); }
            require_once ABSPATH . 'wp-admin/includes/' . ($theme ? 'theme-install.php' : 'plugin-install.php');
            $info = $theme ? themes_api('theme_information', ['slug' => $slug, 'fields' => ['versions' => true]]) : plugins_api('plugin_information', ['slug' => $slug, 'fields' => ['versions' => true]]);
            if (is_wp_error($info)) { return Operations::error('repository_unavailable'); }
            $package = isset($f['version']) ? ($info->versions[$f['version']] ?? '') : ($info->download_link ?? '');
            if (!$package || !self::official_package($package)) { return Operations::error('unsupported_release_or_source'); }
            if ($activating) {
                $version = (string) ($f['version'] ?? $info->version ?? '');
                if ($version === '') { return Operations::error('repository_unavailable'); }
                $review = self::activation($pending, $preview, ['type' => $theme ? 'theme' : 'plugin', 'install' => true,
                    'slug' => $slug, 'name' => (string) ($info->name ?? $slug), 'version' => $version]);
                if ($review) { return $review; }
            } elseif ($preview) { return $pending; }
            require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php'; if (!WP_Filesystem()) { return Operations::error('filesystem_access_required'); }
            Operations::$mutation_started = true; $upgrader = $theme ? new \Theme_Upgrader(new \Automatic_Upgrader_Skin()) : new \Plugin_Upgrader(new \Automatic_Upgrader_Skin());
            $installed = $upgrader->install($package); if (is_wp_error($installed) || !$installed) { return self::native_unknown(); }
            $installed_name = $theme ? $slug : $upgrader->plugin_info(); wp_clean_plugins_cache(); wp_clean_themes_cache();
            if ($theme ? !wp_get_theme($slug)->exists() : (!is_string($installed_name) || !isset(get_plugins()[$installed_name]))) { return self::native_unknown(); }
            if ($activating) {
                // Installation already changed the site. Never claim an untouched site or run a different build.
                $actual = $theme ? wp_get_theme($slug)->get('Version') : get_plugins()[$installed_name]['Version'];
                if ($actual !== $version || (!$theme && dirname($installed_name) !== $slug && $installed_name !== $slug . '.php')) { return self::native_unknown(); }
                if ($theme) { switch_theme($slug); if (get_stylesheet() !== $slug) { return self::native_unknown(); } }
                else { $activated = activate_plugin($installed_name); if (is_wp_error($activated) || !is_plugin_active($installed_name)) { return self::native_unknown(); } }
            }
            return $ok(['name' => $installed_name, 'installed' => true, 'active' => $theme ? get_stylesheet() === $slug : is_plugin_active($installed_name)]);
        }
        // Update only the selected installed item. Package hosts are checked before entering WordPress's upgrader.
        if ($theme) { wp_update_themes(); $state = get_site_transient('update_themes'); $update = $state->response[$slug] ?? null; }
        else { wp_update_plugins(); $state = get_site_transient('update_plugins'); $update = $state->response[$file] ?? null; }
        if (!$update) { return $ok(['name' => $slug, 'up_to_date' => true]); }
        $package = $theme ? ($update['package'] ?? '') : ($update->package ?? '');
        if (!$package || !self::official_package($package)) { return Operations::error('unsupported_update_source', 'This command supports official WordPress.org packages. Use the vendor’s normal updater for private packages.'); }
        if ($preview) { return $pending; } require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php'; if (!WP_Filesystem()) { return Operations::error('filesystem_access_required'); }
        $was_active = !$theme && is_plugin_active($file);
        $was_network_active = !$theme && is_plugin_active_for_network($file);
        Operations::$mutation_started = true; $upgrader = $theme ? new \Theme_Upgrader(new \Automatic_Upgrader_Skin()) : new \Plugin_Upgrader(new \Automatic_Upgrader_Skin());
        // The single-plugin browser updater silently deactivates the plugin and expects a later browser reactivation.
        // WordPress's bulk path preserves activation, including network activation; pass only the selected plugin.
        $upgraded = $theme ? $upgrader->upgrade($slug) : $upgrader->bulk_upgrade([$file]);
        if (!$theme) { $upgraded = is_array($upgraded) ? ($upgraded[$file] ?? false) : false; }
        wp_clean_plugins_cache(); wp_clean_themes_cache();
        $expected = $theme ? ($update['new_version'] ?? '') : ($update->new_version ?? '');
        $version = $theme ? wp_get_theme($slug)->get('Version') : (get_plugins()[$file]['Version'] ?? '');
        $activation_preserved = $theme || (is_plugin_active($file) === $was_active && is_plugin_active_for_network($file) === $was_network_active);
        if (is_wp_error($upgraded) || !$upgraded || !$expected || $version !== $expected || !$activation_preserved) { return self::native_unknown(); }
        $result = ['name' => $slug, 'updated' => true, 'version' => $version];
        if (!$theme) { $result['active'] = $was_active; $result['network_active'] = $was_network_active; }
        return $ok($result);
    }

    private static function official_package(string $url): bool
    {
        $parts = wp_parse_url($url);
        return is_array($parts) && ($parts['scheme'] ?? '') === 'https' && in_array(strtolower($parts['host'] ?? ''), ['downloads.wordpress.org', 'wordpress.org'], true)
            && empty($parts['user']) && empty($parts['pass']) && empty($parts['port']);
    }

    /** LiteSpeed uses the path as the cache tag. Never widen an invalid target to a full purge. */
    private static function purge_url(string $url): bool
    {
        if (strlen($url) > 2048 || !filter_var($url, FILTER_VALIDATE_URL) || preg_match('~[?#\\\\<>]|%(?:00|0a|0d|2f|5c|2e)~i', $url)) { return false; }
        $site = wp_parse_url(home_url('/'));
        $parts = wp_parse_url($url);
        if (!$site || !$parts || isset($parts['user']) || isset($parts['pass'])
            || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || $parts['scheme'] !== $site['scheme'] || strtolower($parts['host'] ?? '') !== strtolower($site['host'])
            || ($parts['port'] ?? null) !== ($site['port'] ?? null)) { return false; }
        $path = $parts['path'] ?? '/';
        return strpos($path, $site['path'] ?? '/') === 0 && !preg_match('~/(?:\.{1,2}(?:/|$)|/)~', $path);
    }

    /** Cache/maintenance commands call the installed software's APIs, never shell processes. */
    private static function maintenance(array $args, bool $preview): array
    {
        global $wp_rewrite;
        $key = $args['key']; $p = $args['positionals']; $f = $args['flags'];
        $ok = static function (array $data): array { return ['state' => 'succeeded', 'actions_used' => 1, 'result' => $data]; };
        $pending = ['state' => 'pending_approval', 'actions_used' => 0, 'preview' => ['kind' => 'ability', 'title' => 'WP-CLI: ' . $key,
            'name' => self::WRITE, 'description' => 'Run the displayed maintenance command.', 'risk' => 'publish', 'input' => wp_json_encode(['arguments' => $p, 'flags' => $f])]];
        if ($key === 'cache type') { return $ok(['object_cache' => wp_using_ext_object_cache() ? 'external' : 'default', 'drop_in' => file_exists(WP_CONTENT_DIR . '/object-cache.php')]); }
        if ($key === 'cron test') {
            // An unmatched random cron key lets wp-cron.php answer without executing pending callbacks or changing its lock.
            $response = wp_remote_post(add_query_arg('doing_wp_cron', 'aipuffer-probe-' . wp_generate_uuid4(), site_url('wp-cron.php')), ['timeout' => 8, 'redirection' => 0]);
            if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) { return Operations::error('cron_loopback_unavailable', 'WordPress could not confirm its cron HTTP endpoint. No scheduled jobs were requested.'); }
            return $ok(['http_status' => 200, 'automatic_spawning_disabled' => defined('DISABLE_WP_CRON') && DISABLE_WP_CRON, 'alternate_cron' => defined('ALTERNATE_WP_CRON') && ALTERNATE_WP_CRON,
                'callbacks_executed' => false, 'scope' => 'HTTP reachability only; this does not prove a system scheduler or individual callback is working.']);
        }
        if ($key === 'cron event list' || $key === 'cron event run' || $key === 'cron event delete') {
            $selected = $f['hook'] ?? ($p[0] ?? null); $events = [];
            if ($selected !== null && !preg_match('/^[a-zA-Z0-9_.:\\-]{1,191}$/D', $selected)) { return Operations::error('invalid_cron_hook'); }
            foreach (_get_cron_array() ?: [] as $timestamp => $hooks) {
                foreach ($hooks as $hook => $instances) { if ($selected !== null && $hook !== $selected) { continue; }
                    foreach ($instances as $event) { $events[] = ['hook' => $hook, 'timestamp' => (int) $timestamp, 'schedule' => $event['schedule'], 'interval' => (int) ($event['interval'] ?? 0), 'args' => $event['args']]; if (count($events) > 100) { break 3; } }
                }
            }
            if ($key === 'cron event list') { $items = array_slice($events, 0, 100); foreach ($items as &$listed) { $listed['argument_count'] = count($listed['args']); unset($listed['args']); } unset($listed); return $ok(['items' => $items, 'limit' => 100, 'has_more' => count($events) > 100]); }
            if (Guard::private_key($selected) || strpos($selected, 'aipkit_') === 0) { return Operations::error('connection_cron_protected'); }
            if (isset($f['exclude']) && in_array($selected, explode(',', $f['exclude']), true)) { return $ok(['skipped' => 'excluded']); }
            if (!$events) { return Operations::error('cron_event_not_found'); }
            if (isset($f['due-now'])) {
                $now = time();
                $events = array_values(array_filter($events, static function ($event) use ($now) { return $event['timestamp'] <= $now; }));
                if (!$events) { return $ok(['skipped' => 'not_due']); }
            }
            if (count($events) > 100) { return Operations::error('too_many_events', 'Manage this unusually large hook through WordPress.'); }
            if ($key === 'cron event run' && has_action($selected) === false) { return Operations::error('cron_callback_not_registered'); }
            if ($preview) { return $pending; }
            Operations::$mutation_started = true;
            if ($key === 'cron event delete' && isset($f['due-now'])) {
                foreach ($events as $event) {
                    $deleted = wp_unschedule_event($event['timestamp'], $selected, $event['args'], true);
                    if (!$deleted || is_wp_error($deleted)) { return self::native_unknown(); }
                }
                return $ok(['hook' => $selected, 'events_removed' => count($events)]);
            }
            if ($key === 'cron event delete') { $deleted = wp_unschedule_hook($selected, true); return is_wp_error($deleted) || $deleted === false ? self::native_unknown() : $ok(['hook' => $selected, 'events_removed' => $deleted]); }
            $event = $events[0];
            if ($event['schedule']) {
                // Core's rescheduler uses now+interval for a future event, which can collide with that event itself.
                $scheduled = $event['timestamp'] > time() && $event['interval'] > 0
                    ? wp_schedule_event($event['timestamp'] + $event['interval'], $event['schedule'], $selected, $event['args'], true)
                    : wp_reschedule_event($event['timestamp'], $event['schedule'], $selected, $event['args'], true);
                if (is_wp_error($scheduled) || !$scheduled) { return self::native_unknown(); }
            }
            $removed = wp_unschedule_event($event['timestamp'], $selected, $event['args'], true);
            if (is_wp_error($removed) || !$removed) { return self::native_unknown(); }
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Explicit administrator command executes one existing WordPress cron hook, not a new plugin hook.
            do_action_ref_array($selected, $event['args']);
            return $ok(['hook' => $selected, 'events_executed' => 1, 'remaining_instances' => max(0, count($events) - 1), 'recurring_rescheduled' => (bool) $event['schedule']]);
        }
        if (strpos($key, 'rewrite ') === 0) {
            if ($key === 'rewrite list') {
                $items = []; foreach ($wp_rewrite->rewrite_rules() ?: [] as $match => $query) { if (isset($f['match']) && @preg_match('#^' . str_replace('#', '\#', $match) . '#', $f['match']) !== 1) { continue; } $items[] = ['match' => $match, 'query' => $query]; if (count($items) === 100) { break; } }
                return $ok(['items' => $items, 'limit' => 100]);
            }
            if ($key === 'rewrite structure') {
                $structure = $p[0];
                if (strlen($structure) > 300 || !preg_match('#^/[a-zA-Z0-9_/%.-]+/$#D', $structure)) { return Operations::error('invalid_permalink_structure'); }
                preg_match_all('/%([^%]+)%/', $structure, $tags);
                if (!$tags[1] || array_diff($tags[1], ['year', 'monthnum', 'day', 'hour', 'minute', 'second', 'post_id', 'postname', 'category', 'author'])) { return Operations::error('invalid_permalink_tag'); }
                foreach ($f as $base) { if (!preg_match('#^[a-zA-Z0-9_/-]{1,150}$#D', $base) || strpos($base, '..') !== false) { return Operations::error('invalid_taxonomy_base'); } }
            }
            if ($preview) { return $pending; }
            Operations::$mutation_started = true;
            if ($key === 'rewrite structure') { $wp_rewrite->set_permalink_structure($p[0]); if (isset($f['category-base'])) { $wp_rewrite->set_category_base($f['category-base']); } if (isset($f['tag-base'])) { $wp_rewrite->set_tag_base($f['tag-base']); } }
            $wp_rewrite->flush_rules(false);
            if ($key === 'rewrite structure' && (get_option('permalink_structure') !== $p[0]
                || (isset($f['category-base']) && get_option('category_base') !== $f['category-base'])
                || (isset($f['tag-base']) && get_option('tag_base') !== $f['tag-base']))) { return self::native_unknown(); }
            return $ok(['permalink_structure' => get_option('permalink_structure'), 'server_files_written' => false, 'scope' => 'WordPress rewrite rules; host-level routing is unchanged.']);
        }
        if ($key === 'litespeed-purge' && $p && $p !== ['all']) {
            if (count($p) !== 2 || $p[0] !== 'url' || !self::purge_url($p[1])) {
                throw new CliRefusal('invalid_command_arguments', 'Use all for a full purge or url followed by one absolute URL on this site without a query or fragment. Keep the requested scope.');
            }
            if (!defined('LSCWP_V') || has_action('litespeed_purge_url') === false) {
                return Operations::error('cache_plugin_unavailable', 'The LiteSpeed URL purge API is unavailable. Do not clear the full cache.');
            }
            if ($preview) { return $pending; }
            Operations::$mutation_started = true;
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Public LiteSpeed URL purge hook.
            do_action('litespeed_purge_url', $p[1]);
            return $ok(['requested' => ['litespeed-purge url'], 'scope' => 'One URL purge requested. External cache delivery is unverified.']);
        }
        $adapters = [
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Public LiteSpeed cache purge hook belongs to that plugin.
            'litespeed-purge' => ['available' => defined('LSCWP_V') && has_action('litespeed_purge_all') !== false, 'call' => static function () { do_action('litespeed_purge_all'); }],
            'elementor flush-css' => ['available' => class_exists('Elementor\\Plugin') && isset(\Elementor\Plugin::$instance->files_manager), 'call' => static function () { \Elementor\Plugin::$instance->files_manager->clear_cache(); }],
            'rocket clean' => ['available' => function_exists('rocket_clean_domain'), 'call' => static function () { return rocket_clean_domain(); }],
            'sg purge' => ['available' => function_exists('sg_cachepress_purge_cache'), 'call' => static function () { return sg_cachepress_purge_cache(); }],
            'super-cache flush' => ['available' => function_exists('wp_cache_clear_cache'), 'call' => static function () { return wp_cache_clear_cache(); }],
            'w3-total-cache flush' => ['available' => function_exists('w3tc_flush_all'), 'call' => static function () { return w3tc_flush_all(); }],
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Public Breeze cache purge hook belongs to that plugin.
            'breeze purge' => ['available' => class_exists('Breeze_PurgeCache') && has_action('breeze_clear_all_cache') !== false, 'call' => static function () { do_action('breeze_clear_all_cache'); }],
        ];
        $adapters['elementor flush_css'] = $adapters['elementor flush-css'];
        if ($key === 'cache flush' || $key === 'cache purge') {
            if ($preview) { return $pending; }
            Operations::$mutation_started = true;
            if (!wp_cache_flush()) { return self::native_unknown(); }
            $requested = ['wordpress-object-cache'];
            if ($key === 'cache purge') { foreach ($adapters as $name => $adapter) { if ($name === 'elementor flush_css' || !$adapter['available']) { continue; } if ($adapter['call']() === false) { return self::native_unknown(); } $requested[] = $name; } }
            return $ok(['requested' => $requested, 'scope' => 'Installed local cache APIs only. External CDN caches are not verified.']);
        }
        if (!isset($adapters[$key]) || !$adapters[$key]['available']) { return Operations::error('cache_plugin_unavailable', 'The required cache plugin and its purge API are not active on this site.'); }
        if ($preview) { return $pending; }
        Operations::$mutation_started = true;
        return $adapters[$key]['call']() === false ? self::native_unknown() : $ok(['requested' => [$key], 'scope' => 'The installed plugin purge API was invoked; external cache delivery is not verified.']);
    }

    /** User management never returns passwords, sessions, credential metadata or generated login credentials. */
    private static function users(array $args, bool $preview): array
    {
        $key = $args['key']; $p = $args['positionals']; $f = $args['flags']; $write = !self::NATIVE[$key][0];
        $actor = wp_get_current_user();
        $ok = static function (array $value): array { return ['state' => 'succeeded', 'actions_used' => 1, 'result' => $value]; };
        $pending = ['state' => 'pending_approval', 'actions_used' => 0, 'preview' => ['kind' => 'ability', 'title' => 'WP-CLI: ' . $key,
            'name' => self::WRITE, 'description' => 'Apply the displayed user or role change.', 'risk' => 'publish', 'input' => wp_json_encode(['arguments' => $p, 'flags' => $f])]];
        $user_data = static function (\WP_User $u): array { return ['id' => $u->ID, 'login' => $u->user_login, 'email' => $u->user_email, 'display_name' => $u->display_name, 'roles' => array_values($u->roles), 'registered' => $u->user_registered]; };
        $can_grant = static function (array $caps) use ($actor): bool {
            foreach ($caps as $cap => $grant) { if ($grant && empty($actor->allcaps[$cap])) { return false; } } return true;
        };
        if ($key === 'role list') {
            $items = []; foreach (wp_roles()->roles as $slug => $definition) { $items[] = ['name' => $slug, 'label' => $definition['name'], 'capability_count' => count(array_filter($definition['capabilities']))]; }
            return $ok(['items' => $items]);
        }
        if ($key === 'user list') {
            $query = ['number' => 100, 'offset' => 0, 'orderby' => 'ID', 'order' => 'ASC'];
            foreach (['number', 'offset'] as $field) {
                if (isset($f[$field])) { if (!ctype_digit($f[$field]) || (int) $f[$field] > ($field === 'number' ? 100 : 100000) || ($field === 'number' && (int) $f[$field] < 1)) { return Operations::error('invalid_input'); } $query[$field] = (int) $f[$field]; }
            }
            foreach (['role', 'search'] as $field) { if (isset($f[$field])) { $query[$field] = $f[$field]; } }
            $found = new \WP_User_Query($query);
            return $ok(['items' => array_map($user_data, $found->get_results()), 'total' => (int) $found->get_total(), 'offset' => $query['offset'], 'limit' => $query['number']]);
        }
        if (strpos($key, 'role ') === 0 || strpos($key, 'cap ') === 0) {
            $slug = $p[0]; if (sanitize_key($slug) !== $slug || $slug === '') { return Operations::error('invalid_role'); }
            $role = get_role($slug);
            if ($key === 'cap list') {
                if (!$role) { return Operations::error('role_not_found'); }
                $items = []; foreach ($role->capabilities as $cap => $grant) { $items[] = ['name' => $cap, 'grant' => (bool) $grant]; } return $ok(['items' => $items]);
            }
            if ($key !== 'role create' && !$role) { return Operations::error('role_not_found'); }
            if ($key === 'role create') {
                if ($role) { return Operations::error('role_already_exists'); }
                $copy = isset($f['clone']) ? get_role($f['clone']) : null;
                if (isset($f['clone']) && !$copy) { return Operations::error('role_not_found'); }
                $caps = $copy ? $copy->capabilities : [];
                if (!$can_grant($caps)) { return Operations::error('permission_denied'); }
                if ($preview) { return $pending; }
                Operations::$mutation_started = true; $created = add_role($slug, sanitize_text_field($p[1] ?? $slug), $caps);
                $saved = get_option(wp_roles()->role_key, []);
                return $created && isset($saved[$slug]) && $saved[$slug]['capabilities'] === $caps ? $ok(['name' => $slug, 'created' => true]) : self::native_unknown();
            }
            // A connected administrator must not remove their own access while this change is being recorded.
            if (in_array($slug, $actor->roles, true) && in_array($key, ['role delete', 'cap remove', 'cap add'], true)) { return Operations::error('connected_role_in_use', 'Use another administrator connection to change the connected role.'); }
            if ($key === 'role delete' && $slug === 'administrator') { return Operations::error('administrator_role_required'); }
            if ($key === 'role reset') {
                if (!in_array($slug, ['administrator', 'editor', 'author', 'contributor', 'subscriber'], true)) { return Operations::error('no_default_for_custom_role'); }
                require_once ABSPATH . 'wp-admin/includes/schema.php';
                global $wp_roles; $original = $wp_roles;
                try { $wp_roles = clone wp_roles(); $wp_roles->use_db = false; $wp_roles->roles = []; $wp_roles->role_objects = []; $wp_roles->role_names = []; populate_roles(); $caps = $wp_roles->roles[$slug]['capabilities']; }
                finally { $wp_roles = $original; }
                if (!$can_grant($caps)) { return Operations::error('permission_denied'); }
            } elseif ($key === 'cap add' || $key === 'cap remove') {
                if (isset($f['grant']) && !in_array($f['grant'], ['true', 'false', '1', '0'], true)) { return Operations::error('invalid_input'); }
                $grant = !isset($f['grant']) || in_array($f['grant'], ['true', '1'], true); $caps = $role->capabilities;
                foreach (array_slice($p, 1) as $cap) {
                    if (sanitize_key($cap) !== $cap || $cap === '') { return Operations::error('invalid_capability'); }
                    if ($key === 'cap add') { if ($grant && empty($actor->allcaps[$cap])) { return Operations::error('permission_denied'); } $caps[$cap] = $grant; }
                    else { unset($caps[$cap]); }
                }
            }
            if ($preview) { return $pending; }
            Operations::$mutation_started = true;
            if ($key === 'role delete') { remove_role($slug); $saved = get_option(wp_roles()->role_key, []); return !isset($saved[$slug]) ? $ok(['name' => $slug, 'deleted' => true]) : self::native_unknown(); }
            $roles = wp_roles()->roles; $roles[$slug]['capabilities'] = $caps;
            update_option(wp_roles()->role_key, $roles);
            $saved = get_option(wp_roles()->role_key, []); wp_roles()->for_site();
            return ($saved[$slug]['capabilities'] ?? null) === $caps ? $ok(['name' => $slug, 'updated' => true]) : self::native_unknown();
        }
        if ($key === 'user create' || $key === 'user update') {
            foreach (['rich_editing', 'syntax_highlighting', 'comment_shortcuts', 'show_admin_bar_front'] as $pref) {
                if (isset($f[$pref]) && !in_array($f[$pref], ['true', 'false'], true)) { return Operations::error('invalid_input'); }
            }
            if (isset($f['user_nicename']) && ($f['user_nicename'] === '' || strlen($f['user_nicename']) > 50 || sanitize_title($f['user_nicename']) !== $f['user_nicename'])) { return Operations::error('invalid_input'); }
            if (isset($f['locale']) && !in_array($f['locale'], array_merge(['en_US'], get_available_languages()), true)) { return Operations::error('invalid_input'); }
            if (isset($f['admin_color']) && !in_array($f['admin_color'], ['fresh', 'light', 'modern', 'blue', 'coffee', 'ectoplasm', 'midnight', 'ocean', 'sunrise'], true)) { return Operations::error('invalid_input'); }
        }
        if ($key === 'user create') {
            if (isset($f['user_url'])) {
                $f['user_url'] = esc_url_raw($f['user_url'], ['https', 'http']);
                if (!$f['user_url'] || !wp_parse_url($f['user_url'], PHP_URL_HOST) || strlen($f['user_url']) > 100) { return Operations::error('invalid_url'); }
            }
            $login = $p[0]; $email = $p[1]; $role_name = $f['role'] ?? 'subscriber'; $role = get_role($role_name);
            if (sanitize_user($login, true) !== $login || $login === '' || strlen($login) > 60 || !is_email($email) || username_exists($login) || email_exists($email)) { return Operations::error('invalid_or_existing_user'); }
            if (!$role || !current_user_can('promote_users') || !$can_grant($role->capabilities)) { return Operations::error('permission_denied'); }
            if ($preview) { return $pending; }
            Operations::$mutation_started = true;
            $new = wp_insert_user(wp_slash(['user_login' => $login, 'user_email' => $email, 'user_pass' => wp_generate_password(32, true, true), 'role' => $role_name] + array_intersect_key($f, array_flip(['display_name', 'first_name', 'last_name', 'user_url', 'nickname', 'user_nicename', 'description', 'rich_editing']))));
            $fresh = !is_wp_error($new) ? get_userdata($new) : null;
            if ($fresh && isset($f['send-email']) && in_array($role_name, $fresh->roles, true)) { wp_new_user_notification($new, null, 'user'); }
            return !$fresh || (isset($f['user_url']) && $fresh->user_url !== $f['user_url']) || !in_array($role_name, $fresh->roles, true) ? self::native_unknown() : $ok($user_data($fresh) + ['credentials' => 'No password returned. Use WordPress password reset if sign-in is needed.']);
        }
        $user = ctype_digit($p[0]) ? get_user_by('id', (int) $p[0]) : (get_user_by('login', $p[0]) ?: get_user_by('email', $p[0]));
        if (!$user) { return Operations::error('user_not_found'); }
        if (is_multisite() && !current_user_can('manage_network_users') && !is_user_member_of_blog($user->ID)) { return Operations::error('user_outside_site'); }
        if ($key === 'user get') { return $ok($user_data($user)); }
        if ($write && !current_user_can('edit_user', $user->ID)) { return Operations::error('permission_denied'); }
        if (strpos($key, 'user meta ') === 0) {
            $verb = substr($key, 10); $meta = $p[1] ?? '';
            if ($verb !== 'list' && (Guard::private_key($meta) || !preg_match('/^[a-zA-Z0-9_.:-]{1,172}$/D', $meta))) { return Operations::error('protected_user_metadata'); }
            if ($verb === 'list') {
                $items = []; $selected = isset($f['keys']) ? explode(',', $f['keys']) : [];
                foreach (get_user_meta($user->ID) as $name => $values) { if (Guard::private_key($name) || ($selected && !in_array($name, $selected, true))) { continue; } $items[] = ['name' => $name, 'values' => Guard::public_data(array_map('maybe_unserialize', $values))]; }
                return $ok(['items' => array_slice($items, 0, 100), 'limit' => 100]);
            }
            if ($verb === 'get') { return metadata_exists('user', $user->ID, $meta) ? $ok(['id' => $user->ID, 'key' => $meta, 'value' => Guard::public_data(get_user_meta($user->ID, $meta, true))]) : Operations::error('metadata_not_found'); }
            if ($verb === 'delete' && !metadata_exists('user', $user->ID, $meta)) { return Operations::error('metadata_not_found'); }
            $value = $p[2] ?? ''; if ($preview) { return $pending; }
            Operations::$mutation_started = true;
            if ($verb === 'add') { $saved = add_user_meta($user->ID, $meta, wp_slash($value)); }
            elseif ($verb === 'update') { $saved = update_user_meta($user->ID, $meta, wp_slash($value)); if ($saved === false && get_user_meta($user->ID, $meta, true) === $value) { $saved = true; } }
            else { $saved = count($p) === 3 ? delete_user_meta($user->ID, $meta, wp_slash($value)) : delete_user_meta($user->ID, $meta); }
            return $saved ? $ok(['id' => $user->ID, 'key' => $meta, 'updated' => true]) : self::native_unknown();
        }
        if ($key === 'user delete') {
            if ($user->ID === $actor->ID || !current_user_can(is_multisite() ? 'remove_user' : 'delete_user', $user->ID)) { return Operations::error('permission_denied'); }
            $reassign = isset($f['reassign']) && ctype_digit($f['reassign']) ? get_userdata((int) $f['reassign']) : null;
            if (isset($f['reassign']) && (!$reassign || $reassign->ID === $user->ID)) { return Operations::error('invalid_reassignment_user'); }
            if ($preview) { return $pending; }
            require_once ABSPATH . 'wp-admin/includes/user.php'; Operations::$mutation_started = true;
            $deleted = is_multisite() ? remove_user_from_blog($user->ID, get_current_blog_id(), $reassign ? $reassign->ID : 0) : wp_delete_user($user->ID, $reassign ? $reassign->ID : null);
            $confirmed = is_multisite() ? !is_user_member_of_blog($user->ID) : !get_userdata($user->ID);
            return !is_wp_error($deleted) && $deleted && $confirmed ? $ok(['id' => $user->ID, 'deleted' => !is_multisite(), 'removed_from_site' => is_multisite(), 'reassigned_to' => $reassign ? $reassign->ID : null]) : self::native_unknown();
        }
        if ($key === 'user update') {
            // Ordinary profile edits send no email. Never suppress account security notifications.
            if (isset($f['skip-email'], $f['user_email']) || isset($f['skip-email'], $f['role'])) { return Operations::error('invalid_input'); }
            unset($f['skip-email']);
            if (isset($f['user_email']) && !is_email($f['user_email'])) { return Operations::error('invalid_email'); }
            if (isset($f['role'])) { $role = get_role($f['role']); if (!$role || !current_user_can('promote_user', $user->ID) || !$can_grant($role->capabilities) || $user->ID === $actor->ID) { return Operations::error('permission_denied'); } }
            if (!$f) { return Operations::error('no_changes'); }
            if ($preview) { return $pending; }
            Operations::$mutation_started = true; $saved = wp_update_user(wp_slash(['ID' => $user->ID] + $f));
            $fresh = !is_wp_error($saved) ? get_userdata($user->ID) : null;
            return !$fresh || (isset($f['role']) && !in_array($f['role'], $fresh->roles, true)) ? self::native_unknown() : $ok($user_data($fresh));
        }
        if ($user->ID === $actor->ID || !current_user_can('promote_user', $user->ID)) { return Operations::error('connected_user_in_use'); }
        if (strpos($key, '-role') !== false) {
            $role = get_role($p[1]); if (!$role || !$can_grant($role->capabilities)) { return Operations::error('permission_denied'); }
            if ($preview) { return $pending; }
            Operations::$mutation_started = true;
            if ($key === 'user set-role') { $user->set_role($p[1]); } elseif ($key === 'user add-role') { $user->add_role($p[1]); } else { $user->remove_role($p[1]); }
            $fresh = get_userdata($user->ID);
            $present = in_array($p[1], $fresh->roles, true);
            return $present === ($key !== 'user remove-role') ? $ok($user_data($fresh)) : self::native_unknown();
        }
        foreach (array_slice($p, 1) as $cap) { if (sanitize_key($cap) !== $cap || $cap === '' || ($key === 'user add-cap' && empty($actor->allcaps[$cap]))) { return Operations::error('permission_denied'); } }
        if ($preview) { return $pending; }
        Operations::$mutation_started = true;
        foreach (array_slice($p, 1) as $cap) { if ($key === 'user add-cap') { $user->add_cap($cap); } else { $user->remove_cap($cap); } }
        $fresh = get_userdata($user->ID);
        foreach (array_slice($p, 1) as $cap) { if ($key === 'user add-cap' ? empty($fresh->caps[$cap]) : isset($fresh->caps[$cap])) { return self::native_unknown(); } }
        return $ok(['id' => $user->ID, 'updated' => true]);
    }

    /** A masked read is never a replacement value. Check the selected subtree, so that a
     * patch of a visible sibling can still preserve the untouched credential in WordPress. */
    private static function hidden_setting($value): bool
    {
        $hidden = false;
        $public = Guard::public_data($value, 0, false, $hidden);
        return $hidden || $public !== $value;
    }

    /** Typed settings operations. No caller-supplied serialization or executable PHP. */
    private static function settings(array $args, bool $preview): array
    {
        global $wpdb;
        $key = $args['key']; $p = $args['positionals']; $f = $args['flags'];
        $preview_input = ['arguments' => $p, 'flags' => $f, 'value_format' => $args['input_format'] ?? 'plaintext'];
        $write = !self::NATIVE[$key][0]; $theme = strpos($key, 'theme mod ') === 0; $transient = strpos($key, 'transient ') === 0;
        $verb = substr($key, strrpos($key, ' ') + 1); $patch = $key === 'option patch';
        if ($patch) { $verb = array_shift($p); if (!in_array($verb, ['insert', 'update', 'delete'], true)) { return Operations::error('invalid_patch_action'); } }
        $valid = static function (string $name): bool { return (bool) preg_match('/^[a-zA-Z0-9_.:-]{1,172}$/D', $name) && !Guard::private_key($name); };
        $ok = static function (array $data): array { return ['state' => 'succeeded', 'actions_used' => 1, 'result' => Guard::public_data($data)]; };
        if ($verb === 'list') {
            if ($theme) {
                $items = []; foreach ((array) get_theme_mods() as $name => $value) { if ($valid((string) $name)) { $items[] = ['name' => $name, 'value' => Guard::public_data($value)]; } }
                return $ok(['items' => array_slice($items, 0, 100), 'limit' => 100]);
            }
            $exclude = isset($f['exclude']) ? explode(',', $f['exclude']) : [];
            $search = $f['search'] ?? '*';
            $pattern = str_replace(['*', '?'], ['%', '_'], $wpdb->esc_like($search));
            $pattern = $transient ? $wpdb->esc_like('_transient_') . $pattern : $pattern;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded live option-name enumeration; WordPress owns the table and user filter is prepared.
            $rows = $wpdb->get_results($wpdb->prepare("SELECT option_name, autoload FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name LIMIT 101", $pattern), ARRAY_A);
            if ($wpdb->last_error || !is_array($rows)) { return Operations::error('settings_unavailable'); }
            if (isset($f['autoload']) && !in_array($f['autoload'], ['yes', 'no', 'on', 'off', 'true', 'false', '1', '0'], true)) { return Operations::error('invalid_input'); }
            $items = [];
            foreach ($rows as $row) {
                $name = $transient ? substr($row['option_name'], 11) : $row['option_name'];
                if (!$valid($name) || in_array($name, $exclude, true) || (!$transient && strpos($name, '_transient_') === 0) || ($transient && strpos($name, 'timeout_') === 0)) { continue; }
                $autoload = !in_array($row['autoload'], ['off', 'no', 'auto-off'], true);
                if (isset($f['autoload']) && $autoload !== in_array($f['autoload'], ['yes', 'on', 'true', '1'], true)) { continue; }
                $value = $transient ? get_transient($name) : get_option($name);
                if ($transient && $value === false) { continue; }
                $item = ['name' => $name, 'value' => Guard::public_data($value), 'autoload' => $autoload];
                if ($transient && isset($f['human-readable'])) {
                    $timeout = (int) get_option('_transient_timeout_' . $name);
                    $item['expiration'] = $timeout ? human_time_diff(time(), $timeout) : 'never';
                }
                $items[] = $item;
                if (count($items) === 100) { break; }
            }
            return $ok(['items' => $items, 'limit' => 100, 'possibly_truncated' => count($rows) > 100,
                'scope' => $transient && wp_using_ext_object_cache() ? 'database-backed transient names only; external cache enumeration is unavailable' : 'database']);
        }
        $name = array_shift($p);
        if (!$valid($name) || ($write && !$theme && !$transient && !self::writable_option($name))) { return Operations::error('protected_setting', 'Use the dedicated WordPress command for access, plugin, theme or scheduled-task changes. Credentials and connection internals are never exposed.'); }
        if ($transient && isset($f['expired'])) {
            if (wp_using_ext_object_cache()) { return Operations::error('unsupported_object_cache'); }
            $expires = (int) get_option('_transient_timeout_' . $name);
            if (!$expires || $expires >= time()) { return $ok(['skipped' => 'not_expired']); }
            if ($preview) { return ['state' => 'pending_approval', 'actions_used' => 0, 'preview' => ['kind' => 'ability', 'title' => 'Delete expired transient', 'name' => self::WRITE, 'input' => wp_json_encode($preview_input)]]; }
            Operations::$mutation_started = true;
            // Let WordPress recheck expiration before removing a cached value.
            get_transient($name);
            return get_option('_transient_timeout_' . $name) === false ? $ok(['expired' => true]) : self::native_unknown();
        }
        $missing = new \stdClass();
        $current = $theme ? get_theme_mod($name, $missing) : ($transient ? get_transient($name) : get_option($name, $missing));
        $exists = $transient ? $current !== false : $current !== $missing;
        if (!$write) {
            if (!$exists) { return Operations::error('setting_not_found'); }
            foreach ($p as $segment) {
                if (Guard::private_key($segment)) { return self::refusal('setting_path_not_found', 'protected_setting_path'); }
                if (!is_array($current)) { return self::refusal('setting_path_not_found', 'setting_path_not_container'); }
                if (!array_key_exists($segment, $current)) { return self::refusal('setting_path_not_found', 'missing_setting_path_key'); }
                $current = $current[$segment];
            }
            return $ok(['name' => $name, 'value' => Guard::public_data($current)]);
        }
        if (isset($f['autoload']) && !in_array($f['autoload'], ['yes', 'no', 'on', 'off', 'true', 'false', '1', '0'], true)) { return Operations::error('invalid_input'); }
        $autoload = isset($f['autoload']) ? in_array($f['autoload'], ['yes', 'on', 'true', '1'], true) : null;
        $decode = static function (string $raw) use ($args) {
            if (($args['input_format'] ?? '') !== 'json') { return $raw; }
            $value = json_decode($raw, true);
            if (json_last_error() !== JSON_ERROR_NONE) { throw new CliRefusal('invalid_setting_json', 'Invalid JSON value. For literal text omit --format=json or use --format=plaintext; for typed JSON strings include their JSON double quotes.'); }
            return $value;
        };
        if (($verb === 'add' || $verb === 'insert') && !$patch && $exists) { return Operations::error('setting_already_exists'); }
        if (($verb === 'delete' || $patch) && !$exists) { return Operations::error('setting_not_found'); }
        if ($patch) {
            if ($verb !== 'delete' && count($p) < 2) { return Operations::error('invalid_patch_path'); }
            $value = $verb === 'delete' ? null : $decode(array_pop($p));
            if (!is_array($current) || !$p || self::hidden_setting($value)) { return Operations::error('invalid_patch_value'); }
            $next = $current; $node =& $next; $last = array_pop($p);
            foreach ($p as $segment) {
                if (Guard::private_key($segment)) { return self::refusal('setting_path_not_found', 'protected_setting_path'); }
                if (!array_key_exists($segment, $node)) { return self::refusal('setting_path_not_found', 'missing_setting_path_key'); }
                if (!is_array($node[$segment])) { return self::refusal('setting_path_not_found', 'setting_path_not_container'); }
                $node =& $node[$segment];
            }
            if (Guard::private_key($last) || ($verb === 'insert' ? array_key_exists($last, $node) : !array_key_exists($last, $node))) { return Operations::error('invalid_patch_path'); }
            if ($verb !== 'insert' && self::hidden_setting($node[$last])) {
                return Operations::error('protected_setting_fields', 'Choose a visible field inside this setting to preserve its hidden values.');
            }
            if ($verb === 'delete') { unset($node[$last]); } else { $node[$last] = $value; }
            unset($node);
        } elseif ($verb !== 'delete') {
            $next = $decode($p[0]);
            if (self::hidden_setting($next) || ($exists && self::hidden_setting($current))) { return Operations::error('protected_setting_fields', 'Use a non-secret option patch path to preserve credential fields.'); }
        }
        if ($preview) { return ['state' => 'pending_approval', 'actions_used' => 0, 'preview' => ['kind' => 'ability', 'title' => 'WP-CLI: ' . $key,
            'name' => self::WRITE, 'description' => 'Change the selected WordPress setting.', 'risk' => 'publish', 'input' => wp_json_encode($preview_input)]]; }
        if ($verb === 'delete' && !$patch) {
            Operations::$mutation_started = true;
            $removed = $transient ? delete_transient($name) : delete_option($name);
            return $removed ? $ok(['name' => $name, 'deleted' => true]) : self::native_unknown();
        }
        Operations::$mutation_started = true;
        if ($theme) { set_theme_mod($name, $next); $saved = get_theme_mod($name, $missing); }
        else {
            if ($verb === 'add') { add_option($name, $next, '', $autoload); } else { update_option($name, $next, $autoload); }
            $saved = get_option($name, $missing);
        }
        return $saved === $next ? $ok(['name' => $name, 'value' => Guard::public_data($saved)]) : self::native_unknown();
    }

    private static function native_unknown(): array
    {
        return ['state' => 'unknown', 'actions_used' => 0, 'error' => ['code' => 'outcome_unknown', 'message' => 'WordPress did not confirm the change. Check the operation before trying again.']];
    }
}
