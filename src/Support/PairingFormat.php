<?php

declare(strict_types=1);

namespace Prism\Harness\Support;

/**
 * Whether a provider's format pairs a tool result with its call by the
 * tool's NAME, in call order, rather than by a call id. On such a format an
 * id the provider does not give, or gives as the name, is neither empty nor
 * repeated: a step is judged by its calls' names. A provider not named here
 * pairs by call id, and is judged by its ids.
 *
 * @internal
 */
final class PairingFormat
{
    /** The providers whose format pairs results by name. */
    private const BY_NAME = ['gemini', 'vertex', 'ollama'];

    public static function byName(?string $provider): bool
    {
        return $provider !== null && in_array($provider, self::BY_NAME, true);
    }

    /**
     * The providers whose format pairs a result with its call by an id
     * within one step only (chat completions, Anthropic's tool_use): an id
     * a later step reuses is not a second answer there.
     */
    private const BY_ID_PER_STEP = ['anthropic', 'deepseek', 'groq', 'mistral', 'openrouter', 'perplexity', 'qwen', 'requesty', 'xai', 'z'];

    /**
     * Whether a provider's format pairs results by call id across the whole
     * request (OpenAI's Responses), so that no two steps of a request may
     * share a call id. Fails closed: a provider pairing by id that is not
     * known to pair within a step only is judged across the request. Core's
     * own answer, where it gives one, decides instead (see
     * forRequest()).
     */
    public static function byCallIdAcrossRequest(?string $provider): bool
    {
        if (self::byName($provider)) {
            return false;
        }
        if ($provider === 'openai') {
            return (config('prism.providers.openai.api_format') ?? 'responses') === 'responses';
        }

        return $provider === null || ! in_array($provider, self::BY_ID_PER_STEP, true);
    }

    /**
     * The same question asked of a request core has built, when core says
     * which key a result pairs by ('call_id' is across the request).
     */
    public static function forRequest(object $request, ?string $provider): bool
    {
        if (method_exists($request, 'toolResultPairing')) {
            return $request->toolResultPairing() === 'call_id';
        }

        return self::byCallIdAcrossRequest($provider);
    }
}
