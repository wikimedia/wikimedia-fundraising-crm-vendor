<?php

namespace DMore\ChromeDriver;

/**
 *
 * @deprecated This exception is no longer used or thrown by this library.
 */
class StreamReadException extends \Exception
{
    /**
     * @var bool
     */
    private $eof;
    /**
     * @var bool
     */
    private $timed_out;
    /**
     * @var bool
     */
    private $blocked;

    public function __construct($message, $code, $state = [], \Exception $previous = null)
    {
        $this->message = $message;
        $this->eof = $state['eof'] ?? null;
        $this->timed_out = $state['timed_out'] ?? null;
        $this->blocked = $state['blocked'] ?? null;

        parent::__construct($message, 0, $previous);
    }

    public function isEof(): ?bool
    {
        return $this->eof;
    }

    public function isTimedOut(): ?bool
    {
        return $this->timed_out;
    }

    public function isBlocked(): ?bool
    {
        return $this->blocked;
    }
}
