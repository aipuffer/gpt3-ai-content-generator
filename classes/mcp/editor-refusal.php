<?php
/** Keep editor diagnostics independent of translated messages and customer data. */
namespace WPAICG\Mcp;

if (!defined('ABSPATH')) { exit; }

final class EditorRefusal extends \InvalidArgumentException
{
    public const REASONS = [
        'block_limit', 'unsupported_block', 'unsupported_field', 'text_and_html', 'invalid_nesting',
        'invalid_json', 'invalid_mode', 'invalid_image', 'text_limit', 'inline_markup', 'document_size',
        'generateblocks_unavailable', 'different_editor', 'editor_open', 'newer_autosave', 'document_busy',
        'version_changed', 'widget_missing', 'dynamic_field', 'permission', 'document_input',
        'document_exception', 'save_exception', 'save_unconfirmed', 'saved_content_changed',
        'copy_mismatch', 'recipe_unconfirmed', 'invalid_value', 'edit_match', 'edit_target',
        'protected_widget', 'shortcode_selection', 'ad_placement',
    ];

    public $reason;

    public function __construct(string $reason, string $message)
    {
        parent::__construct($message);
        $this->reason = $reason;
    }

    public static function diagnostics(string $name, bool $preview, \Throwable $error): array
    {
        $reason = $error instanceof self && in_array($error->reason, self::REASONS, true) ? $error->reason
            : (Operations::$mutation_started ? 'save_exception' : ($error instanceof \InvalidArgumentException ? 'document_input' : 'document_exception'));
        return ['ability_name' => $name, 'ability_phase' => $preview ? 'preflight' : 'callback', 'editor_reason' => $reason];
    }
}
