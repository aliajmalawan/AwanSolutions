<?php
namespace App\Services;

/** Thrown BEFORE any request is made when a free-form message is attempted outside the 24-hour customer service window. */
class WindowClosedException extends \RuntimeException
{
    public function __construct(string $message = 'The 24-hour customer service window is closed. Send an approved message template to restart the conversation.')
    {
        parent::__construct($message, 131047);
    }
}
