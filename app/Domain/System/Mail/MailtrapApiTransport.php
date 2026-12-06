<?php

namespace App\Domain\System\Mail;

use Illuminate\Support\Facades\Http;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\MessageConverter;
use Throwable;

/**
 * Sends mail through Mailtrap's HTTPS sending API (port 443) instead of SMTP, for shared hosts that block or redirect outgoing
 * mail ports (587, 465, 2525). Mailer `mailtrap-api` (config/mail.php, or Settings → Email → "Mailtrap API"); the token is the
 * sending domain's API token. Failures throw a TransportException with Mailtrap's own reply, like an SMTP error would.
 */
final class MailtrapApiTransport extends AbstractTransport
{
    public function __construct(private readonly string $token, private readonly string $host = 'send.api.mailtrap.io')
    {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        if ($this->token === '') {
            throw new TransportException('No Mailtrap API token: enter it in Settings → Email (or MAILTRAP_API_TOKEN in .env).');
        }

        $original = $message->getOriginalMessage();
        if (! $original instanceof Message) {
            throw new TransportException('The Mailtrap API can only send complete emails.');
        }
        $email = MessageConverter::toEmail($original);
        $envelope = $message->getEnvelope();

        try {
            $response = Http::withToken($this->token)->acceptJson()->timeout(20)
                ->post("https://{$this->host}/api/send", $this->payload($email, $envelope->getSender()));
        } catch (Throwable $e) {
            throw new TransportException('Could not reach Mailtrap\'s API: '.$e->getMessage(), 0, $e);
        }

        if (! $response->successful()) {
            $errors = $response->json('errors');
            $reason = is_array($errors) ? implode('; ', array_map('strval', $errors)) : (string) $response->body();

            throw new TransportException("Mailtrap API refused the email ({$response->status()}): {$reason}");
        }

        $ids = $response->json('message_ids');
        if (is_array($ids) && isset($ids[0])) {
            $message->setMessageId((string) $ids[0]);
        }
    }

    /** @return array<string, mixed> */
    private function payload(Email $email, Address $sender): array
    {
        $from = $email->getFrom()[0] ?? $sender;
        $list = fn (array $addresses) => array_map(fn (Address $a) => array_filter(['email' => $a->getAddress(), 'name' => $a->getName()]), $addresses);

        $payload = array_filter([
            'from' => array_filter(['email' => $from->getAddress(), 'name' => $from->getName()]),
            'to' => $list($email->getTo()),
            'cc' => $list($email->getCc()),
            'bcc' => $list($email->getBcc()),
            'subject' => (string) $email->getSubject(),
            'text' => $email->getTextBody() !== null ? (string) $email->getTextBody() : null,
            'html' => $email->getHtmlBody() !== null ? (string) $email->getHtmlBody() : null,
        ], fn ($v) => $v !== null && $v !== []);

        if ($replyTo = $email->getReplyTo()[0] ?? null) {
            $payload['reply_to'] = array_filter(['email' => $replyTo->getAddress(), 'name' => $replyTo->getName()]);
        }

        $headers = [];
        foreach ($email->getHeaders()->all() as $header) {
            $name = $header->getName();
            if (in_array(strtolower($name), ['from', 'to', 'cc', 'bcc', 'subject', 'reply-to', 'content-type', 'mime-version', 'date', 'message-id', 'sender', 'return-path', 'content-transfer-encoding'], true)) {
                continue;
            }
            $headers[$name] = $header->getBodyAsString();
        }
        if ($headers !== []) {
            $payload['headers'] = $headers;
        }

        foreach ($email->getAttachments() as $part) {
            $inline = $part->getDisposition() === 'inline';
            $payload['attachments'][] = array_filter([
                'content' => base64_encode($part->getBody()),
                'filename' => $part->getFilename() ?? 'attachment',
                'type' => $part->getContentType(),
                'disposition' => $inline ? 'inline' : 'attachment',
                'content_id' => $inline ? ($part->hasContentId() ? $part->getContentId() : null) : null,
            ]);
        }

        return $payload;
    }

    public function __toString(): string
    {
        return 'mailtrap+api://'.$this->host;
    }
}
