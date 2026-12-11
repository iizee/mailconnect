<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\Mailbox;

class SmtpMailboxCredentials extends MailboxCredentials
{
    protected const string Protocol = 'smtp';

    public function __construct(MailcowService $mailcow, ImapAuthentication $imap, private MailboxSmtp $smtp)
    {
        parent::__construct($mailcow, $imap);
    }

    protected function approvalAllowsProvisioning(Mailbox $mailbox, AppSetting $settings): bool
    {
        return $mailbox->hasEffectiveAiAccess($settings);
    }

    protected function verify(string $host, Mailbox $mailbox): void
    {
        $this->smtp->verify($host, $mailbox->email, $mailbox->smtp_credential_password);
    }
}
