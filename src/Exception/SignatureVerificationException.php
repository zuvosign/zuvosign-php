<?php

declare(strict_types=1);

namespace ZuvoSign\Exception;

/**
 * A webhook request's ZuvoSign-Signature header does not match its body, or is too old.
 */
class SignatureVerificationException extends ZuvoSignException
{
}
