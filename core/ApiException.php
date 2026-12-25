<?php

final class ApiException extends RuntimeException
{
    public string $errCode;
    public int $httpStatus;
    public array $details;
    public ?string $field;

    public function __construct(
        string $code,
        int $httpStatus,
        string $message,
        array $details = [],
        ?string $field = null,
    ) {
        parent::__construct($message, 0, null);
        $this->errCode = $code;
        $this->httpStatus = $httpStatus;
        $this->details = $details;
        $this->field = $field;
    }

}
