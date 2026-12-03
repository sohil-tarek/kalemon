<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A business rule blocked the request (docs/api-conventions.md §7).
 *
 * Rendered as a JSON:API error whose `code` is the machine-readable rule key
 * (e.g. SEATS_EXCEEDED) and whose message comes from lang/{locale}/errors.php.
 */
class BusinessRuleException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $meta  extra details for the client, e.g. failed publish checks
     * @param  array<string, mixed>  $replace  placeholders for the translated message
     */
    public function __construct(
        public readonly string $errorCode,
        public readonly int $status = 409,
        public readonly array $meta = [],
        public readonly array $replace = [],
    ) {
        parent::__construct($errorCode);
    }

    public static function make(string $errorCode, int $status = 409, array $meta = [], array $replace = []): self
    {
        return new self($errorCode, $status, $meta, $replace);
    }

    /**
     * The translated, human-readable explanation.
     */
    public function detail(): string
    {
        $key = 'errors.codes.'.$this->errorCode;
        $translated = __($key, $this->replace);

        return $translated === $key ? __('errors.titles.'.$this->status) : $translated;
    }
}
