<?php

namespace WPAICG\Core;

use function WPAICG\Core\Providers\OpenRouter\Methods\normalize_reasoning_effort_logic;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Centralized helper for OpenAI reasoning effort normalization.
 * - Maps deprecated "minimal" to "low"
 * - Prevents invalid efforts from being sent
 * - Handles model-specific support rules
 */
class AIPKit_OpenAI_Reasoning
{
    /**
     * Sanitize a raw reasoning effort value.
     * Maps "minimal" -> "low" and retains known effort strings for storage.
     * Model-specific support is enforced by normalize_effort_for_model().
     *
     * @param mixed $effort Raw effort value.
     * @return string Sanitized effort or empty string if invalid.
     */
    public static function sanitize_effort($effort): string
    {
        if (!is_string($effort)) {
            return '';
        }
        $value = sanitize_key($effort);
        if ($value === 'minimal') {
            $value = 'low';
        }
        $allowed = ['none', 'low', 'medium', 'high', 'xhigh', 'max'];
        return in_array($value, $allowed, true) ? $value : '';
    }

    /**
     * Match the documented Astra model and its dated snapshots only.
     */
    public static function is_gpt_6_astra(string $model): bool
    {
        return (bool) preg_match('/^gpt-6-astra(?:-\d{4}-\d{2}-\d{2})?$/', strtolower($model));
    }

    public static function is_gpt_6_optional_reasoning(string $model): bool
    {
        return (bool) preg_match('/^gpt-6(?:-(?:sol|luna)|\.1-terra)(?:-\d{4}-\d{2}-\d{2})?$/', strtolower($model));
    }

    public static function is_gpt_6_1_sol(string $model): bool
    {
        return (bool) preg_match('/^gpt-6\.1-sol(?:-\d{4}-\d{2}-\d{2})?$/', strtolower($model));
    }

    private static function is_later_gpt_6_reasoning(string $model): bool
    {
        return (bool) preg_match('/^gpt-6\.(?:2-(?:astra|sol)|3-astra)(?:-\d{4}-\d{2}-\d{2})?$/', strtolower($model));
    }

    public static function requires_reasoning(string $model): bool
    {
        return self::is_gpt_6_astra($model) || self::is_gpt_6_1_sol($model) || self::is_later_gpt_6_reasoning($model);
    }

    /**
     * Future core GPT families use API defaults until their tuning is verified.
     * Do not infer capabilities for custom model IDs, fine-tunes or other aliases.
     */
    private static function uses_conservative_defaults(string $model): bool
    {
        return preg_match('/^gpt-([0-9]+)(?:\.[0-9]+)?-(?:astra|sol|luna|terra)(?:-\d{4}-\d{2}-\d{2})?$/', strtolower($model), $matches)
            && (int) $matches[1] >= 6
            && !self::requires_reasoning($model)
            && !self::is_gpt_6_optional_reasoning($model);
    }

    /**
     * Returns true if the model family supports reasoning controls.
     */
    public static function supports_reasoning(string $model): bool
    {
        $model_lower = strtolower($model);
        if (self::is_chat_variant($model_lower)) {
            return false;
        }
        return self::requires_reasoning($model_lower)
            || self::is_gpt_6_optional_reasoning($model_lower)
            || strpos($model_lower, 'gpt-5') !== false
            || strpos($model_lower, 'o1') !== false
            || strpos($model_lower, 'o3') !== false
            || strpos($model_lower, 'o4') !== false;
    }

    /**
     * Returns true when sampling controls (temperature/top_p/penalties) are supported.
     *
     * GPT-5 chat variants (e.g. gpt-5.2-chat-latest) do not accept temperature.
     * Reasoning-capable models also require these controls to be omitted.
     */
    public static function supports_sampling_controls(string $model): bool
    {
        $model_lower = strtolower($model);

        if (self::supports_reasoning($model_lower) || self::uses_conservative_defaults($model_lower)) {
            return false;
        }

        if (strpos($model_lower, 'gpt-5') !== false && self::is_chat_variant($model_lower)) {
            return false;
        }

        return true;
    }

