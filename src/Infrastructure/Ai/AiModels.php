<?php

declare(strict_types=1);

namespace OCI\Infrastructure\Ai;

/**
 * The OpenRouter model each AI feature uses, read from the environment.
 *
 * Providers retire models without notice. Model ids therefore live in settings
 * (.env, or the deploy platform's variables), so a retirement is fixed with a
 * variable and a restart rather than a release. The defaults below apply only
 * when a setting is empty, and are the only place in the code that names a
 * model; `php bin/oci health:keys` checks the configured ids against
 * OpenRouter's live model list.
 */
final class AiModels
{
    /** Web-searching lookup of an unknown cookie or beacon (admin). */
    public const CLASSIFY = 'OPENROUTER_MODEL_CLASSIFY';

    /** Second cookie lookup pass, which reads search results we fetched itself. */
    public const CLASSIFY_GROUNDED = 'OPENROUTER_MODEL_CLASSIFY_GROUNDED';

    /** Translation and text generation (banner, cookie, website and blog texts). */
    public const TEXT = 'OPENROUTER_MODEL_TEXT';

    /**
     * Used when the setting is empty. The ":online" suffix turns on
     * OpenRouter's web search (about USD 0.008 per call extra).
     */
    private const DEFAULTS = [
        self::CLASSIFY => 'google/gemini-3.1-flash-lite:online',
        self::CLASSIFY_GROUNDED => 'google/gemini-3.1-flash-lite',
        self::TEXT => 'google/gemini-3.1-flash-lite',
    ];

    public static function classify(): string
    {
        return self::get(self::CLASSIFY);
    }

    public static function classifyGrounded(): string
    {
        return self::get(self::CLASSIFY_GROUNDED);
    }

    public static function text(): string
    {
        return self::get(self::TEXT);
    }

    /** The configured model for a setting, or its default when the setting is empty. */
    public static function get(string $setting): string
    {
        if (!\array_key_exists($setting, self::DEFAULTS)) {
            throw new \InvalidArgumentException("Unknown AI model setting: {$setting}");
        }

        $value = trim((string) ($_ENV[$setting] ?? getenv($setting) ?: ''));

        return $value !== '' ? $value : self::DEFAULTS[$setting];
    }

    /**
     * Every model setting with the model it resolves to.
     *
     * @return array<string, string> setting name => model id
     */
    public static function all(): array
    {
        $models = [];
        foreach (array_keys(self::DEFAULTS) as $setting) {
            $models[$setting] = self::get($setting);
        }

        return $models;
    }
}
