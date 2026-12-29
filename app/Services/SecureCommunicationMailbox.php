<?php

namespace App\Services;

use App\Exceptions\CommunicationMailboxConnectionException;
use App\Models\Setting;
use DirectoryTree\ImapEngine\BodyStructurePart;
use DirectoryTree\ImapEngine\Connection\Responses\Data\ListData;
use DirectoryTree\ImapEngine\Exceptions\ImapCommandException;
use DirectoryTree\ImapEngine\Folder;
use DirectoryTree\ImapEngine\Mailbox;
use DirectoryTree\ImapEngine\Message;
use DirectoryTree\ImapEngine\Support\BodyPartDecoder;
use Illuminate\Support\Carbon;
use Throwable;

/** Gmail IMAP transport with SNI, peer verification and a read-only mailbox. */
class SecureCommunicationMailbox
{
    public function testConnection(array $settings): void
    {
        $mailbox = $this->connect($settings);
        try {
            $mailbox->connection()->examine($settings['folder']);
        } finally {
            $mailbox->disconnect();
        }
    }

    public function sync(array $settings): int
    {
        $mailbox = $this->connect($settings);
        try {
            $connection = $mailbox->connection();
            $folder = new Folder($mailbox, $settings['folder']);
            $connection->examine($settings['folder']);
            $validity = (int) ($folder->status()['UIDVALIDITY'] ?? 0);
            if ($validity <= 0) throw new \RuntimeException('La carpeta de respuestas no está disponible.');

            $cursor = 'communications.imap_cursor.'.hash('sha256', $settings['host'].'|'.$settings['username'].'|'.$settings['folder'].'|'.$validity);
            $last = (int) Setting::get($cursor, 0);
            $criteria = $last > 0
                ? ['UID', ($last + 1).':*']
                : ['SINCE', now()->subDays((int) $settings['lookback_days'])->format('d-M-Y')];
            $uids = array_map(fn ($token) => (int) $token->value, $connection->search($criteria)->data());
            $uids = array_values(array_unique(array_filter($uids, fn ($uid) => $uid > $last)));
            sort($uids, SORT_NUMERIC);
            $imported = 0;

            foreach (array_slice($uids, 0, (int) $settings['limit']) as $uid) {
                $message = new Message($folder, $uid, [], '', '');
                $raw = $message->head(fetch: true);
                if ($raw !== '') {
                    $header = \ZBateson\MailMimeParser\Message::from($raw."\r\n", false);
                    $from = $header->getHeader('From')?->getAddresses()[0] ?? null;
                    $messageIds = static fn (string $name): string => implode(' ', array_map(
                        static fn (string $id): string => '<'.$id.'>',
                        $header->getHeader($name)?->getIds() ?? [],
                    ));
                    if ($from) {
                        $structure = $message->bodyStructure(fetch: true);
                        $parts = $structure?->flatten() ?? [];
                        $body = $this->textBody($message, $parts);
                        $fields = [
                            'from' => $from->getEmail(),
                            'message_id' => $header->getHeaderValue('Message-ID') ?: ('imap-'.$validity.'-'.$uid.'-'.hash('sha256', $settings['host'].'|'.$settings['username'].'|'.$settings['folder']).'@sefar.local'),
                            'subject' => $header->getHeaderValue('Subject') ?? '',
                            'body' => $body,
                            'in_reply_to' => $messageIds('In-Reply-To'),
                            'references' => $messageIds('References'),
                            'has_attachments' => collect($parts)->contains(fn (BodyStructurePart $part) => $part->isAttachment() || $part->type() !== 'text'),
                            'content_unavailable' => blank($body),
                        ];
                        $dateResponse = $connection->fetch(['INTERNALDATE'], [$uid])->first();
                        $dateList = $dateResponse?->tokenAt(3);
                        $internalDate = $dateList instanceof ListData ? $dateList->lookup('INTERNALDATE')?->value : null;
                        if ($internalDate && ($timestamp = strtotime($internalDate)) !== false) $fields['received_at'] = Carbon::createFromTimestampUTC($timestamp);
                        foreach (['Auto-Submitted' => 'auto_submitted', 'Precedence' => 'precedence'] as $name => $key) {
                            if (preg_match('/^'.preg_quote($name, '/').':([^\r\n]*(?:\r?\n[ \t]+[^\r\n]*)*)/mi', $raw, $match)) $fields[$key] = trim(preg_replace('/\s+/', ' ', $match[1]));
                        }
                        if (app(CommunicationInboundEmail::class)->record($fields)?->wasRecentlyCreated) $imported++;
                    }
                }
                Setting::set($cursor, (string) $uid);
            }

            Setting::set('communications.imap_last_sync', now()->toIso8601String());
            Setting::set('communications.imap_last_error_at', '');

            return $imported;
        } finally {
            $mailbox->disconnect();
        }
    }

    /** Fetch only a bounded text part, with BODY.PEEK and without attachments. */
    private function textBody(Message $message, array $parts): string
    {
        foreach (['plain', 'html'] as $subtype) {
            foreach ($parts as $part) {
                if ($part->type() !== 'text' || $part->subtype() !== $subtype || $part->isAttachment() || $part->size() === null || $part->size() > 200000) continue;
                $body = BodyPartDecoder::text($part, $message->bodyPart($part->partNumber(), peek: true));
                if (blank($body)) continue;
                if ($subtype === 'html') $body = html_entity_decode(strip_tags(preg_replace('~<(?:br\s*/?|/p|/div)>~i', "\n", $body)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                return mb_substr(mb_convert_encoding($body, 'UTF-8', 'UTF-8'), 0, 20000);
            }
        }

        return '';
    }

    protected function connect(array $settings): Mailbox
    {
        $mailbox = new Mailbox([
            'host' => $settings['host'], 'port' => (int) $settings['port'],
            'username' => $settings['username'], 'password' => $settings['password'],
            'encryption' => 'ssl', 'validate_cert' => true, 'timeout' => 15,
            'tls' => ['SNI_enabled' => true, 'peer_name' => $settings['host'], 'allow_self_signed' => false],
        ]);
        try {
            $mailbox->connect();
        } catch (ImapCommandException $exception) {
            throw new CommunicationMailboxConnectionException('authentication');
        } catch (Throwable $exception) {
            $messages = [];
            do { $messages[] = $exception->getMessage(); } while ($exception = $exception->getPrevious());
            throw CommunicationMailboxConnectionException::fromImapErrors($messages);
        }

        return $mailbox;
    }
}