    /**
     * Normalize the reasoning effort for a given model.
     * Returns empty string when unsupported or invalid (so caller can omit).
     *
     * @param string $model Selected model name.
     * @param mixed  $effort Raw effort value.
     * @return string Normalized effort or empty string.
     */
    public static function normalize_effort_for_model(string $model, $effort): string
    {
        $model_lower = strtolower($model);
        if (!self::supports_reasoning($model_lower)) {
            return '';
        }

        $effort = self::sanitize_effort($effort);
        if ($effort === '') {
            return '';
        }
        if (self::requires_reasoning($model_lower) && $effort === 'none') {
            $effort = 'low';
        }

        $allowed = self::get_allowed_efforts($model_lower);
        if (!in_array($effort, $allowed, true)) {
            return '';
        }

        return $effort;
    }

    /**
     * Return the plugin's fallback selection for a supported reasoning model.
     */
    public static function get_default_effort_for_model(string $model): string
    {
        if (!self::supports_reasoning($model)) {
            return '';
        }

        return self::get_reasoning_rule(strtolower($model))['default'];
    }

    /**
     * Apply model rules to the final payload, including direct REST overrides.
     * Unrecognized core GPT families use API defaults; custom compatible models retain their contract.
     */
    public static function normalize_payload_for_model(array $payload, string $model, bool $chat_completions = false): array
    {
        $requires_reasoning = self::requires_reasoning($model);
        $conservative_defaults = self::uses_conservative_defaults($model);
        if ($conservative_defaults) {
            if ($chat_completions) {
                unset($payload['reasoning_effort']);
            } elseif (isset($payload['reasoning']) && is_array($payload['reasoning'])) {
                unset($payload['reasoning']['effort']);
                if (!$payload['reasoning']) {
                    unset($payload['reasoning']);
                }
            }
        }
        $is_gpt_6 = $requires_reasoning || self::is_gpt_6_optional_reasoning($model);
        if ($is_gpt_6 && $chat_completions) {
            if (array_key_exists('reasoning_effort', $payload)) {
                $effort = self::normalize_effort_for_model($model, $payload['reasoning_effort']);
                if ($effort === '') {
                    unset($payload['reasoning_effort']);
                } else {
                    $payload['reasoning_effort'] = $effort;
                }
            }
        } elseif ($is_gpt_6 && isset($payload['reasoning']) && is_array($payload['reasoning']) && array_key_exists('effort', $payload['reasoning'])) {
            $effort = self::normalize_effort_for_model($model, $payload['reasoning']['effort']);
            if ($effort === '') {
                unset($payload['reasoning']['effort']);
                if (empty($payload['reasoning'])) {
                    unset($payload['reasoning']);
                }
            } else {
                $payload['reasoning']['effort'] = $effort;
            }
        }

        $effort = $chat_completions ? ($payload['reasoning_effort'] ?? '') : ($payload['reasoning']['effort'] ?? '');
        $reasoning_active = $conservative_defaults || ($is_gpt_6 && ($requires_reasoning || $effort !== 'none'));
        if ($reasoning_active || (!$is_gpt_6 && !$chat_completions && !self::supports_sampling_controls($model))) {
            unset($payload['temperature'], $payload['top_p'], $payload['frequency_penalty'], $payload['presence_penalty']);
        }
        if ($reasoning_active) {
            unset($payload['logprobs'], $payload['top_logprobs']);
            if (!$chat_completions && isset($payload['include']) && is_array($payload['include'])) {
                $payload['include'] = array_values(array_filter($payload['include'], static function ($item) {
                    return $item !== 'message.output_text.logprobs';
                }));
                if (!$payload['include']) {
                    unset($payload['include']);
                }
            }
        }

        return $payload;
    }

    /**
     * Get allowed efforts for a specific model.
     */
    private static function get_allowed_efforts(string $model_lower): array
    {
        return self::get_reasoning_rule($model_lower)['allowed'];
    }

