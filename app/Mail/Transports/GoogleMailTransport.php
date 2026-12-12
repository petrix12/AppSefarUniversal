<?php

namespace App\Mail\Transports;

use App\Models\CommunicationMailAccount;
use App\Services\GoogleMailAccountService;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

class GoogleMailTransport extends AbstractTransport
{
    public function __construct(private CommunicationMailAccount $account)
    {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        $original = $message->getOriginalMessage();
        if (! $original instanceof \Symfony\Component\Mime\Email) {
            throw new \RuntimeException('Google Gmail only supports email messages.');
        }

        // Gmail must receive the same RFC Message-ID Laravel records for reply matching.
        if (! $original->getHeaders()->has('Message-ID')) {
            $original->getHeaders()->addIdHeader('Message-ID', $message->getMessageId());
        }
        $gmailId = app(GoogleMailAccountService::class)->send($this->account, $original);
        if ($gmailId === '') throw new \RuntimeException('Google did not confirm the message.');
    }

    public function __toString(): string
    {
        return 'google-gmail';
    }
}
