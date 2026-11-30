<?php

namespace App\Modules\Attendance\Application;

use RuntimeException;

final class MobileApiException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 422,
        public readonly array $details = [],
        public readonly bool $suspicious = false,
        public readonly array $suspicionReasons = [],
    ) {
        parent::__construct($message, $httpStatus);
    }
}
