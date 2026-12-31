<?php

declare(strict_types=1);

namespace OCI\Infrastructure\Ai;

/**
 * Why an AI call returned nothing, so the admin is told what to fix: a retired
 * model, a refused key, an empty balance and an unreachable provider each need
 * a different repair, and only one of them is "check the key".
 */
final readonly class AiFailure
{
    public const NOT_CONFIGURED = 'not_configured';
    public const MODEL_UNAVAILABLE = 'model_unavailable';
    public const KEY_REJECTED = 'key_rejected';
    public const NO_CREDIT = 'no_credit';
    public const RATE_LIMITED = 'rate_limited';
    public const UNREACHABLE = 'unreachable';
    public const PROVIDER_ERROR = 'provider_error';

    public function __construct(
        public string $kind,
        public string $model,
        /** The provider's own reason, for the log. */
        public string $reason = '',
    ) {}

    /**
     * Classify an error answer from OpenRouter ({"error": {"code", "message"}}).
     *
     * @see https://openrouter.ai/docs/api-reference/errors
     */
    public static function fromOpenRouter(int $code, string $message, string $model): self
    {
        $text = strtolower($message);
        $modelGone = $code === 404
            || str_contains($text, 'no longer available')
            || str_contains($text, 'no endpoints found')
            || str_contains($text, 'not a valid model');

        $kind = match (true) {
            $modelGone => self::MODEL_UNAVAILABLE,
            $code === 401 => self::KEY_REJECTED,
            $code === 402 => self::NO_CREDIT,
            $code === 429 => self::RATE_LIMITED,
            $code === 0 || $code === 408 || $code >= 500 => self::UNREACHABLE,
            default => self::PROVIDER_ERROR,
        };

        return new self($kind, $model, $message);
    }

    /**
     * The message for the person who can fix it.
     *
     * @param string $setting The environment setting that chose the model.
     */
    public function message(string $setting): string
    {
        return match ($this->kind) {
            self::NOT_CONFIGURED => 'The AI lookup is not configured on this instance: set OPENROUTER_API_KEY.',
            self::MODEL_UNAVAILABLE => "The AI model '{$this->model}' is no longer available on OpenRouter: set {$setting} to a current model and restart the app.",
            self::KEY_REJECTED => 'OpenRouter refused the API key: replace OPENROUTER_API_KEY.',
            self::NO_CREDIT => 'The OpenRouter account has no credit left: top it up at openrouter.ai.',
            self::RATE_LIMITED => 'OpenRouter is rate limiting the AI lookup: try again in a minute.',
            self::UNREACHABLE => 'OpenRouter could not be reached: try again in a few minutes.',
            default => 'OpenRouter returned an error' . ($this->reason !== '' ? ": {$this->reason}" : '') . '. Try again.',
        };
    }
}