    /**
     * Resolve the current reasoning rule for the given model family.
     *
     * The plugin exposes the effort values it can safely handle today. We do
     * not surface OpenAI's legacy "minimal" level in the UI, so GPT-5 family
     * models are restricted to low/medium/high here even though the base model
     * supports "minimal" as well.
     *
     * @return array{allowed: string[], default: string}
     */
    private static function get_reasoning_rule(string $model_lower): array
    {
        if (self::is_gpt_6_1_sol($model_lower) || self::is_later_gpt_6_reasoning($model_lower)) {
            return [
                'allowed' => ['low', 'medium', 'high', 'xhigh', 'max'],
                'default' => 'medium',
            ];
        }

        if (self::is_gpt_6_astra($model_lower)) {
            return [
                'allowed' => ['low', 'medium', 'high', 'xhigh', 'max'],
                'default' => 'low',
            ];
        }

        if (self::is_gpt_6_optional_reasoning($model_lower)) {
            return [
                'allowed' => ['none', 'low', 'medium', 'high', 'xhigh', 'max'],
                'default' => 'medium',
            ];
        }

        if (self::is_gpt_5_pro($model_lower)) {
            if (self::is_post_gpt_5_1_pro($model_lower)) {
                return [
                    'allowed' => ['medium', 'high', 'xhigh'],
                    'default' => 'medium',
                ];
            }

            return [
                'allowed' => ['high'],
                'default' => 'high',
            ];
        }

        if (self::is_codex_model($model_lower)) {
            if (self::is_post_gpt_5_1_codex($model_lower)) {
                return [
                    'allowed' => ['low', 'medium', 'high', 'xhigh'],
                    'default' => 'medium',
                ];
            }

            return [
                'allowed' => ['low', 'medium', 'high'],
                'default' => 'medium',
            ];
        }

        if (self::is_gpt_5_1($model_lower)) {
            return [
                'allowed' => ['none', 'low', 'medium', 'high'],
                'default' => 'none',
            ];
        }

        if (self::is_post_gpt_5_1($model_lower)) {
            return [
                'allowed' => ['none', 'low', 'medium', 'high', 'xhigh'],
                'default' => 'none',
            ];
        }

        // Pre gpt-5.1 (gpt-5, o-series). "minimal" is mapped to "low".
        return [
            'allowed' => ['low', 'medium', 'high'],
            'default' => 'medium',
        ];
    }

    private static function is_gpt_5_pro(string $model_lower): bool
    {
        return (bool) preg_match('/gpt-5(\.\d+)?-pro/', $model_lower);
    }

    private static function is_gpt_5_1(string $model_lower): bool
    {
        return strpos($model_lower, 'gpt-5.1') !== false;
    }

    /**
     * Detects models after gpt-5.1 for xhigh support (e.g., gpt-5.2+, gpt-6+).
     */
    private static function is_post_gpt_5_1(string $model_lower): bool
    {
        if (preg_match('/gpt-5\.(\d+)/', $model_lower, $matches)) {
            return ((int) $matches[1]) >= 2;
        }
        if (preg_match('/gpt-(\d+)/', $model_lower, $matches)) {
            return ((int) $matches[1]) >= 6;
        }
        return false;
    }

    private static function is_post_gpt_5_1_pro(string $model_lower): bool
    {
        if (!self::is_gpt_5_pro($model_lower)) {
            return false;
        }

        if (preg_match('/gpt-5\.(\d+)-pro/', $model_lower, $matches)) {
            return ((int) $matches[1]) >= 2;
        }

        if (preg_match('/gpt-(\d+)-pro/', $model_lower, $matches)) {
            return ((int) $matches[1]) >= 6;
        }

        return false;
    }

    private static function is_codex_model(string $model_lower): bool
    {
        return strpos($model_lower, 'codex') !== false;
    }

    private static function is_post_gpt_5_1_codex(string $model_lower): bool
    {
        return self::is_codex_model($model_lower) && self::is_post_gpt_5_1($model_lower);
    }

    /**
     * Detects chat-only variants that do not support reasoning controls.
     * Examples: gpt-5-chat-latest, gpt-5.1-chat-latest, gpt-5.2-chat-latest.
     */
    private static function is_chat_variant(string $model_lower): bool
    {
        return (bool) preg_match('/(?:^|[-_])chat(?:[-_]|$)/', $model_lower);
    }
}

/**
 * Central OpenRouter reasoning-effort normalization for feature consumers.
 */
class AIPKit_OpenRouter_Reasoning
{
    /**
     * Maps the saved five-level UI value to the selected model's API effort.
     * Returns an empty string when the model has no effort control.
     *
     * @param mixed $effort Raw saved effort.
     */
    public static function normalize_effort_for_model(string $model, $effort): string
    {
        return normalize_reasoning_effort_logic($model, $effort);
    }
}
