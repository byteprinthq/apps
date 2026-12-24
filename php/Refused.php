<?php

declare(strict_types=1);

namespace Apps;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** A "no" with a sentence a person understands: the key is in resources/lang/<language>/settings.php under refused. */
final class Refused extends RuntimeException
{
    /** @param array<string, string|int> $values */
    public function __construct(public readonly string $key, public readonly int $status = 422, public readonly array $values = [])
    {
        parent::__construct($key);
    }

    public function render(): JsonResponse
    {
        $user = request()->user();
        $locale = $user?->language ?? 'en';
        $locale = $locale === 'zh' ? 'zh-Hans' : $locale;
        $text = (string) trans("ext-apps::settings.refused.{$this->key}", $this->values, $locale);

        return new JsonResponse(['errors' => [['code' => $this->key, 'status' => (string) $this->status, 'detail' => $text]]], $this->status);
    }

    public function report(): bool
    {
        return true;
    }
}
