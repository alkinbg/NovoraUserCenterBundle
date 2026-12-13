<?php

declare(strict_types=1);

namespace Novora\Demo\Recovery;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/** Private local fixture mailbox. It never sends network email. */
final readonly class DemoMailbox implements TransportInterface
{
    public function __construct(private string $directory)
    {
    }

    public function __toString(): string
    {
        return 'demo-mailbox';
    }

    public function send(#[\SensitiveParameter] RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        if ('1' === getenv('NOVORA_DEMO_FAIL_MAIL')) {
            throw new \RuntimeException('Synthetic transient mailbox failure.');
        }
        if (!$message instanceof Email || 1 !== count($message->getTo())
            || !str_ends_with($message->getTo()[0]->getAddress(), '@example.test')) {
            throw new \InvalidArgumentException('Only a synthetic demo message is allowed.');
        }
        $text = $message->getTextBody();
        $html = $message->getHtmlBody();
        if (!is_string($text) || !is_string($html)) {
            throw new \InvalidArgumentException('The demo mailbox requires both email bodies.');
        }
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('The demo mailbox is unavailable.');
        }
        $file = tempnam($this->directory, 'message-');
        if (false === $file) {
            throw new \RuntimeException('The demo mailbox is unavailable.');
        }

        try {
            $data = json_encode([
                'from' => $message->getFrom()[0]->getAddress(),
                'to' => $message->getTo()[0]->getAddress(),
                'subject' => $message->getSubject(),
                'text' => $text,
                'html' => $html,
            ], JSON_THROW_ON_ERROR);
            if (!chmod($file, 0600) || strlen($data) !== file_put_contents($file, $data)) {
                throw new \RuntimeException('The demo message could not be stored.');
            }
        } catch (\Throwable $exception) {
            @unlink($file);

            throw $exception;
        }

        return new SentMessage($message, $envelope ?? Envelope::create($message));
    }
}
