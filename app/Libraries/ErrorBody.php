<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Enums\ErrorCode;

/**
 * Builds the single error body. Additive over the legacy envelope: the legacy keys
 * (success, message, data, errors, meta) stay so existing web/app clients keep working,
 * and the v1 key `error` {code,message,fields,request_id} is added.
 */
final class ErrorBody
{
    /**
     * @param array<string,mixed>|null $errors legacy field errors (string or list per field)
     * @param array<string,mixed>|null $meta   debug meta (non-production only)
     */
    public static function build(
        ErrorCode $code,
        string $message,
        ?array $errors,
        string $requestId,
        ?array $meta = null,
    ): array {
        $body = ApiResponse::format(false, $message, null, $errors, $meta);
        $body['error'] = [
            'code'       => $code->value,
            'message'    => $message,
            'fields'     => self::fields($errors),
            'request_id' => $requestId,
        ];

        return $body;
    }

    /** Normalises to {field: [messages]}; an empty map serialises as {} not []. */
    public static function fields(?array $errors): array|\stdClass
    {
        if ($errors === null || $errors === []) {
            return new \stdClass();
        }
        $out = [];
        foreach ($errors as $key => $value) {
            $list = [];
            foreach ((array) $value as $v) {
                if (is_scalar($v)) {
                    $list[] = (string) $v;
                }
            }
            $out[(string) $key] = $list;
        }

        return $out === [] ? new \stdClass() : $out;
    }
}
