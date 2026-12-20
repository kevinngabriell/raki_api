<?php

final class ApiException extends RuntimeException
{
    public string $errCode;
    public int $httpStatus;
    public array $details;

    public function __construct(
        string $code,
        int $httpStatus,
        string $message,
        array $details = [],
    ) {
        parent::__construct($message, 0, null);
        $this->errCode = $code;
        $this->httpStatus = $httpStatus;
        $this->details = $details;
    }

}
