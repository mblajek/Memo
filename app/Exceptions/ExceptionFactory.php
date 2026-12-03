<?php

namespace App\Exceptions;

use App\Services\Database\DatabaseDumpStatus;

class ExceptionFactory
{
    public static function validation(): ApiValidationException
    {
        return new ApiValidationException(400, 'exception.validation');
    }

    /** A validation exception carrying a single field error. */
    public static function fieldValidation(string $field, string $rule, array $data = []): ApiValidationException
    {
        $exception = self::validation();
        $exception->addValidation($field, $rule, $data);
        return $exception;
    }

    public static function unauthorised(): ApiException
    {
        return new ApiException(401, 'exception.unauthorised');
    }

    public static function badCredentials(): ApiException
    {
        return new ApiException(401, 'exception.bad_credentials');
    }

    public static function forbidden(): ApiException
    {
        return new ApiException(403, 'exception.forbidden');
    }

    public static function notFound(): ApiException
    {
        return new ApiException(404, 'exception.not_found');
    }

    public static function routeNotFound(): ApiException
    {
        return new ApiException(404, 'exception.route_not_found');
    }

    public static function badRequestUrl(): ApiValidationException
    {
        return new ApiValidationException(400, 'exception.bad_request_uuid');
    }

    public static function snakeCaseRequest(): ApiValidationException
    {
        return new ApiValidationException(400, 'exception.snake_case_request');
    }

    public static function invalidJson(): ApiValidationException
    {
        return new ApiValidationException(400, 'exception.invalid_json');
    }

    public static function tooManyRequests(): ApiException
    {
        return new ApiException(429, 'exception.too_many_requests');
    }

    public static function csrfTokenMismatch(): ApiException
    {
        return new ApiException(419, 'exception.csrf_token_mismatch');
    }

    public static function userNotManagedByFacility(): ApiException
    {
        return new ApiException(409, 'exception.user_not_managed_by_facility');
    }

    public static function smsInvalidNumberFormat(string $phoneNumber): ApiException
    {
        return new ApiException(
            400,
            'exception.notification.sms.invalid_number_format',
            ['phoneNumber' => $phoneNumber],
        );
    }

    public static function smsMessageTooLong(int $max, int $length): ApiException
    {
        return new ApiException(
            400,
            'exception.notification.sms.message_too_long',
            ['max' => $max, 'length' => $length],
        );
    }

    public static function noFreshProdDbDumps(int $minutes): ApiException
    {
        return new ApiException(409, 'exception.db.no_fresh_prod_db_dumps', ['minutes' => $minutes]);
    }

    public static function invalidDbDumpStatus(DatabaseDumpStatus $status): ApiException
    {
        return new ApiException(409, 'exception.db.invalid_db_dump_status', ['status' => $status->name]);
    }

    public static function dbDumpsDisabled(): ApiException
    {
        return new ApiException(409, 'exception.db.db_dumps_disabled');
    }

    public static function dbBusy(): ApiException
    {
        return new ApiException(409, 'exception.db.db_busy');
    }

    public static function releasesDisabled(): ApiException
    {
        return new ApiException(409, 'exception.release.releases_disabled');
    }

    public static function releaseListUnavailable(): ApiException
    {
        return new ApiException(502, 'exception.release.release_list_unavailable');
    }

    public static function releaseNotAvailable(string $version): ApiException
    {
        return new ApiException(404, 'exception.release.release_not_available', ['version' => $version]);
    }

    public static function releaseNotNewer(string $version, string $installed): ApiException
    {
        return new ApiException(
            409,
            'exception.release.release_not_newer',
            ['version' => $version, 'installed' => $installed],
        );
    }

    public static function releaseInstallPending(): ApiException
    {
        return new ApiException(409, 'exception.release.release_install_pending');
    }

    public static function unknownHttp(int $statusCode): ApiException
    {
        return new ApiException($statusCode, "exception.http.unknown_http");
    }
}
