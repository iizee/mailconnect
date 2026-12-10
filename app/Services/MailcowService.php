<?php

namespace App\Services;

use App\Exceptions\MailcowDiscoveryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use JsonException;
use SensitiveParameter;
use stdClass;
use Throwable;

class MailcowService
{
    /**
     * @return array{
     *     domains: array<string, bool>,
     *     mailboxes: array<string, array{domain: string, active: bool, created: ?string}>
     * }
     */
    public function snapshot(): array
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

    /** @return list<stdClass> */
    private function getRows(string $url, #[SensitiveParameter] string $key): array
    {
        try {
            $response = Http::acceptJson()
                ->withHeader('X-API-Key', $key)
                ->withOptions(['verify' => true])
                ->withoutRedirecting()
                ->connectTimeout(2)
                ->timeout(4)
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
