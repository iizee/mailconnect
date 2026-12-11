<?php

namespace App\Services;

use SensitiveParameter;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;

class SmtpSubmissionTransport extends EsmtpTransport
{
    private bool $authenticated = false;

    public bool $awaitingAcceptance = false;

    public bool $accepted = false;

    public function start(): void
    {
        parent::start();

        if (! $this->authenticated) {
            $this->stop();

            throw new TransportException('Mailcow did not authenticate the mailbox.');
        }
    }

    public function executeCommand(#[SensitiveParameter] string $command, array $codes): string
    {
        $terminatingData = $command === "\r\n.\r\n";
        if ($terminatingData) {
            $this->awaitingAcceptance = true;
        }

        try {
            $response = parent::executeCommand($command, $codes);
        } catch (UnexpectedResponseException $exception) {
            if ($terminatingData && $exception->getCode() >= 400 && $exception->getCode() < 600) {
                $this->awaitingAcceptance = false;
            }

            throw $exception;
        }

        if (in_array(235, $codes, true)) {
            $this->authenticated = true;
        }
        if ($terminatingData) {
            $this->accepted = true;
            $this->awaitingAcceptance = false;
        }

        return $response;
    }

    public function stop(): void
    {
        try {
            parent::stop();
        } finally {
            $this->authenticated = false;
        }
    }
}
