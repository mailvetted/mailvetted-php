<?php

declare(strict_types=1);

namespace Mailvetted\Exception;

/** 401: the API key is missing, invalid or revoked. */
class AuthenticationException extends MailvettedException
{
}
