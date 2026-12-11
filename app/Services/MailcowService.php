<?php

namespace App\Services;

use App\Exceptions\MailcowCredentialException;
use App\Exceptions\MailcowDiscoveryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use JsonException;
use SensitiveParameter;
use stdClass;
use Throwable;

class MailcowService
{
    private const array PROTOCOL_FLAGS = [
        'imap_access', 'smtp_access', 'dav_access', 'eas_access', 'pop3_access', 'sieve_access',
    ];

    /**
     * @return array{
     *     domains: array<string, bool>,
     *     mailboxes: array<string, array{domain: string, active: bool, created: ?string}>
     * }
     */
    public function snapshot(): array
    {
        [$base, $key] = $this->configuration();

        return $this->inventory($base, $key);
    }

    /** @return array{string, string} */
    private function configuration(): array
    {
        $url = config('services.mailcow.url');
        $key = config('services.mailcow.key');
        $base = is_string($url) ? rtrim(trim($url), '/') : '';
        $parts = parse_url($base);

        if (! filter_var($base, FILTER_VALIDATE_URL) || ($parts['scheme'] ?? null) !== 'https'
            || ! str_ends_with($parts['path'] ?? '', '/api/v1')
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts ?: []))
            || ! is_string($key) || ! preg_match('/\A[\x21-\x7e]+\z/', $key)) {
            throw new MailcowDiscoveryException('Configure the HTTPS Mailcow API URL and server-side API key before refreshing.');
        }

        return [$base, $key];
    }

    /** @return array{domains: array<string, bool>, mailboxes: array<string, array{domain: string, active: bool, created: ?string}>} */
    private function inventory(string $base, #[SensitiveParameter] string $key): array
    {
        $domains = [];
        $expectedCounts = [];
        foreach ($this->getRows($base.'/get/domain/all', $key) as $row) {
            $domain = $this->domainName($row->domain_name ?? null);
            $active = $this->active($row);
            $count = $row->mboxes_in_domain ?? null;
            if ($count !== null && ((! is_int($count) && ! is_string($count))
                || filter_var($count, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false)) {
                throw MailcowDiscoveryException::incomplete();
            }

            if ((isset($domains[$domain]) && $domains[$domain] !== $active)
                || ($count !== null && isset($expectedCounts[$domain]) && $expectedCounts[$domain] !== (int) $count)) {
                throw MailcowDiscoveryException::incomplete();
            }

            $domains[$domain] = $active;
            if ($count !== null) {
                $expectedCounts[$domain] = (int) $count;
            }
        }

        $mailboxes = [];
        foreach ($this->getRows($base.'/get/mailbox/all', $key) as $row) {
            $domain = $this->domainName($row->domain ?? null);
            $email = is_string($row->username ?? null) ? strtolower(trim($row->username)) : '';
            if (strlen($email) > 254 || ! filter_var($email, FILTER_VALIDATE_EMAIL)
                || ! str_ends_with($email, '@'.$domain) || ! isset($domains[$domain])) {
                throw MailcowDiscoveryException::incomplete();
            }

            $created = $row->created ?? null;
            $mailbox = [
                'domain' => $domain,
                'active' => $this->active($row),
                'created' => is_string($created) && preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $created)
                    ? $created
                    : null,
            ];
            if (isset($mailboxes[$email]) && $mailboxes[$email] !== $mailbox) {
                throw MailcowDiscoveryException::incomplete();
            }

            $mailboxes[$email] = $mailbox;
        }

        $actualCounts = array_count_values(array_column($mailboxes, 'domain'));
        foreach ($expectedCounts as $domain => $expected) {
            if (($actualCounts[$domain] ?? 0) !== $expected) {
                throw MailcowDiscoveryException::incomplete();
            }
        }

        return ['domains' => $domains, 'mailboxes' => $mailboxes];
    }

    public function verifySource(string $mailbox, string $domain, ?string $created): string
    {
        $domainRow = $this->credentialRequest('get/domain/'.rawurlencode($domain));
        $mailboxRow = $this->credentialRequest('get/mailbox/'.rawurlencode($mailbox));
        try {
            if (! $domainRow instanceof stdClass || ($domainRow->domain_name ?? null) !== $domain
                || ! $this->active($domainRow) || ! $mailboxRow instanceof stdClass
                || ($mailboxRow->username ?? null) !== $mailbox || ($mailboxRow->domain ?? null) !== $domain
                || ! $this->active($mailboxRow) || ($created !== null && ($mailboxRow->created ?? null) !== $created)) {
                throw MailcowDiscoveryException::incomplete();
            }
        } catch (MailcowDiscoveryException) {
            throw new MailcowCredentialException('The mailbox or domain is inactive, missing, or changed in Mailcow. Refresh the inventory.', true);
        }

        return parse_url($this->configuration()[0], PHP_URL_HOST);
    }

    /** @return array{id: int, protocol_only: bool}|null */
    public function findAppPassword(
        string $mailbox,
        string $marker,
        ?int $knownId,
        #[SensitiveParameter] ?string $password,
        string $protocol,
    ): ?array {
        $protocolFlag = $this->appPasswordProtocolFlag($protocol);
        $rows = $this->credentialRequest('get/app-passwd/all/'.rawurlencode($mailbox));
        if ($rows instanceof stdClass && get_object_vars($rows) === []) {
            return null;
        }
        if (! is_array($rows)) {
            throw new MailcowCredentialException('Mailcow returned an invalid app-password lookup response.');
        }

        $found = null;
        foreach ($rows as $row) {
            $id = $row instanceof stdClass ? filter_var($row->id ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
            if ($id === false || ($row->mailbox ?? null) !== $mailbox || ! is_string($row->name ?? null)) {
                throw new MailcowCredentialException('Mailcow returned an invalid app-password record.');
            }
            if ($row->name !== $marker && $knownId !== $id) {
                continue;
            }
            if ($found !== null || $row->name !== $marker
                || ($knownId !== null ? $id !== $knownId : ! $this->matchesPassword($row, $password))) {
                throw new MailcowCredentialException('Mailcow app-password ownership could not be confirmed. Review the record in Mailcow.');
            }

            $protocolOnly = in_array($row->active ?? null, [1, '1', true], true);
            foreach (self::PROTOCOL_FLAGS as $flag) {
                $expected = $flag === $protocolFlag;
                $protocolOnly = $protocolOnly && in_array($row->{$flag} ?? null, [(int) $expected, (string) (int) $expected, $expected], true);
            }
            $found = ['id' => $id, 'protocol_only' => $protocolOnly];
        }

        return $found;
    }

    private function matchesPassword(#[SensitiveParameter] stdClass $row, #[SensitiveParameter] ?string $password): bool
    {
        $hash = $row->password ?? null;

        return $password !== null && is_string($hash)
            && password_verify($password, preg_replace('/^\{[A-Z0-9-]+\}/i', '', $hash));
    }

    public function createAppPassword(string $mailbox, string $marker, #[SensitiveParameter] string $password, string $protocol): void
    {
        $this->checkWrite($this->credentialRequest('add/app-passwd', [
            'username' => $mailbox,
            'app_name' => $marker,
            'app_passwd' => $password,
            'app_passwd2' => $password,
            'protocols' => [$this->appPasswordProtocolFlag($protocol)],
            'active' => '1',
        ]), 'app_passwd_added');
    }

    private function appPasswordProtocolFlag(string $protocol): string
    {
        return match ($protocol) {
            'imap' => 'imap_access',
            'smtp' => 'smtp_access',
        };
    }

    public function deleteAppPassword(int $id): void
    {
        $this->checkWrite($this->credentialRequest('delete/app-passwd', [$id]), 'app_passwd_removed', $id);
    }

    private function checkWrite(#[SensitiveParameter] mixed $payload, string $expected, ?int $id = null): void
    {
        $rows = is_array($payload) ? $payload : [$payload];
        if (count($rows) === 1 && $rows[0] instanceof stdClass) {
            $message = $rows[0]->msg ?? null;
            $code = is_array($message) ? ($message[0] ?? null) : $message;
            $type = $rows[0]->type ?? null;
            if ($type === 'success' && $code === $expected
                && ($id === null || (is_array($message) && in_array($message[1] ?? null, [$id, (string) $id], true)))) {
                return;
            }

            if (in_array($type, ['danger', 'error'], true)) {
                if ($code === 'access_denied') {
                    throw new MailcowCredentialException('Mailcow denied the credential operation. Check the API key and app-password permissions.', true);
                }
                if (in_array($code, ['password_complexity', 'password_mismatch', 'app_name_empty'], true)) {
                    throw new MailcowCredentialException('Mailcow rejected the app password under its password policy.', true);
                }
            }
        }

        throw new MailcowCredentialException('Mailcow did not confirm the credential operation. Retry to check its status.');
    }

    private function credentialRequest(string $path, #[SensitiveParameter] ?array $payload = null): mixed
    {
        try {
            [$base, $key] = $this->configuration();
        } catch (MailcowDiscoveryException) {
            throw new MailcowCredentialException('Configure the HTTPS Mailcow API and server-side API key.', true);
        }

        try {
            $request = $this->client($key);
            $response = $payload === null ? $request->get($base.'/'.$path) : $request->post($base.'/'.$path, $payload);
        } catch (ConnectionException) {
            throw new MailcowCredentialException('Mailcow could not be reached or timed out. Retry to check its status.');
        }

        if (! $response->ok()) {
            throw match ($response->status()) {
                401, 403 => new MailcowCredentialException('Mailcow denied credential access. Check the API key and allowed IP.', true),
                404, 405 => new MailcowCredentialException('This Mailcow instance does not support the required credential endpoint.', true),
                default => new MailcowCredentialException('The Mailcow credential request failed. Retry to check its status.'),
            };
        }
        if ($response->header('Content-Range') !== '' || $response->header('Link') !== '') {
            throw new MailcowCredentialException('Mailcow returned an incomplete credential response.');
        }
        try {
            return json_decode($response->body(), flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new MailcowCredentialException('Mailcow returned an invalid credential response.');
        }
    }

    private function client(#[SensitiveParameter] string $key): PendingRequest
    {
        return Http::acceptJson()
            ->withHeader('X-API-Key', $key)
            ->withOptions(['verify' => true])
            ->withoutRedirecting()
            ->connectTimeout(2)
            ->timeout(4);
    }

    /** @return list<stdClass> */
    private function getRows(string $url, #[SensitiveParameter] string $key): array
    {
        try {
            $response = $this->client($key)
                ->retry(2, 200, function (?Throwable $exception): bool {
                    return $exception instanceof ConnectionException
                        || ($exception instanceof RequestException && $exception->response->serverError());
                }, throw: false)
                ->get($url);
        } catch (ConnectionException) {
            throw new MailcowDiscoveryException('Mailcow could not be reached. Try refreshing again.');
        }

        if (! $response->ok()) {
            throw new MailcowDiscoveryException(match ($response->status()) {
                401, 403 => 'Mailcow denied access. Check the configured key and allowed server IP.',
                429 => 'Mailcow is rate limiting discovery. Try refreshing again shortly.',
                default => 'Mailcow discovery failed. Try refreshing again.',
            });
        }

        if ($response->header('Content-Range') !== '' || preg_match('/rel\s*=\s*"?next\b/i', $response->header('Link'))) {
            throw MailcowDiscoveryException::incomplete();
        }

        try {
            $rows = json_decode($response->body(), flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw MailcowDiscoveryException::incomplete();
        }

        if ($rows instanceof stdClass && get_object_vars($rows) === []) {
            return [];
        }

        if (! is_array($rows)) {
            throw MailcowDiscoveryException::incomplete();
        }

        foreach ($rows as $row) {
            if (! $row instanceof stdClass || isset($row->type) || isset($row->error)) {
                throw MailcowDiscoveryException::incomplete();
            }
        }

        return $rows;
    }

    private function domainName(mixed $value): string
    {
        $name = is_string($value) ? strtolower(trim($value)) : '';

        if (! filter_var($name, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || strlen($name) > 253
            || ! str_contains($name, '.') || str_ends_with($name, '.')) {
            throw MailcowDiscoveryException::incomplete();
        }

        return $name;
    }

    private function active(stdClass $row): bool
    {
        return match ($row->active_int ?? $row->active ?? null) {
            true, 1, '1' => true,
            false, 0, '0' => false,
            default => throw MailcowDiscoveryException::incomplete(),
        };
    }
}
