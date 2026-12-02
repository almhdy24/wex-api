<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Machine-readable error codes of the v1 error contract
 * ({"error":{"code","message","fields","request_id"}}).
 */
enum ErrorCode: string
{
    case BadRequest       = 'BAD_REQUEST';
    case Unauthorized     = 'UNAUTHORIZED';
    case Forbidden        = 'FORBIDDEN';
    case NotFound         = 'NOT_FOUND';
    case Conflict         = 'CONFLICT';
    case PayloadTooLarge  = 'PAYLOAD_TOO_LARGE';
    case ValidationFailed = 'VALIDATION_FAILED';
    case RateLimited      = 'RATE_LIMITED';
    case ServerError      = 'SERVER_ERROR';
    case SchemaOutdated   = 'SCHEMA_OUTDATED';
    case AccountInactive  = 'ACCOUNT_INACTIVE';
    case MethodNotAllowed = 'METHOD_NOT_ALLOWED';
    case UnsupportedMedia = 'UNSUPPORTED_MEDIA_TYPE';
    case IdempotencyKeyReused = 'IDEMPOTENCY_KEY_REUSED';
    case MailUnavailable  = 'MAIL_UNAVAILABLE';
    case ServiceUnavailable = 'SERVICE_UNAVAILABLE';

    public static function fromStatus(int $status): self
    {
        return match (true) {
            $status === 401 => self::Unauthorized,
            $status === 403 => self::Forbidden,
            $status === 404 => self::NotFound,
            $status === 405 => self::MethodNotAllowed,
            $status === 409 => self::Conflict,
            $status === 415 => self::UnsupportedMedia,
            $status === 413 => self::PayloadTooLarge,
            $status === 422 => self::ValidationFailed,
            $status === 429 => self::RateLimited,
            $status >= 500  => self::ServerError,
            default         => self::BadRequest,
        };
    }

    /** Language key (app/Language/ar/Api.php) of the default user-safe message. */
    public function messageKey(): string
    {
        return match ($this) {
            self::BadRequest       => 'Api.bad_request',
            self::Unauthorized     => 'Api.unauthorized',
            self::Forbidden        => 'Api.forbidden',
            self::NotFound         => 'Api.not_found',
            self::Conflict         => 'Api.conflict',
            self::PayloadTooLarge  => 'Api.payload_too_large',
            self::ValidationFailed => 'Api.validation_failed',
            self::RateLimited      => 'Api.too_many_requests',
            self::ServerError      => 'Api.server_error',
            self::SchemaOutdated   => 'Api.schema_outdated',
            self::AccountInactive  => 'Api.account_inactive',
            self::MethodNotAllowed => 'Api.method_not_allowed',
            self::UnsupportedMedia => 'Api.unsupported_media',
            self::IdempotencyKeyReused => 'Api.idempotency_key_reused',
            self::MailUnavailable  => 'Api.mail_unavailable',
            self::ServiceUnavailable => 'Api.maintenance',
        };
    }
}
