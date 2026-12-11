<?php

namespace App\Services;

use App\Exceptions\MailcowCredentialException;
use Closure;
use SensitiveParameter;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\Email;
use Throwable;

class MailboxSmtp
{
    public function verify(string $host, string $mailbox, #[SensitiveParameter] string $password): void
    {
        $transport = $this->transport($host, $mailbox, $password);

        try {
            $transport->start();
        } catch (TransportExceptionInterface) {
            throw new MailcowCredentialException('SMTP TLS verification or mailbox authentication failed.');
        } finally {
            $transport->stop();
        }
    }

    /** @return 'sent'|'failed'|'unknown' */
    public function submit(
        string $host,
        Email $email,
        Envelope $envelope,
        #[SensitiveParameter] string $password,
        Closure $beforeSubmission,
    ): string {
        $transport = $this->transport($host, $envelope->getSender()->getAddress(), $password);
        try {
            $transport->start();
            $beforeSubmission();
            $transport->send($email, $envelope);
        } catch (Throwable) {
            // Symfony may include protocol details or message content in transport exceptions.
        } finally {
            $transport->stop();
        }

        return match (true) {
            $transport->accepted => 'sent',
            $transport->awaitingAcceptance => 'unknown',
            default => 'failed',
        };
    }

    protected function transport(string $host, string $mailbox, #[SensitiveParameter] string $password): SmtpSubmissionTransport
    {
        $port = filter_var(config('services.mailcow.smtp_port'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 65535],
        ]);
        if ($port === false || ! filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            throw new MailcowCredentialException('Configure a valid Mailcow hostname and STARTTLS submission port.', true);
        }

        $stream = (new SocketStream)->setTimeout(3)->setStreamOptions(['ssl' => [
            'peer_name' => $host,
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ]]);

        return (new SmtpSubmissionTransport($host, $port, tls: false, stream: $stream))
            ->setUsername($mailbox)->setPassword($password)->setAutoTls(true)->setRequireTls(true)
            ->setPingThreshold(PHP_INT_MAX);
    }
}
