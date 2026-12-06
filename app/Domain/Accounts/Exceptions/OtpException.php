<?php

namespace App\Domain\Accounts\Exceptions;

use RuntimeException;

class OtpException extends RuntimeException
{
    public static function tooManySends(int $minutes): self
    {
        return new self("Too many codes sent. Try again in {$minutes} minutes.");
    }

    public static function emailOnly(): self
    {
        return new self('Codes are sent by email for now. Sign in with your email address, or with a password if you added one.');
    }

    public static function emailFailed(): self
    {
        return new self('We couldn\'t send the email just now. Try again in a few minutes, or sign in with your password if you added one.');
    }

    public static function invalid(): self
    {
        return new self('That code is not right. Check the message and try again.');
    }

    public static function expired(): self
    {
        return new self('That code has expired or been used too many times. Request a new one.');
    }
}
