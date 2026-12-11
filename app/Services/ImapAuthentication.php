<?php

namespace App\Services;

use App\Exceptions\MailcowCredentialException;
use SensitiveParameter;

class ImapAuthentication
{
    public function verify(string $host, string $mailbox, #[SensitiveParameter] string $password): void
    {
        if (! filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            throw new MailcowCredentialException('Configure a valid Mailcow IMAP hostname.');
        }

        $context = stream_context_create(['ssl' => [
            'peer_name' => $host,
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
        ]]);
        $stream = $this->connect($host, $context);
        if ($stream === false) {
            throw new MailcowCredentialException('IMAP TLS verification or connection failed on port 993.');
        }

        try {
            $deadline = hrtime(true) + 3_000_000_000;
            if (! preg_match('/^\* OK(?: |\r\n)/i', $this->line($stream, $deadline))) {
                throw new MailcowCredentialException('Mailcow did not accept an IMAP connection.');
            }

            $this->write($stream, "A1 AUTHENTICATE PLAIN\r\n");
            if (! str_starts_with($this->line($stream, $deadline), '+')) {
                throw new MailcowCredentialException('Mailcow did not accept IMAP authentication.');
            }

            $this->write($stream, base64_encode("\0".$mailbox."\0".$password)."\r\n");
            for ($index = 0; $index < 8; $index++) {
                $line = $this->line($stream, $deadline);
                if (preg_match('/^A1 OK(?: |\r\n)/i', $line)) {
                    @fwrite($stream, "A2 LOGOUT\r\n");

                    return;
                }
                if (! str_starts_with($line, '* ') || str_starts_with(strtoupper($line), '* BYE')) {
                    break;
                }
            }

            throw new MailcowCredentialException('The app password failed IMAP authentication.');
        } finally {
            fclose($stream);
        }
    }

    /** @param resource $context
     * @return resource|false
     */
    protected function connect(string $host, mixed $context): mixed
    {
        return @stream_socket_client('tls://'.$host.':993', $code, $message, 3, STREAM_CLIENT_CONNECT, $context);
    }

    /** @param resource $stream */
    private function line(mixed $stream, int $deadline): string
    {
        $remaining = max(0, intdiv($deadline - hrtime(true), 1_000));
        stream_set_timeout($stream, intdiv($remaining, 1_000_000), $remaining % 1_000_000);
        $line = $remaining > 0 ? @fgets($stream, 4096) : false;

        if ($line === false || ! str_ends_with($line, "\r\n")) {
            throw new MailcowCredentialException('Mailcow IMAP verification timed out or returned an invalid response.');
        }

        return $line;
    }

    /** @param resource $stream */
    private function write(mixed $stream, #[SensitiveParameter] string $command): void
    {
        if (@fwrite($stream, $command) !== strlen($command)) {
            throw new MailcowCredentialException('Mailcow IMAP verification was interrupted.');
        }
    }
}
